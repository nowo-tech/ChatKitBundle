<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use ReflectionMethod;

use function array_map;
use function count;
use function sort;

/**
 * 2.39 (spec 024, CK-IMPORT-INTO-CHANNEL): an import into an existing channel (kept as it is), the refusals of a target,
 * the name clash without a target (never a public copy next to a private channel), re-pointing a key, duplicates in
 * another channel, discards, and authorless channel lines.
 */
final class ChatImporterTargetTest extends ImportTestCase
{
    private const string KEY = 'slack:T1:C1';

    /**
     * The 2026-12-23 incident: a private channel exists with only its "created" line; an import of a public channel of
     * the same name must never create a public copy (`cofundadores-2`).
     */
    public function testANameClashWithAPrivateChannelNeverCreatesAPublicCopy(): void
    {
        $ana     = $this->user('Ana');
        $private = $this->createChannel($ana, 'cofundadores', ChatChannelVisibility::Private);
        $run     = $this->begin($ana);

        foreach ([false, true] as $allowSuffix) {
            try {
                $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'cofundadores', null, ChatChannelVisibility::Public, allowSuffix: $allowSuffix));
                self::fail('conflict');
            } catch (ChatImportException $refused) {
                self::assertSame(ChatImportException::CHANNEL_CONFLICT, $refused->reason);
                self::assertSame($private->getUuid(), $refused->channelUuid, 'the actor may choose it as the target');
                self::assertSame(ChatImportException::CONFLICT_NAME_TAKEN, $refused->conflictReason);
                self::assertFalse($refused->archived);
                self::assertSame(['reason' => 'channel_conflict', 'conflictReason' => 'name_taken', 'channelUuid' => $private->getUuid(), 'archived' => false], $refused->details());
            }
        }
        $this->em->clear();
        $names = array_map(static fn (ChatChannel $channel): string => $channel->getName() . ':' . $channel->getVisibility()->value, $this->em->getRepository(ChatChannel::class)->findAll());
        self::assertSame(['cofundadores:private'], $names);
        self::assertSame(0, $this->em->getRepository(ChatImportRef::class)->count([]));

        // A person who may not manage the private channel learns no uuid; an explicit new private channel is suffixed.
        $bob   = $this->user('Bob');
        $other = $this->begin($bob, 'job-2');
        try {
            $this->importer()->upsertChannel($other, new ChatImportChannel(self::KEY, 'cofundadores', null, ChatChannelVisibility::Public));
            self::fail('conflict');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_CONFLICT, $refused->reason);
            self::assertNull($refused->channelUuid);
            // Bob cannot see the private channel either: no `archived`, as for the uuid.
            self::assertSame(['reason' => 'channel_conflict', 'conflictReason' => 'name_taken'], $refused->details());
        }
        $copy = $this->importer()->upsertChannel($other, new ChatImportChannel(self::KEY, 'cofundadores', null, ChatChannelVisibility::Private, allowSuffix: true));
        self::assertSame('cofundadores-2', $copy->name);
        self::assertTrue($copy->renamed);
        self::assertSame(ChatImportChannelView::TARGET_CREATED, $copy->target);
        self::assertSame(ChatChannelVisibility::Private, $this->row($copy->channelKey)->getVisibility());
    }

    public function testTheVisibilityIsPrivateWhenTheHostGivesNone(): void
    {
        $run  = $this->begin($this->user('Ana'));
        $view = $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'general'));

        self::assertSame(ChatChannelVisibility::Private, $this->row($view->channelKey)->getVisibility());
    }

    public function testAnImportIntoAPrivateChannelKeepsItAsItIs(): void
    {
        $ana    = $this->user('Ana');
        $bob    = $this->user('Bob');
        $target = $this->createChannel($ana, 'cofundadores', ChatChannelVisibility::Private, [], [], 'Our own');
        $lines  = count($this->messagesOf($target->getKey()));
        $run    = $this->begin($ana);

        $view = $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'Cofundadores', 'Slack topic', ChatChannelVisibility::Public, [new ChatImportMember($bob, ChatChannelRole::Admin)], archived: true, targetChannelUuid: $target->getUuid()));
        self::assertSame([ChatImportChannelView::TARGET_EXISTING, $target->getUuid(), 'cofundadores', 0, 0], [$view->target, $view->channelUuid, $view->name, $view->count('membersAdded'), $view->count('membersSkipped')]);
        self::assertTrue($view->renamed, 'the stored name is not the source name');
        self::assertTrue($this->row($target->getKey())->isImporting(), 'hidden while importing');

        $chunk = $this->importer()->importMessages($run, $view->channelKey, [self::text('m1', $ana, 'From Slack', 1), self::text('m2', $ana, 'Reply', 2, 'm1')]);
        self::assertSame(2, $chunk->imported);
        $this->importer()->sealChannel($run, self::KEY);

        $row = $this->row($target->getKey());
        self::assertSame(['cofundadores', 'Our own', ChatChannelVisibility::Private, false, false], [$row->getName(), $row->getDescription(), $row->getVisibility(), $row->isArchived(), $row->isImporting()]);
        $rules = $this->em->getRepository(ChatChannelRule::class)->findBy(['channel' => $row]);
        self::assertSame(['admin'], array_map(static fn (ChatChannelRule $rule): string => $rule->getRole()->value, $rules), 'only Ana, admin; Bob was not added');
        $messages = $this->messagesOf($target->getKey());
        self::assertCount($lines + 3, $messages, 'the channel line, the two messages, the import line');
        self::assertSame(ChatMessage::KIND_SYSTEM, $messages[0]->getKind(), 'the channel line stays first');
        self::assertSame('From Slack', $messages[$lines]->getBody());
        self::assertTrue($messages[$lines + 2]->isSystem());
        $sealed = $this->importer()->status($run)->channels[0];
        self::assertSame([ChatImportChannelView::TARGET_EXISTING, self::KEY], [$sealed->target, $sealed->externalKey]);
    }

    public function testAddMembersAddsMembersOnlyAndNeverTheActor(): void
    {
        $ana      = $this->user('Ana');
        $bob      = $this->user('Bob');
        $luis     = $this->user('Luis');
        $stranger = $this->user('Stranger');
        $target   = $this->createChannel($ana, 'ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $run      = $this->begin($ana);

        $view = $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'ops', null, ChatChannelVisibility::Private, [
            new ChatImportMember($ana, ChatChannelRole::Member),
            new ChatImportMember($bob, ChatChannelRole::Admin),
            new ChatImportMember($luis, ChatChannelRole::Admin),
            new ChatImportMember($stranger),
        ], targetChannelUuid: $target->getUuid(), addMembers: true));

        self::assertSame([1, 1], [$view->count('membersAdded'), $view->count('membersSkipped')]);
        $this->em->clear();
        $roles = [];
        foreach ($this->em->getRepository(ChatChannelRule::class)->findAll() as $rule) {
            $roles[] = $rule->getUserReference() . '=' . $rule->getRole()->value;
        }
        sort($roles);
        $expected = [$ana->getId() . '=admin', $bob->getId() . '=member', $luis->getId() . '=member'];
        sort($expected);
        self::assertSame($expected, $roles);
        self::assertSame(ChatChannelVisibility::Public, $this->row($target->getKey())->getVisibility(), 'never changed');
    }

    public function testRefusalsOfATarget(): void
    {
        $ana      = $this->user('Ana');
        $bob      = $this->user('Bob');
        $mod      = $this->user('Mod');
        $stranger = $this->user('Stranger');
        $private  = $this->createChannel($ana, 'secret', ChatChannelVisibility::Private);
        $public   = $this->createChannel($ana, 'ops', ChatChannelVisibility::Public, [$bob->getChatPublicId() => ChatChannelRole::Member]);
        $archived = $this->createChannel($ana, 'old', ChatChannelVisibility::Public);
        $this->get(ChatChannelManager::class)->archive($ana, $archived, true, ChatChannelOrigin::Web);
        $elsewhere = $this->createChannel($stranger, 'theirs', ChatChannelVisibility::Public);

        $cases = [
            [$ana, 'ffffffff-ffff-7fff-bfff-ffffffffffff', ChatImportException::CHANNEL_NOT_FOUND],
            [$ana, $elsewhere->getUuid(), ChatImportException::CHANNEL_NOT_FOUND],
            [$mod, $private->getUuid(), ChatImportException::TARGET_FORBIDDEN],
            [$bob, $public->getUuid(), ChatImportException::TARGET_FORBIDDEN],
            [$bob, $private->getUuid(), ChatImportException::TARGET_FORBIDDEN],
            [$ana, $archived->getUuid(), ChatImportException::TARGET_FORBIDDEN],
            [null, $public->getUuid(), ChatImportException::TARGET_FORBIDDEN],
        ];
        foreach ($cases as $i => [$actor, $uuid, $reason]) {
            $run = $this->begin($actor, 'job-' . $i);
            try {
                $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'x', targetChannelUuid: $uuid));
                self::fail('refused: ' . $i);
            } catch (ChatImportException $refused) {
                self::assertSame($reason, $refused->reason, 'case ' . $i);
            }
        }

        // A moderator who is not a member may import into a public channel; a second run finds it busy.
        $first = $this->begin($mod, 'job-mod');
        self::assertSame(ChatImportChannelView::TARGET_EXISTING, $this->importer()->upsertChannel($first, new ChatImportChannel(self::KEY, 'ops', targetChannelUuid: $public->getUuid()))->target);
        $second = $this->begin($ana, 'job-busy');
        try {
            $this->importer()->upsertChannel($second, new ChatImportChannel('slack:T1:C9', 'ops', targetChannelUuid: $public->getUuid()));
            self::fail('busy');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_BUSY, $refused->reason);
        }
        // Another key of the same run into the same channel: one key per channel.
        try {
            $this->importer()->upsertChannel($first, new ChatImportChannel('slack:T1:C9', 'ops', targetChannelUuid: $public->getUuid()));
            self::fail('conflict');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_CONFLICT, $refused->reason);
            self::assertSame(ChatImportException::CONFLICT_KEY_IN_USE, $refused->conflictReason);
            self::assertNull($refused->archived);
        }
    }

    /**
     * 2.39: a name an archived channel holds says so to an actor who can see it (not choosable: archived), and never to
     * one who cannot; a console run (no actor) gets neither.
     */
    public function testANameClashWithAnArchivedChannelSaysSoOnlyToWhoCanSeeIt(): void
    {
        $ana      = $this->user('Ana');
        $archived = $this->createChannel($ana, 'old', ChatChannelVisibility::Private);
        $this->get(ChatChannelManager::class)->archive($ana, $archived, true, ChatChannelOrigin::Web);
        $this->createChannel($ana, 'news', ChatChannelVisibility::Public);
        $cases = [
            [$ana, 'old', ['reason' => 'channel_conflict', 'conflictReason' => 'name_taken', 'archived' => true]],
            [$this->user('Bob'), 'old', ['reason' => 'channel_conflict', 'conflictReason' => 'name_taken']],
            [null, 'old', ['reason' => 'channel_conflict', 'conflictReason' => 'name_taken']],
            // Carl sees the public channel (explorable) but may not manage it: `archived` without the uuid.
            [$this->user('Carl'), 'news', ['reason' => 'channel_conflict', 'conflictReason' => 'name_taken', 'archived' => false]],
        ];
        foreach ($cases as $i => [$actor, $name, $details]) {
            try {
                $this->importer()->upsertChannel($this->begin($actor, 'job-' . $i), new ChatImportChannel(self::KEY, $name, null, ChatChannelVisibility::Private));
                self::fail('conflict ' . $i);
            } catch (ChatImportException $refused) {
                self::assertSame($details, $refused->details(), 'case ' . $i);
                self::assertStringContainsString('(name_taken)', $refused->getMessage());
            }
        }
        self::assertSame(['reason' => 'conflict', 'retryAfterSeconds' => 1], (new ChatImportException(ChatImportException::CONFLICT, 1))->details());
    }

    public function testChannelLinesAreNotNativeMessagesButPeoplesMessagesAre(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'ops', ChatChannelVisibility::Public);
        $manager = $this->get(ChatChannelManager::class);
        $channel = $manager->update($ana, $channel, 'ops-team', false, ChatChannelVisibility::Private, null, ChatChannelOrigin::Web);
        $run     = $this->begin($ana);
        self::assertSame(ChatImportChannelView::TARGET_EXISTING, $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'ops', targetChannelUuid: $channel->getUuid()))->target);
        $this->importer()->discardChannel($run, self::KEY);

        $this->get(ChatService::class)->send($ana, $this->row($channel->getKey())->getConversation(), 'Hello');
        $again = $this->begin($ana, 'job-2');
        $this->expectExceptionObject(new ChatImportException(ChatImportException::CHANNEL_HAS_NATIVE_MESSAGES));
        $this->importer()->upsertChannel($again, new ChatImportChannel(self::KEY, 'ops', targetChannelUuid: $channel->getUuid()));
    }

    public function testADiscardKeepsTheTargetAndForgetsTheKey(): void
    {
        $ana    = $this->user('Ana');
        $target = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $lines  = count($this->messagesOf($target->getKey()));
        $run    = $this->begin($ana);
        $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'ops', targetChannelUuid: $target->getUuid()));
        $this->importer()->importMessages($run, self::KEY, [self::text('m1', $ana, 'One', 1)]);
        $this->importer()->discardChannel($run, self::KEY);

        $row = $this->row($target->getKey());
        self::assertFalse($row->isImporting());
        self::assertSame(['ops', ChatChannelVisibility::Private], [$row->getName(), $row->getVisibility()]);
        self::assertCount($lines, $this->messagesOf($target->getKey()));
        self::assertSame(0, $this->em->getRepository(ChatImportRef::class)->count([]), 'neither the channel nor the message mapping stays');
    }

    public function testAKeyMovesToAnotherTargetAndMessagesAreNeverWrittenTwice(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $copy = $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'general', null, ChatChannelVisibility::Public, [new ChatImportMember($ana)]));
        $this->importer()->importMessages($run, self::KEY, [self::text('slack:C1:1', $ana, 'One', 1), self::text('slack:C1:2', $ana, 'Two', 2)]);
        $this->importer()->sealChannel($run, self::KEY);
        $this->importer()->finish($run);

        $target = $this->createChannel($ana, 'general-team', ChatChannelVisibility::Private);
        $lines  = count($this->messagesOf($target->getKey()));
        $moved  = $this->begin($ana, 'job-2');
        $view   = $this->importer()->upsertChannel($moved, new ChatImportChannel(self::KEY, 'general', targetChannelUuid: $target->getUuid()));
        self::assertSame($target->getUuid(), $view->channelUuid);
        $chunk = $this->importer()->importMessages($moved, self::KEY, [self::text('slack:C1:1', $ana, 'One', 1), self::text('slack:C1:2', $ana, 'Two', 2), self::text('slack:C1:3', $ana, 'Three', 3)]);
        self::assertSame([1, 0, 2, 2], [$chunk->imported, $chunk->duplicates, $chunk->duplicatesElsewhere, $chunk->count('duplicatesElsewhere')]);
        $this->importer()->sealChannel($moved, self::KEY);
        $this->importer()->finish($moved);

        self::assertCount($lines + 2, $this->messagesOf($target->getKey()), 'Three and the import line');
        self::assertCount(3, $this->messagesOf($copy->channelKey), 'the previous channel keeps what it holds');

        // A later run without a target follows the key into the kept channel and leaves it as it is.
        $delta = $this->begin($ana, 'job-3');
        $again = $this->importer()->upsertChannel($delta, new ChatImportChannel(self::KEY, 'renamed-in-slack', 'Topic', ChatChannelVisibility::Public, [new ChatImportMember($this->user('Bob'))]));
        self::assertSame([$target->getUuid(), 'general-team', ChatImportChannelView::TARGET_EXISTING, 0], [$again->channelUuid, $again->name, $again->target, $again->count('membersAdded')]);
        self::assertSame(ChatChannelVisibility::Private, $this->row($target->getKey())->getVisibility());
    }

    public function testAKeyBeingImportedElsewhereCannotMove(): void
    {
        $ana    = $this->user('Ana');
        $target = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $run    = $this->begin($ana);
        $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'general'));

        try {
            $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'general', targetChannelUuid: $target->getUuid()));
            self::fail('conflict');
        } catch (ChatImportException $refused) {
            self::assertSame(['reason' => 'channel_conflict', 'conflictReason' => 'key_importing'], $refused->details());
        }
    }

    public function testAResumedTargetAndADanglingMapping(): void
    {
        $ana    = $this->user('Ana');
        $target = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $run    = $this->begin($ana);
        $input  = new ChatImportChannel(self::KEY, 'ops', targetChannelUuid: $target->getUuid());
        $first  = $this->importer()->upsertChannel($run, $input);
        self::assertSame($first->channelUuid, $this->importer()->upsertChannel($run, $input)->channelUuid, 'a resumed upsert');
        $this->importer()->sealChannel($run, self::KEY);
        try {
            $this->importer()->upsertChannel($run, $input);
            self::fail('sealed');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_SEALED, $refused->reason);
        }

        // A mapping whose channel is gone points at the next channel the key gets.
        $this->em->createQuery('UPDATE ' . ChatImportRef::class . ' r SET r.targetId = 999999')->execute();
        $other = $this->begin($ana, 'job-2');
        $made  = $this->importer()->upsertChannel($other, new ChatImportChannel(self::KEY, 'fresh'));
        self::assertSame(ChatImportChannelView::TARGET_CREATED, $made->target);
        $this->em->clear();
        $refs = $this->em->getRepository(ChatImportRef::class)->findBy(['kind' => ChatImportRef::CHANNEL]);
        self::assertCount(1, $refs);
        self::assertSame((int) $this->row($made->channelKey)->getId(), $refs[0]->getTargetId());
    }

    /**
     * A mapping that a racing run moved between the first read and the lock is `conflict` (retried by the host). Two
     * workers cannot interleave in one test, so the lock check is called with a stale read.
     */
    public function testAMappingMovedUnderTheLockIsAConflict(): void
    {
        $ana    = $this->user('Ana');
        $first  = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $second = $this->createChannel($ana, 'dev', ChatChannelVisibility::Private);
        $run    = $this->begin($ana);
        $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'ops', targetChannelUuid: $first->getUuid()));
        $ref = $this->em->getRepository(ChatImportRef::class)->findOneBy(['kind' => ChatImportRef::CHANNEL]) ?? self::fail('ref');

        $importer = $this->get(ChatImporter::class);
        $method   = new ReflectionMethod(ChatImporter::class, 'assertMapped');
        $check    = static fn (?ChatImportRef $ref, ?ChatChannel $mapped): mixed => $method->invoke($importer, $ref, $mapped);
        $check(null, null);
        $check($ref, $this->row($first->getKey()));
        try {
            $check($ref, $this->row($second->getKey()));
            self::fail('moved');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CONFLICT, $refused->reason);
            self::assertSame(1, $refused->retryAfterSeconds);
        }
    }

    public function testChannelLinesHaveNoAuthorName(): void
    {
        $ana       = $this->user('Ana');
        $channel   = $this->createChannel($ana, 'ops', ChatChannelVisibility::Public);
        $presenter = $this->get(ChatPresenter::class);
        $messages  = $this->messagesOf($channel->getKey());
        $line      = $messages[0];
        self::assertTrue($line->isSystem());
        $viewer = $this->em->find(TestUser::class, $ana->getId()) ?? self::fail('ana');
        self::assertNull($presenter->message($line, $viewer)['authorName']);
        self::assertSame(ChatMessage::KIND_SYSTEM, $presenter->message($line, $viewer)['kind']);

        $summary = $presenter->conversation($line->getConversation(), $viewer, null, null, true, 0, $line);
        self::assertIsArray($summary['lastMessage']);
        self::assertNull($summary['lastMessage']['authorName']);
        self::assertTrue($summary['lastMessage']['system']);
    }
}
