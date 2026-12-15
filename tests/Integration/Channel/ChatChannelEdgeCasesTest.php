<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Closure;
use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannelResolver;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannel as ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatChannelScope;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

use function array_column;
use function array_fill_keys;
use function array_map;
use function range;
use function str_repeat;

/**
 * 2.19 (spec 010): the refusals and less common paths of the channel lifecycle (scopes, idempotency, groups, GDPR,
 * the voter through a token and the resolver's mention rule).
 */
final class ChatChannelEdgeCasesTest extends ChannelTestCase
{
    public function testCreateRefusals(): void
    {
        $ana     = $this->user('Ana');
        $gone    = $this->user('Gone Gil');
        $manager = $this->manager();

        self::assertRefused('too_many_rules', 422, static fn (): mixed => $manager->create($ana, new ChatChannelDraft('Big', null, ChatChannelVisibility::Public, null, self::many()), ChatChannelOrigin::Web));
        self::assertRefused('description_length', 422, fn (): mixed => $this->createChannel($ana, 'Long', description: str_repeat('d', 251)));
        self::assertRefused('create_forbidden', 403, fn (): mixed => $this->createChannel($gone, 'Mine'));
        self::assertRefused('create_forbidden', 403, static fn (): mixed => $manager->create($ana, new ChatChannelDraft('Elsewhere', null, ChatChannelVisibility::Public, 'org:other'), ChatChannelOrigin::Web));
        $this->policy()->extraScopes['Ana'] = ['org:beta'];
        self::assertRefused('scope_required', 422, fn (): mixed => $this->createChannel($ana, 'Which'));
        $this->policy()->extraScopes = [];

        $key                = ChatChannelManager::idempotencyKey('web', 'k-1');
        [$first, $replayed] = $manager->create($ana, new ChatChannelDraft('Ops'), ChatChannelOrigin::Web, $key, 'hash-a');
        self::assertFalse($replayed);
        [$again, $replayed] = $manager->create($ana, new ChatChannelDraft('Ops'), ChatChannelOrigin::Web, $key, 'hash-a');
        self::assertTrue($replayed);
        self::assertSame($first->getUuid(), $again->getUuid());
        self::assertRefused('idempotency_mismatch', 422, static fn (): mixed => $manager->create($ana, new ChatChannelDraft('Other'), ChatChannelOrigin::Web, $key, 'hash-b'));
    }

    public function testMembersLeaveAndRoles(): void
    {
        $ana                                                = $this->user('Ana');
        $luis                                               = $this->user('Luis');
        $bea                                                = $this->user('Bea');
        $manager                                            = $this->manager();
        $this->groupSource()->members["user_group\ndesign"] = ['Bea'];
        $public                                             = $this->createChannel($ana, 'Open');
        $private                                            = $this->createChannel($ana, 'Closed', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member], [new ChatGroupRef('user_group', 'design')]);

        self::assertRefused('too_many_rules', 422, static fn (): mixed => $manager->addRules($ana, $public, self::many(), [], ChatChannelOrigin::Web));
        $people = [$luis->getChatPublicId() => ChatChannelRole::Member];
        $first  = $manager->addRules($ana, $public, $people, [], ChatChannelOrigin::Web, 'add-1', 'h');
        self::assertCount(1, $first['added']);
        $again = $manager->addRules($ana, $public, $people, [], ChatChannelOrigin::Web, 'add-1', 'h');
        self::assertTrue($again['replayed']);
        self::assertSame([], $again['added']);
        self::assertCount(1, $again['unchanged']);

        // Bea is a member of the private channel through the design group only.
        self::assertContains($private->getKey(), array_column($this->get(ChatChannelPort::class)->channelsFor($bea), 'key'));
        self::assertTrue($this->get(ChatOwnedChannels::class)->membershipOf($bea, $private)?->isPerson() === false);
        self::assertRefused('leave_through_group', 422, static function () use ($manager, $bea, $private): void { $manager->leave($bea, $private, ChatChannelOrigin::Web); });
        // Bea may see the public channel but has no rule of her own to leave.
        self::assertRefused('manage_forbidden', 403, static function () use ($manager, $bea, $public): void { $manager->leave($bea, $public, ChatChannelOrigin::Web); });
        $this->groupSource()->members = [];
        $this->get(ChatChannelRequestMemo::class)->reset();
        self::assertRefused('not_found', 404, static function () use ($manager, $bea, $private): void { $manager->leave($bea, $private, ChatChannelOrigin::Web); });

        $rules    = $this->get(ChatChannelRuleRepository::class)->rulesOf($public);
        $luisRule = $rules[1];
        // A replayed key with another body, and a group that is already a member.
        self::assertRefused('idempotency_mismatch', 422, static fn (): mixed => $manager->addRules($ana, $public, $people, [], ChatChannelOrigin::Web, 'add-1', 'other'));
        self::assertCount(1, $manager->addRules($ana, $private, [], [new ChatGroupRef('user_group', 'design')], ChatChannelOrigin::Web)['unchanged']);

