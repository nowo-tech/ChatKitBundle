<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Channel\ChatChannelViews;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatConversationDeletedEvent;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_map;
use function preg_replace;
use function sprintf;
use function str_repeat;

use const DATE_ATOM;

/**
 * 2.40 (spec 025): a channel deleted into the trash — who may, the typed name, the undeletable channels, every read that
 * leaves it out, the freed name and import keys, the restore (with a new name when the old one was taken) and the purge
 * with its messages and files.
 */
final class ChatChannelTrashTest extends ChannelTestCase
{
    /**
     * On the CI database matrix too (filter `ChatChannelTrash`).
     */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        $config                                                         = self::channelsConfig();
        $config['profiles']['default']['channels']['undeletable_names'] = ['General'];
        $config['profiles']['default']['attachments']                   = ['enabled' => true, 'scanner' => TestScanner::class];

        return $config;
    }

    public function testAnAdminDeletesTheChannelAndEveryReadLeavesItOut(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $chat    = $this->get(ChatService::class);
        $chat->send($luis, $channel->getConversation(), 'hello');
        $heard    = $this->record(ChatChannelChangedEvent::class);
        $realtime = $this->get(RecordingRealtime::class);
        $facade   = $this->get(ChatChannelsInterface::class);
        $uuid     = $channel->getUuid();
        self::assertTrue($facade->get($ana, $uuid)['permissions']['delete']);
        self::assertFalse($facade->get($luis, $uuid)['permissions']['delete']);

        self::assertRefused('name_mismatch', 422, static fn (): mixed => $facade->deleteChannel($ana, $uuid, 'Opps', ChatChannelOrigin::Web));
        $realtime->published = [];
        $deleted             = $facade->deleteChannel($ana, $uuid, ' #Ops ', ChatChannelOrigin::Web);

        self::assertSame($uuid, $deleted['uuid']);
        self::assertSame((new DateTimeImmutable($deleted['deletedAt']))->modify('+30 days')->format(DATE_ATOM), $deleted['purgeAt']);
        $row = $this->get(ChatChannelRepository::class)->findOneByChannelUuid($uuid) ?? self::fail('gone');
        $this->em->refresh($row);
        self::assertTrue($row->isDeleted());
        self::assertTrue($row->isHidden());
        self::assertSame(ChatChannel::TRASHED_NAME_KEY_PREFIX . $uuid, $row->getNameKey());
        // D10: counts only (two lines: created + Luis's message; the members; no files).
        self::assertSame('deleted', $heard->events[0]->change->value);
        self::assertSame(ChatChannelCapacity::Admin, $heard->events[0]->actorCapacity);
        self::assertSame(['messages' => 2, 'members' => 2, 'attachments' => 0], $heard->events[0]->details);
        self::assertContains('channel_deleted', $realtime->types());
        self::assertContains('list', $realtime->types());

        // D7: gone for everyone, everywhere (the 404 of a channel nobody can see).
        $port   = $this->get(ChatChannelPort::class);
        $access = $this->get(ChatAccess::class);
        $access->reset();
        foreach ([$ana, $luis] as $user) {
            self::assertNotContains($channel->getKey(), array_map(static fn ($c): string => $c->key, $port->channelsFor($user)));
            self::assertFalse($access->canView($channel->getConversation(), $user));
            self::assertSame([], $facade->channelsFor($user));
            self::assertRefused('not_found', 404, static fn (): mixed => $facade->get($user, $uuid));
        }
        self::assertNull($port->find($channel->getKey()));
        self::assertSame([], $facade->channelsOf('org:acme', 0));
        self::assertSame([], $facade->explore($ana)['channels']);
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->deleteChannel($ana, $uuid, 'Ops'));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->update($ana, $uuid, 'Again', null));
        self::assertRefused('not_found', 404, fn (): mixed => $this->manager()->update($ana, $row, 'Again', null, null, null, ChatChannelOrigin::Web));
        try {
            $chat->send($luis, $channel->getConversation(), 'late');
            self::fail('a message went into a deleted channel');
        } catch (ChatNotFoundException) {
        }
        try {
            $chat->buzz($luis, $channel->getConversation());
            self::fail('a buzz went into a deleted channel');
        } catch (ChatNotFoundException) {
        }

        // D4: the name is free at once.
        $again = $this->createChannel($ana, 'Ops');
        self::assertSame('Ops', $again->getName());
    }

    public function testOnlyTheChannelsAdminsAndTheScopesModeratorsMayDelete(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $bea     = $this->user('Bea');
        $mod     = $this->user('Mod Mia');
        $public  = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $private = $this->createChannel($ana, 'Board', ChatChannelVisibility::Private);
        $denied  = $this->record(ChatChannelDeniedEvent::class);
        $heard   = $this->record(ChatChannelChangedEvent::class);
        $trash   = $this->get(ChatChannelTrash::class);

        self::assertRefused('manage_forbidden', 403, static fn (): mixed => $trash->delete($luis, $public, 'Ops', ChatChannelOrigin::Web));
        self::assertRefused('manage_forbidden', 403, static fn (): mixed => $trash->delete($bea, $public, 'Ops', ChatChannelOrigin::Web));
        self::assertRefused('not_found', 404, static fn (): mixed => $trash->delete($bea, $private, 'Board', ChatChannelOrigin::Web));
        self::assertSame(['manage_forbidden', 'manage_forbidden'], array_map(static fn (ChatChannelDeniedEvent $event): string => $event->error, $denied->events));
        // Q-025-14: a moderator who is not a member of a private channel cannot delete it (the answer of an unknown one).
        $facade = $this->get(ChatChannelsInterface::class);
        self::assertFalse($facade->get($mod, $private->getUuid())['permissions']['delete']);
        self::assertRefused('not_found', 404, static fn (): mixed => $trash->delete($mod, $private, 'Board', ChatChannelOrigin::Web));
        self::assertFalse($this->em->find(ChatChannel::class, $private->getId())?->isDeleted() ?? true);

        $trash->delete($mod, $public, 'Ops', ChatChannelOrigin::Mcp);
        self::assertSame(ChatChannelCapacity::Moderator, $heard->events[0]->actorCapacity);
        self::assertSame(ChatChannelOrigin::Mcp, $heard->events[0]->origin);
        // The moderator restores it without being named in the channel line.
        $restored = $trash->restore($mod, $public->getUuid(), ChatChannelOrigin::Web);
        self::assertFalse($restored['renamed']);
        $lines = $this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $public->getConversation()], ['id' => 'DESC'], 1);
        self::assertSame('chat.channel_line.restored_moderator', $lines[0]->getBody());
        self::assertNull($lines[0]->getAuthor());
    }

    public function testUndeletableChannelsAreRefusedByNameOrByThePolicyAndThePolicyFailsClosed(): void
    {
        $ana                                     = $this->user('Ana');
        $general                                 = $this->createChannel($ana, 'general');
        $alerts                                  = $this->createChannel($ana, 'Alerts');
        $trash                                   = $this->get(ChatChannelTrash::class);
        $facade                                  = $this->get(ChatChannelsInterface::class);
        $policy                                  = $this->policy();
        $policy->undeletable[$alerts->getUuid()] = true;

        self::assertRefused('channel_undeletable', 409, static fn (): mixed => $trash->delete($ana, $general, 'general', ChatChannelOrigin::Web));
        self::assertRefused('channel_undeletable', 409, static fn (): mixed => $trash->delete($ana, $alerts, 'Alerts', ChatChannelOrigin::Web));
        self::assertFalse($facade->get($ana, $general->getUuid())['permissions']['delete']);
        self::assertFalse($facade->get($ana, $alerts->getUuid())['permissions']['delete']);
        // Everything else stays: an undeletable channel is still archived.
        self::assertTrue($facade->archive($ana, $alerts->getUuid())['archived']);

        $ops                      = $this->createChannel($ana, 'Ops');
        $policy->undeletableFails = true;
        self::assertRefused('channel_undeletable', 409, static fn (): mixed => $trash->delete($ana, $ops, 'Ops', ChatChannelOrigin::Web));
        $policy->undeletableFails = false;
        $trash->delete($ana, $ops, 'Ops', ChatChannelOrigin::Web);
        self::assertTrue($ops->isDeleted());
    }

    public function testARestoreBringsTheChannelBackUnderAFreeNameAndOnlyForItsAdminsAndModeratorsWhoAreMembers(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $bea     = $this->user('Bea');
        $mod     = $this->user('Mod Mia');
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $facade  = $this->get(ChatChannelsInterface::class);
        $uuid    = $channel->getUuid();
        $facade->deleteChannel($ana, $uuid, 'Ops');

        // A private channel the moderator is a member of.
        $board = $this->createChannel($ana, 'Board', ChatChannelVisibility::Private, [$mod->getChatPublicId() => ChatChannelRole::Member]);
        $facade->deleteChannel($mod, $board->getUuid(), 'Board');

        // *Deleted channels*: the admin sees it; a moderator only as a member of the private channel (Q-025-14); a member
        // and an outsider do not.
        self::assertSame([$board->getUuid(), $uuid], array_column($facade->trashedChannels($ana), 'uuid'));
        self::assertSame([$board->getUuid()], array_column($facade->trashedChannels($mod, 'org:acme'), 'uuid'));
        self::assertSame([], $facade->trashedChannels($mod, 'org:other'));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->restoreChannel($mod, $uuid));
        self::assertFalse($facade->restoreChannel($mod, $board->getUuid())['renamed']);
        self::assertSame([], $facade->trashedChannels($luis));
        self::assertSame([], $facade->trashedChannels($bea));
        $row = $facade->trashedChannels($ana)[0];
        self::assertSame(['uuid' => $uuid, 'name' => 'Ops', 'visibility' => 'private', 'scope' => 'org:acme'], [
            'uuid' => $row['uuid'], 'name' => $row['name'], 'visibility' => $row['visibility'], 'scope' => $row['scope'],
        ]);
        foreach ([$luis, $bea] as $user) {
            self::assertRefused('not_found', 404, static fn (): mixed => $facade->restoreChannel($user, $uuid));
        }
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->restoreChannel($ana, '0190a1b2-0000-7000-8000-000000000000'));

        // The name was taken meanwhile (by a look-alike too): the first free one.
        $this->createChannel($ana, 'OPS');
        $this->createChannel($ana, 'ops-2');
        $heard    = $this->record(ChatChannelChangedEvent::class);
        $restored = $facade->restoreChannel($ana, $uuid, ChatChannelOrigin::Web);
        self::assertTrue($restored['renamed']);
        self::assertSame('Ops-3', $restored['channel']['name']);
        self::assertSame(['renamed' => true, 'importKeysRebound' => 0, 'importKeysDropped' => 0], $heard->events[0]->details);
        $lines = $this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $channel->getConversation()], ['id' => 'DESC'], 1);
        self::assertSame('chat.channel_line.restored', $lines[0]->getBody());
        // Its people and rights came back with it.
        self::assertTrue($facade->canWrite($luis, $uuid));
        self::assertSame([], $facade->trashedChannels($ana));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->restoreChannel($ana, $uuid));
    }

    public function testAChannelPastItsPurgeTimeIsNoLongerRestorableNorListed(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $facade  = $this->get(ChatChannelsInterface::class);
        $facade->deleteChannel($ana, $channel->getUuid(), 'Ops');
        $this->ageTrash($channel, 31);

        self::assertSame([], $facade->trashedChannels($ana));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->restoreChannel($ana, $channel->getUuid()));
    }

    public function testImportKeysAreFreedAtDeleteAndBoundAgainOnlyWhenStillFree(): void
    {
        $ana    = $this->user('Ana');
        $first  = $this->createChannel($ana, 'Ops');
        $second = $this->createChannel($ana, 'Design');
        $facade = $this->get(ChatChannelsInterface::class);
        $now    = new DateTimeImmutable();
        $refs   = $this->get(ChatImportRefRepository::class);
        foreach ([[$first, 'C-OPS'], [$second, 'C-DESIGN']] as [$channel, $external]) {
            $this->em->persist(new ChatImportRef(null, 'org:acme', ChatImportRef::CHANNEL, 0, $external, (int) $channel->getId(), $now));
        }
        $this->em->persist(new ChatImportRef(null, 'org:acme', ChatImportRef::CHANNEL_WAS, (int) $first->getId(), 'C-OLD', (int) $first->getId(), $now));
        $this->em->flush();

        $facade->deleteChannel($ana, $first->getUuid(), 'Ops');
        $facade->deleteChannel($ana, $second->getUuid(), 'Design');
        $this->em->clear();
        self::assertNull($this->mapped('C-OPS'));
        self::assertNull($this->mapped('C-DESIGN'));
        self::assertSame([], $refs->previousChannels('org:acme', 'C-OLD'));
        self::assertSame(3, $this->em->getRepository(ChatImportRef::class)->count(['kind' => [ChatImportRef::TRASHED_CHANNEL, ChatImportRef::TRASHED_WAS]]));

        // Another channel took the second key meanwhile (a new import): the restore keeps that one and drops its own.
        $third = $this->createChannel($ana, 'Third');
        $this->em->persist(new ChatImportRef(null, 'org:acme', ChatImportRef::CHANNEL, 0, 'C-DESIGN', (int) $third->getId(), $now));
        $this->em->flush();

        $heard = $this->record(ChatChannelChangedEvent::class);
        $facade->restoreChannel($ana, $first->getUuid());
        $facade->restoreChannel($ana, $second->getUuid());
        self::assertSame(['renamed' => false, 'importKeysRebound' => 2, 'importKeysDropped' => 0], $heard->events[0]->details);
        self::assertSame(['renamed' => false, 'importKeysRebound' => 0, 'importKeysDropped' => 1], $heard->events[1]->details);
        $this->em->clear();
        self::assertSame((int) $first->getId(), $this->mapped('C-OPS'));
        self::assertSame((int) $third->getId(), $this->mapped('C-DESIGN'));
        self::assertNotSame([], $refs->previousChannels('org:acme', 'C-OLD'));
        self::assertSame(0, $this->em->getRepository(ChatImportRef::class)->count(['kind' => [ChatImportRef::TRASHED_CHANNEL, ChatImportRef::TRASHED_WAS]]));
    }

    public function testThePersonalDataOfATrashedChannelIsExportedAndErasedUntilThePurge(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $this->get(ChatService::class)->send($luis, $channel->getConversation(), 'my words');
        $this->get(ChatChannelsInterface::class)->deleteChannel($ana, $channel->getUuid(), 'Ops');
        $privacy = $this->get(ChatPersonalData::class);

        self::assertContains('my words', array_column($privacy->export($luis)['messages'], 'text'));
        $privacy->erase($luis);
        self::assertNotContains('my words', array_column($privacy->export($luis)['messages'], 'text'));
    }

    public function testThePersonsFilesOfATrashedChannelAreExportedUntilThePurgeAndNothingIsLeftAfterIt(): void
    {
        $ana          = $this->user('Ana');
        $luis         = $this->user('Luis');
        $channel      = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $conversation = $channel->getConversation()->getUuid();
        $message      = $this->get(ChatService::class)->send($luis, $channel->getConversation(), 'my words');
        $this->attachment($channel->getConversation(), $luis, $message);
        $this->get(ChatChannelsInterface::class)->deleteChannel($ana, $channel->getUuid(), 'Ops');
        $privacy = $this->get(ChatPersonalData::class);

        $export = $privacy->export($luis);
        self::assertContains('my words', array_column($export['messages'], 'text'));
        self::assertContains($conversation, array_column($export['attachments'] ?? self::fail('no attachments'), 'conversation_uuid'), 'D5: the files too, until the purge');

        $this->ageTrash($channel, 31);
        $this->get(ChatChannelTrash::class)->purge(10, 10);
        $this->em->clear();
        $export = $privacy->export($this->em->find(TestUser::class, $luis->getId()) ?? self::fail('no user'));
        self::assertNotContains('my words', array_column($export['messages'], 'text'));
        self::assertNotContains($conversation, array_column($export['attachments'] ?? self::fail('no attachments'), 'conversation_uuid'), 'nothing is left after the purge');
    }

    public function testAChannelWhosePurgeBeganIsNeverRestorableAgainAndItsPurgeEnds(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $root    = $this->get(ChatService::class)->send($ana, $channel->getConversation(), 'root');
        $this->get(ChatThreads::class)->reply($ana, $root, 'reply', 'reply-1');
        $facade = $this->get(ChatChannelsInterface::class);
        $facade->deleteChannel($ana, $channel->getUuid(), 'Ops');
        $this->ageTrash($channel, 31);
        $trash = $this->get(ChatChannelTrash::class);
        self::assertSame(['channels' => 0, 'messages' => 1], $trash->purge(10, 1), 'a run cut after its first unit');

        // `channels.trash_days` raised since: the deletion is inside the window again, but part of the channel is gone.
        $this->ageTrash($channel, 1);
        self::assertSame([], $facade->trashedChannels($ana));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->restoreChannel($ana, $channel->getUuid()));
        self::assertSame(1, $trash->purge(10, 10)['channels'], 'the purge that began ends');
    }

    public function testABotCardIntoATrashedChannelIsRefused(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelsInterface::class)->deleteChannel($ana, $channel->getUuid(), 'Ops');
        $lines = $this->get(ChatMessageRepository::class)->count(['conversation' => $channel->getConversation()->getId()]);

        try {
            $this->get(ChatService::class)->postBotCard($channel->getConversation(), new ChatBotIdentity('deploys', 'Deploys'), 'Deployed');
            self::fail('a card into a channel in the trash');
        } catch (ChatNotFoundException $gone) {
            self::assertSame('not_found', $gone->getMessage());
        }
        self::assertSame($lines, $this->get(ChatMessageRepository::class)->count(['conversation' => $channel->getConversation()->getId()]));
    }

    public function testThePurgeDeletesTheChannelItsMessagesAndFilesInBoundedUnitsAndOnlyPastTheWindow(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $kept    = $this->createChannel($ana, 'Recent');
        $back    = $this->createChannel($ana, 'Back');
        $chat    = $this->get(ChatService::class);
        $root    = $chat->send($luis, $channel->getConversation(), 'root');
        $this->get(ChatThreads::class)->reply($ana, $root, 'reply', 'reply-1');
        $chat->send($luis, $channel->getConversation(), str_repeat('x', 10));
        $file = $this->attachment($channel->getConversation(), $luis, $root);
        $chat->send($ana, $kept->getConversation(), 'kept');
        $facade = $this->get(ChatChannelsInterface::class);
        foreach ([[$channel, 'Ops'], [$kept, 'Recent'], [$back, 'Back']] as [$row, $name]) {
            $facade->deleteChannel($ana, $row->getUuid(), $name);
        }
        $facade->restoreChannel($ana, $back->getUuid());
        $this->ageTrash($channel, 31);
        $changed        = $this->record(ChatChannelChangedEvent::class);
        $conversation   = $this->record(ChatConversationDeletedEvent::class);
        $conversationId = (int) $channel->getConversation()->getId();
        $trash          = $this->get(ChatChannelTrash::class);

        // One unit per run: the reply first, then the roots, then the channel.
        self::assertSame(['channels' => 0, 'messages' => 1], $trash->purge(10, 1));
        self::assertSame(['channels' => 0, 'messages' => 3], $trash->purge(10, 1)); // The line, the root, the other message.
        self::assertFalse(isset($changed->events[0]), 'nothing is said before the channel is gone');
        self::assertSame(['channels' => 1, 'messages' => 0], $trash->purge(10, 1));
        self::assertSame(['channels' => 0, 'messages' => 0], $trash->purge(10, 10), 'idempotent');

        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $channel->getId()));
        self::assertNull($this->em->find(ChatConversation::class, $conversationId));
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count(['conversation' => $conversationId]));
        self::assertSame(0, $this->em->getRepository(ChatParticipant::class)->count(['conversation' => $conversationId]));
        self::assertSame(0, $this->em->getRepository(ChatChannelRule::class)->count(['channel' => $channel->getId()]));
        $file = $this->em->find(ChatAttachment::class, $file) ?? self::fail('the file row stays until its object is removed');
        self::assertSame(ChatAttachmentState::Deleted->value, $file->getState());
        $purged = $changed->events[0] ?? self::fail('no purged event');
        self::assertSame('purged', $purged->change->value);
        self::assertSame(ChatChannelCapacity::System, $purged->actorCapacity);
        self::assertSame(ChatChannelOrigin::System, $purged->origin);
        self::assertNull($purged->actorRef);
        self::assertSame(['messages' => 0], $purged->details);
        self::assertSame($conversationId, $conversation->events[0]->conversationId);
        // The recent and the restored channels stay.
        self::assertNotNull($this->em->find(ChatChannel::class, $kept->getId()));
        $back = $this->em->find(ChatChannel::class, $back->getId()) ?? self::fail('restored channel purged');
        self::assertFalse($back->isDeleted());
        self::assertSame(2, $this->get(ChatMessageRepository::class)->count(['conversation' => $kept->getConversation()->getId()]), 'its line and its message');
    }

    public function testTheDailyPurgeCommandPurgesTheTrashFirst(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelsInterface::class)->deleteChannel($ana, $channel->getUuid(), 'Ops');
        $this->ageTrash($channel, 40);
        $command = $this->get(ChatPurgeCommand::class);
        $tester  = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--max-batches' => '5']));
        self::assertStringContainsString('Deleted 1 channel(s) from the trash.', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $channel->getId()));
    }

    public function testTheTrashWindowAndTheUndeletableMarkAreReadFromTheOwnedStore(): void
    {
        $owned = $this->get(ChatOwnedChannels::class);
        self::assertSame(30, $owned->trashDays());
        $views = $this->get(ChatChannelViews::class);
        $ana   = $this->user('Ana');
        $ops   = $this->createChannel($ana, 'Ops');
        self::assertTrue($views->channel($ops, $ana)['permissions']['delete']);

        // Without a delete policy only the configured names mark a channel.
        $plain = (new ReflectionClass($owned))->newInstanceWithoutConstructor();
        foreach (['undeletableNames' => ['general'], 'policy' => null] as $name => $value) {
            (new ReflectionProperty(ChatOwnedChannels::class, $name))->setValue($plain, $value);
        }
        self::assertFalse($plain->isUndeletable($ops));
        $general = $this->createChannel($ana, 'Genera1');
        self::assertTrue($plain->isUndeletable($general), 'a look-alike of a configured name');
    }

    public function testTheTrashListStopsAtItsLimit(): void
    {
        $ana    = $this->user('Ana');
        $facade = $this->get(ChatChannelsInterface::class);
        foreach (['Ops', 'Dev', 'Qa'] as $name) {
            $facade->deleteChannel($ana, $this->createChannel($ana, $name)->getUuid(), $name);
        }

        self::assertCount(2, $facade->trashedChannels($ana, null, 2));
        self::assertCount(3, $facade->trashedChannels($ana));
    }

    /**
     * Moves the channel's deletion back in time.
     */
    private function ageTrash(ChatChannel $channel, int $days): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE nowo_chat_channel SET deleted_at = ? WHERE id = ?',
            [(new DateTimeImmutable())->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:s'), $channel->getId()],
        );
        $this->em->clear();
    }

    /**
     * A stored file of the message (its row only; the bytes are not needed to purge it).
     */
    private function attachment(ChatConversation $conversation, TestUser $uploader, ChatMessage $message): int
    {
        $conversation = $this->em->find(ChatConversation::class, $conversation->getId()) ?? self::fail('no conversation');
        $uploader     = $this->em->find(TestUser::class, $uploader->getId()) ?? self::fail('no user');
        $file         = new ChatAttachment($conversation, $uploader, '0190a1b2-0000-7000-8000-00000000f11e', 'a.txt', 'txt', 'text/plain', 'file', 3, str_repeat('0', 64), null, null, new DateTimeImmutable());
        $this->em->persist($file);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_attachment SET message_id = ?, state = ? WHERE id = ?', [$message->getId(), ChatAttachmentState::Clean->value, $file->getId()]);

        return (int) $file->getId();
    }

    /**
     * The channel row an external key maps to now (read again).
     */
    private function mapped(string $externalKey): ?int
    {
        return $this->get(ChatImportRefRepository::class)->channelRef('org:acme', ['externalId' => $externalKey])?->getTargetId();
    }

    private static function assertRefused(string $code, int $status, callable $call): void
    {
        try {
            $call();
            self::fail('accepted; expected ' . $code);
        } catch (ChatChannelActionException $refused) {
            self::assertSame($code, $refused->error);
            self::assertSame($status, $refused->status);
        }
    }
}
