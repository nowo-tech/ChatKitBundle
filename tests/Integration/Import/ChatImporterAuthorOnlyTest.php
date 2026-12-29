<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatMessageActionsInterface;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatThreadReadRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_column;
use function array_filter;
use function array_map;
use function array_replace_recursive;
use function array_values;
use function sort;

/**
 * 2.50 (Beacon spec 263 T013): an author-only user. The host names, in the import call, an account that is not reachable
 * (Beacon's disabled imported account) as the author of a message, in one scope. ChatKit writes
 * it as that message's author only in the run's scope and only for that call; it never becomes a member, a reactor, a
 * pinner or a mention, nor a participant; nothing survives the call; once the host lets it in, its messages stay its
 * own. Its content follows the person's export and erasure. On every database of the CI matrix.
 */
final class ChatImporterAuthorOnlyTest extends ImportTestCase
{
    protected function chatKitConfig(): array
    {
        return array_replace_recursive(parent::chatKitConfig(), ['profiles' => ['default' => ['message_menu' => ['threads' => ['enabled' => true]]]]]);
    }

    public function testTheHostsMarkAdmitsTheAuthorOnlyForThatMessage(): void
    {
        $ana      = $this->user('Ana');
        $imported = $this->imported();
        $run      = $this->begin($ana);
        $view     = $this->upsert($run, members: [new ChatImportMember($imported)]);
        $mention  = '@[Imported](' . $imported->getChatPublicId() . ')';
        $chunk    = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::authorOnly($imported, self::SCOPE), 'From Slack', self::at(1), pinned: true, pinnedBy: $imported, reactions: [new ChatImportReaction('👍', [$imported, $ana])]),
            // Deny by default: the same account without the mark is skipped.
            new ChatImportMessage('2', ChatImportAuthor::user($imported), 'Unmarked', self::at(2)),
            // The mark is for one scope: another one is skipped.
            new ChatImportMessage('3', ChatImportAuthor::authorOnly($imported, TestChannelPolicy::OTHER_SCOPE), 'Other scope', self::at(3)),
            new ChatImportMessage('4', ChatImportAuthor::user($ana), 'Hi ' . $mention, self::at(4), mentionable: [$imported]),
        ]);

        self::assertSame(2, $chunk->imported);
        self::assertSame([['externalId' => '2', 'reason' => 'unknown_author'], ['externalId' => '3', 'reason' => 'unknown_author']], $chunk->skipped);
        self::assertSame([1, 1, 1, 1, 1], [$chunk->count('authorOnly'), $chunk->count('pinsDropped'), $chunk->count('reactorsDropped'), $chunk->count('reactions'), $chunk->count('mentionsPlain')]);

        $messages = $this->messagesOf($view->channelKey);
        self::assertCount(2, $messages);
        self::assertSame($imported->getChatPublicId(), $messages[0]->getAuthor()?->getChatPublicId());
        self::assertSame('From Slack', $messages[0]->getBody());
        self::assertNull($messages[0]->getPinnedAt());
        self::assertSame('Hi @Imported', $messages[1]->getBody(), 'never a mention');
        $this->em->clear();
        // Never a reactor, a member, a participant nor a mention row.
        $reactions = $this->em->getRepository(ChatReaction::class)->findAll();
        self::assertCount(1, $reactions);
        self::assertSame($ana->getChatPublicId(), $reactions[0]->getUser()->getChatPublicId());
        self::assertSame(0, $this->em->getRepository(ChatParticipant::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatMessageMention::class)->count([]));
        $people = array_values(array_filter($this->get(ChatChannelRuleRepository::class)->rulesOf($this->row($view->channelKey)), static fn (ChatChannelRule $rule): bool => $rule->isPerson()));
        self::assertSame([], array_filter($people, static fn (ChatChannelRule $rule): bool => $rule->getUserReference() !== null && $rule->getUserReference() === (string) $imported->getId()));
        // Nothing survives the call: the account is still outside the scope and unreachable.
        $owned = $this->get(ChatOwnedChannels::class);
        self::assertFalse($owned->inScope($imported, self::SCOPE));
        self::assertFalse($owned->isReachable($imported));
    }

    public function testAMarkIsNeverKeptForTheNextCall(): void
    {
        $ana      = $this->user('Ana');
        $imported = $this->imported();
        $run      = $this->begin($ana);
        $view     = $this->upsert($run);
        self::assertSame(1, $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::authorOnly($imported, self::SCOPE), 'One', self::at(1))])->imported);
        $next = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('2', ChatImportAuthor::user($imported), 'Two', self::at(2))]);
        self::assertSame([0, 'unknown_author'], [$next->imported, $next->skipped[0]['reason'] ?? null]);
        // A reply to a placeholder root filled by an author-only author keeps its thread.
        $reply = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('4', ChatImportAuthor::user($ana), 'Reply', self::at(4), threadParentExternalId: '3'),
            new ChatImportMessage('3', ChatImportAuthor::authorOnly($imported, self::SCOPE), 'Root', self::at(3)),
        ]);
        self::assertSame([2, 1, 1], [$reply->imported, $reply->count('placeholdersFilled'), $reply->count('authorOnly')]);
    }

    public function testOnceLetInTheAccountIsAnOrdinaryAuthorAndItsDataFollowsThePerson(): void
    {
        $ana      = $this->user('Ana');
        $imported = $this->imported();
        $run      = $this->begin($ana);
        $view     = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::authorOnly($imported, self::SCOPE), 'Old words', self::at(1))]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);

        // The host enables the account later: the same row, nothing to migrate.
        unset($this->get(TestAccessPolicy::class)->unreachable[$imported->getChatPublicId()]);
        $this->get(TestChannelPolicy::class)->extraScopes[$imported->getChatDisplayName()] = [self::SCOPE];
        self::assertTrue($this->get(ChatOwnedChannels::class)->inScope($imported, self::SCOPE));
        self::assertSame($imported->getChatPublicId(), $this->messagesOf($view->channelKey)[0]->getAuthor()?->getChatPublicId());

        $data   = $this->get(ChatPersonalData::class);
        $export = $data->export($this->fresh($imported));
        self::assertSame(['Old words'], array_column($export['messages'], 'text'));
        $data->erase($this->fresh($imported));
        $erased = $this->messagesOf($view->channelKey)[0];
        self::assertTrue($erased->isDeleted());
        self::assertNull($erased->getAuthor());
        self::assertSame('', $erased->getBody());
    }

    /**
     * Audit ZRW-L5: the mark is for an unreachable account; a reachable person outside the scope stays out.
     */
    public function testAReachablePersonOutsideTheScopeIsNeverAdmitted(): void
    {
        $run      = $this->begin($this->user('Ana'));
        $view     = $this->upsert($run);
        $stranger = $this->user('Stranger Sam');
        self::assertTrue($this->get(ChatOwnedChannels::class)->isReachable($stranger));
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::authorOnly($stranger, self::SCOPE), 'Not theirs to write', self::at(1))]);
        self::assertSame([0, 'unknown_author', 0], [$chunk->imported, $chunk->skipped[0]['reason'] ?? null, $chunk->count('authorOnly')]);
        self::assertSame([], $this->messagesOf($view->channelKey));
    }

    /**
     * Audit ZRW-L2: a member's or a bot's live reply gives the author-only root author no follower row; a reachable
     * author and one who takes part in the conversation follow as before.
     */
    public function testALiveReplyNeverMakesTheAuthorOnlyAccountAFollower(): void
    {
        $ana      = $this->user('Ana');
        $bob      = $this->user('Bob');
        $imported = $this->imported();
        $run      = $this->begin($ana);
        $view     = $this->upsert($run, members: [new ChatImportMember($ana), new ChatImportMember($bob)]);
        $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::authorOnly($imported, self::SCOPE), 'Old question', self::at(1)),
            new ChatImportMessage('2', ChatImportAuthor::user($bob), 'Of Bob', self::at(2)),
        ]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);

        $this->reply($ana, $view->channelKey, 'Old question', 'k1');
        self::assertSame(['Ana'], $this->followers($view->channelKey, 'Old question'));
        $this->reply($ana, $view->channelKey, 'Of Bob', 'k2');
        self::assertSame(['Ana', 'Bob'], $this->followers($view->channelKey, 'Of Bob'));
        $this->botReply($view->channelKey, 'Old question');
        self::assertSame(['Ana'], $this->followers($view->channelKey, 'Old question'));

        // Someone who takes part in the conversation keeps following, reachable or not.
        $this->em->persist(new ChatParticipant($this->row($view->channelKey)->getConversation(), $this->fresh($imported)));
        $this->em->flush();
        $this->botReply($view->channelKey, 'Old question');
        self::assertSame(['Ana', 'Gone Imported'], $this->followers($view->channelKey, 'Old question'));
    }

    private function message(string $channelKey, string $body): ChatMessage
    {
        foreach ($this->messagesOf($channelKey) as $message) {
            if ($message->getBody() === $body) {
                return $message;
            }
        }
        self::fail($body);
    }

    private function reply(TestUser $actor, string $channelKey, string $root, string $key): void
    {
        $message = $this->message($channelKey, $root);
        $this->get(ChatMessageActionsInterface::class)->replyInThread($this->fresh($actor), $message->getConversation()->getUuid(), $message->getUuid(), 'Live reply', $key);
    }

    private function botReply(string $channelKey, string $root): void
    {
        $message = $this->message($channelKey, $root);
        $this->get(ChatService::class)->postBotCard($message->getConversation(), new ChatBotIdentity('alerts', 'Alerts'), 'Card', $message);
    }

    /**
     * @return list<string>
     */
    private function followers(string $channelKey, string $root): array
    {
        $names = array_map(static fn (ChatUserInterface $user): string => $user->getChatDisplayName(), $this->get(ChatThreadReadRepository::class)->followers($this->message($channelKey, $root)));
        sort($names);

        return $names;
    }

    public function testTheMarkComparesTheScopeByteForByte(): void
    {
        $user = new TestUser('Someone');
        self::assertTrue(ChatImportAuthor::authorOnly($user, 'org:acme')->isAuthorOnlyIn('org:acme'));
        self::assertFalse(ChatImportAuthor::authorOnly($user, 'org:acme')->isAuthorOnlyIn('org:ACME'));
        self::assertFalse(ChatImportAuthor::user($user)->isAuthorOnlyIn('org:acme'));
        self::assertFalse(ChatImportAuthor::guest('U1', 'Guest')->isAuthorOnlyIn('org:acme'));
        self::assertFalse(ChatImportAuthor::authorOnly($user, '')->isAuthorOnlyIn('org:acme'));
    }

    /**
     * A disabled account the host created for the import: outside every scope and unreachable.
     */
    private function imported(): TestUser
    {
        $user                                                                      = $this->user('Gone Imported');
        $this->get(TestAccessPolicy::class)->unreachable[$user->getChatPublicId()] = true;

        return $user;
    }

    private function fresh(TestUser $user): TestUser
    {
        $managed = $this->em->find(TestUser::class, $user->getId());
        self::assertNotNull($managed);

        return $managed;
    }
}