        self::assertSame(ChatChannelRole::Member, $manager->setRole($ana, $public, $luisRule->getUuid(), ChatChannelRole::Member, ChatChannelOrigin::Web)->getRole());
        // Removing one's own rule is a leave.
        $manager->removeRule($luis, $public, $luisRule->getUuid(), ChatChannelOrigin::Web);
        self::assertFalse($this->get(ChatOwnedChannels::class)->isMember($luis, $public));
    }

    public function testEntityReferencesAndThePersonalDataExport(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $channel = $this->createChannel($ana, 'Design', people: [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $this->manager()->archive($ana, $channel, true, ChatChannelOrigin::Web);

        self::assertSame($ana, $channel->getCreatedBy());
        self::assertNotNull($channel->getCreatedByReference());
        self::assertSame($channel->getCreatedByReference(), $channel->getArchivedByReference());
        self::assertLessThanOrEqual($channel->getUpdatedAt(), $channel->getCreatedAt());
        $rule = $this->get(ChatChannelRuleRepository::class)->rulesOf($channel)[1];
        self::assertSame($channel, $rule->getChannel());
        self::assertSame($ana, $rule->getAddedBy());
        self::assertSame($channel->getCreatedByReference(), $rule->getAddedByReference());

        $export = $this->get(ChatPersonalData::class)->export($ana)['channels'] ?? self::fail('no channels');
        self::assertSame(['Design'], array_column($export['created'], 'name'));
        self::assertSame(['admin'], array_column($export['rules'], 'role'));
        self::assertCount(2, $export['added']);
        self::assertSame(['member'], array_column(($this->get(ChatPersonalData::class)->export($luis)['channels'] ?? self::fail('no channels'))['rules'], 'role'));
    }

    public function testTheVoterThroughATokenTheResolverAndTheRepository(): void
    {
        $ana     = $this->user('Ana');
        $bea     = $this->user('Bea');
        $lead    = $this->user('Lead Lia');
        $channel = $this->createChannel($ana, 'Design');
        $voter   = $this->get(ChatChannelVoter::class);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new UsernamePasswordToken($bea, 'main', []), $channel, [ChatChannelVoter::JOIN]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new UsernamePasswordToken($bea, 'main', []), $channel, [ChatChannelVoter::MANAGE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new UsernamePasswordToken($ana, 'main', []), new ChatChannelScope('org:acme'), [ChatChannelVoter::CREATE]));
        self::assertFalse($voter->decide(ChatChannelVoter::CREATE, $channel, $ana));
        $foreign = new ChatChannel(ChatConversation::channel('project:elsewhere'), 'org:acme', 'Elsewhere', null, ChatChannelVisibility::Public, $ana, new DateTimeImmutable());
        self::assertFalse($voter->decide(ChatChannelVoter::SEE, $foreign, $ana));

        $port = $this->get(ChatChannelPort::class);
        self::assertInstanceOf(ChatChannelResolver::class, $port);
        $view = $port->find($channel->getKey()) ?? self::fail('unknown');
        self::assertTrue($port->canMentionAll($ana, $view, 2));
        self::assertFalse($port->canMentionAll($bea, $view, 2));
        $host = new ChatChannelView(TestChannelProvider::KEY, 'Acme');
        self::assertTrue($port->canMentionAll($lead, $host, 3));
        self::assertNotSame([], $port->members($host));

        $repository = $this->get(ChatChannelRepository::class);
        self::assertNull($repository->findOneByKey("bad\nkey"));
        self::assertSame($channel, $repository->findOneByConversationUuid($channel->getConversation()->getUuid()));
        self::assertNull($repository->findOneByConversationUuid(''));
        self::assertSame([], $repository->findForMember([], $ana, []));

        // A system line whose key the application does not translate shows a neutral text.
        $line = ChatMessage::channelLine($channel->getConversation(), $ana, 'chat.channel_line.not_a_key', NowoChatKitBundle::TRANSLATION_DOMAIN);
        self::assertSame('Channel update', $this->get(ChatPresenter::class)->botText($line));
    }

    /**
     * 51 people (one more than `channels.max_rules_per_request`).
     *
     * @return array<string, ChatChannelRole>
     */
    private static function many(): array
    {
        return array_fill_keys(array_map(static fn (int $n): string => 'person-' . $n, range(1, 51)), ChatChannelRole::Member);
    }

    /**
     * @param Closure(): mixed $call
     */
    private static function assertRefused(string $error, int $status, Closure $call): void
    {
        try {
            $call();
            self::fail('Expected ' . $error);
        } catch (ChatChannelActionException $refused) {
            self::assertSame([$error, $status], [$refused->error, $refused->status]);
        }
    }
}
