<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Repository;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\ChatKitBundle\ClientApi\ChatClientCursor;
use Nowo\ChatKitBundle\Doctrine\ChatKitRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatReactionRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function array_slice;
use function assert;
use function json_encode;
use function range;

/**
 * Repositories on SQLite: unique cardinalities, list scope, cursor pages, unread counts in one query, open
 * support counter, batched retention purge and per-user settings.
 */
final class ChatRepositoriesTest extends DatabaseTestCase
{
    public function testListPagesUnreadSupportAndPurge(): void
    {
        $em   = $this->em;
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $eve  = $this->user('Eve');

        $dm         = ChatConversation::direct($ana, $luis);
        $foreignDm  = ChatConversation::direct($luis, $eve);
        $channel    = ChatConversation::channel('project:acme');
        $anaSupport = ChatConversation::support($ana);
        $eveSupport = ChatConversation::support($eve);
        foreach ([$dm, $foreignDm, $channel, $anaSupport, $eveSupport] as $conversation) {
            $em->persist($conversation);
        }
        $dm->touch(new DateTimeImmutable('-1 minute'));
        $channel->touch(new DateTimeImmutable('-2 minutes'));
        $anaSupport->touch(new DateTimeImmutable('-3 minutes'));
        $eveSupport->touch(new DateTimeImmutable('-4 minutes'));
        $eveSupport->resolve($ana);

        $old     = new ChatMessage($dm, $luis, 'old', '<p>old</p>', new DateTimeImmutable('-400 days'));
        $m1      = new ChatMessage($dm, $luis, 'one', '<p>one</p>');
        $m2      = new ChatMessage($dm, $ana, 'two', '<p>two</p>');
        $m3      = new ChatMessage($dm, $luis, 'three', '<p>three</p>');
        $deleted = new ChatMessage($dm, $luis, 'gone', '<p>gone</p>');
        $deleted->delete($luis);
        $channelMsg = new ChatMessage($channel, $luis, 'hello all', '<p>hello all</p>');
        $question   = new ChatMessage($anaSupport, $ana, 'help', '<p>help</p>');
        foreach ([$old, $m1, $m2, $m3, $deleted, $channelMsg, $question] as $message) {
            $em->persist($message);
        }
        $anaInDm = new ChatParticipant($dm, $ana);
        $em->persist($anaInDm);
        $em->persist(new ChatParticipant($dm, $luis));
        $em->persist(new ChatParticipant($foreignDm, $luis));
        $em->persist(new ChatParticipant($foreignDm, $eve));
        $em->persist(new ChatParticipant($anaSupport, $ana));
        $em->persist(new ChatParticipant($eveSupport, $eve));
        $em->persist(new ChatReaction($m1, $ana, '👍'));
        $em->flush();
        $anaInDm->markReadUpTo((int) $m1->getId());
        $em->flush();

        $conversations = $em->getRepository(ChatConversation::class);
        $messages      = $em->getRepository(ChatMessage::class);
        self::assertInstanceOf(ChatConversationRepository::class, $conversations);
        self::assertInstanceOf(ChatMessageRepository::class, $messages);

        self::assertSame($dm, $conversations->findOneByUuid($dm->getUuid()));
        self::assertSame($dm, $conversations->findDirect($luis, $ana));
        self::assertNull($conversations->findDirect($ana, $eve));
        self::assertSame($channel, $conversations->findChannel('project:acme'));
        self::assertSame($anaSupport, $conversations->findSupportFor($ana));

        // Member: own DM, an allowed channel, own support thread — newest first.
        self::assertSame([$dm, $channel, $anaSupport], $conversations->findListForUser($ana, ['project:acme'], false, 10));
        self::assertSame([$dm], $conversations->findListForUser($ana, [], false, 1));
        self::assertNotContains($channel, $conversations->findListForUser($ana, [], false, 10), 'a channel not offered is not listed');
        self::assertSame([$channel, $anaSupport], $conversations->findListForUser($ana, ['project:acme'], false, 10, $dm->getLastMessageAt()));

        // Support agent: every support thread, never someone else's DM.
        $agentList = $conversations->findListForUser($ana, [], true, 10);
        self::assertContains($anaSupport, $agentList);
        self::assertNotContains($eveSupport, $conversations->findListForUser($luis, [], true, 10), 'an empty support thread stays out of other agents\' lists');
        self::assertNotContains($foreignDm, $agentList);
        self::assertSame(1, $conversations->countOpenSupport());
        self::assertSame([$anaSupport], $conversations->findSupportInbox('open', $ana, 10));
        self::assertSame([$anaSupport], $conversations->findSupportInbox(null, $ana, 10), 'never-written threads are left out');

        // Cursor pages, oldest first; catch-up after an id.
        self::assertSame([$m3, $deleted], $messages->findPage($dm, 2));
        self::assertSame([$m1, $m2], $messages->findPage($dm, 2, (int) $m3->getId()));
        self::assertSame([$m2, $m3], $messages->findPage($dm, 2, null, (int) $m1->getId()));
        self::assertSame($deleted, $messages->findLatest($dm));
        self::assertSame($m2, $messages->findOneInConversation($dm, $m2->getUuid()));
        self::assertNull($messages->findOneInConversation($channel, $m2->getUuid()), 'uuid of another conversation');
        self::assertSame([(int) $dm->getId() => $deleted, (int) $channel->getId() => $channelMsg], $messages->findLatestByConversationIds([(int) $dm->getId(), (int) $channel->getId()]));
        self::assertSame([], $messages->findLatestByConversationIds([]));
        self::assertSame([], $messages->findLatestByConversationIds([(int) $foreignDm->getId()]));

        // Unread: after the cursor, not own, not deleted; no participant row → every foreign message.
        $unread = $messages->countUnreadByConversation((int) $ana->getId(), [(int) $dm->getId(), (int) $channel->getId()]);
        self::assertSame([(int) $dm->getId() => 1, (int) $channel->getId() => 1], $unread);
        self::assertSame([], $messages->countUnreadByConversation((int) $ana->getId(), []));

        $participants = $em->getRepository(ChatParticipant::class);
        self::assertInstanceOf(ChatParticipantRepository::class, $participants);
        self::assertCount(6, $participants->findAll());
        self::assertSame([], $participants->findReaders($dm, $ana));
        self::assertSame([$anaInDm], $participants->findReaders($dm, $luis));
        self::assertSame([(int) $luis->getId()], $conversations->findDirectPeerIds($ana));
        self::assertInstanceOf(ChatReactionRepository::class, $em->getRepository(ChatReaction::class));

        // Retention purge in batches (reactions first).
        self::assertSame(1, $messages->purgeOlderThan(new DateTimeImmutable('-365 days'), 100));
        self::assertSame(0, $messages->purgeOlderThan(new DateTimeImmutable('-365 days'), 100));
        self::assertSame(5, $messages->purgeOlderThan(new DateTimeImmutable('+1 day'), 5));
        self::assertCount(0, $em->getRepository(ChatReaction::class)->findAll());
    }

    /**
     * 2.18.1: two conversations active in the same second, the older id with the later microseconds (kept in memory by
     * the manager that touched them, never stored): newest id first, as the SQL order and the client API cursor, and a
     * cursor page of one never skips or repeats either.
     */
    public function testSameSecondTieIsBrokenByIdAcrossBranchesAndCursor(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $dm      = ChatConversation::direct($ana, $luis);
        $channel = ChatConversation::channel('project:acme');
        $this->em->persist($dm);
        $this->em->persist($channel);
        $this->em->persist(new ChatParticipant($dm, $ana));
        $this->em->flush();
        self::assertLessThan((int) $channel->getId(), (int) $dm->getId());

        $base = new DateTimeImmutable('-1 hour');
        $at   = static fn (int $microseconds): DateTimeImmutable => $base->setTime((int) $base->format('G'), (int) $base->format('i'), (int) $base->format('s'), $microseconds);
        $dm->touch($at(900000));
        $channel->touch($at(100000));
        $this->em->flush();

        $conversations = $this->em->getRepository(ChatConversation::class);
        self::assertInstanceOf(ChatConversationRepository::class, $conversations);
        self::assertSame([$channel, $dm], $conversations->findListForUser($ana, ['project:acme'], false, 10));

        $first = $conversations->findListForUser($ana, ['project:acme'], false, 1);
        self::assertSame([$channel], $first);
        $position = ChatClientCursor::read(ChatClientCursor::after($first[0]));
        self::assertNotNull($position);
        self::assertSame([$dm], $conversations->findListForUser($ana, ['project:acme'], false, 1, $position[0], $position[1]));
        $position = ChatClientCursor::read(ChatClientCursor::after($dm));
        self::assertNotNull($position);
        self::assertSame([], $conversations->findListForUser($ana, ['project:acme'], false, 1, $position[0], $position[1]));
    }

    public function testOneDirectConversationPerPair(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');

        $this->em->persist(ChatConversation::direct($ana, $luis));
        $this->em->persist(ChatConversation::direct($luis, $ana));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testOneConversationPerChannelKey(): void
    {
        $this->em->persist(ChatConversation::channel('project:acme'));
        $this->em->persist(ChatConversation::channel('project:acme'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testUserSettingsDefaultUntilSaved(): void
    {
        $ana        = $this->user('Ana');
        $luis       = $this->user('Luis');
        $repository = $this->em->getRepository(ChatUserSettings::class);
        self::assertInstanceOf(ChatUserSettingsRepository::class, $repository);

        $defaults = $repository->forUser($ana);
        self::assertNull($defaults->getId());
        self::assertSame('pop', $defaults->getSound());

        $defaults->setSound('chime');
        $defaults->setPushEnabled(true);
        $this->em->persist($defaults);
        $this->em->flush();
        $this->em->clear();

        $ana  = $this->em->find($ana::class, $ana->getId());
        $luis = $this->em->find($luis::class, $luis->getId());
        self::assertNotNull($ana);
        self::assertNotNull($luis);
        self::assertSame('chime', $repository->forUser($ana)->getSound());
        $many = $repository->forUsers([$ana, $luis]);
        self::assertTrue($many[(int) $ana->getId()]->isPushEnabled());
        self::assertFalse($many[(int) $luis->getId()]->isPushEnabled());
        self::assertSame([], $repository->forUsers([]));
    }

    public function testUserSettingsAreMemoizedUntilReset(): void
    {
        $ana        = $this->user('Ana');
        $repository = $this->get(ChatUserSettingsRepository::class);
        $saved      = $repository->forUser($ana);
        $saved->setSound('chime');
        $this->em->persist($saved);
        $this->em->flush();
        $repository->reset();

        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $first = $repository->forUser($ana);
        self::assertSame($first, $repository->forUser($ana), 'memoized: same instance');
        self::assertSame(1, $counter->count(), 'one query for repeated reads of the same user');

        $repository->reset();
        self::assertSame('chime', $repository->forUser($ana)->getSound());
        self::assertSame(2, $counter->count(), 'reset() clears the memo: the next read queries again');

        $this->em->clear();
        $reloaded = $repository->forUser($ana);
        self::assertTrue($this->em->contains($reloaded), 'a memo detached by clear() is read again');
        self::assertSame(3, $counter->count());

        // Unsaved defaults are memoized too; users without an id are never memoized.
        $luis = $this->user('Luis');
        $counter->clear();
        $defaults = $repository->forUser($luis);
        self::assertNull($defaults->getId());
        self::assertSame($defaults, $repository->forUser($luis));
        self::assertSame(1, $counter->count(), 'unsaved defaults are memoized as well');
        $ghost = new TestUser('Ghost', 'ghost@example.test');
        self::assertNotSame($repository->forUser($ghost), $repository->forUser($ghost));

        // The kernel resets it between requests / messages (`kernel.reset`, FrankenPHP worker mode).
        $repository->forUser($ana);
        $before    = $counter->count();
        $container = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $resetter = $container->get('services_resetter');
        assert($resetter instanceof ResetInterface);
        $resetter->reset();
        $this->get(ChatUserSettingsRepository::class)->forUser($ana);
        self::assertSame($before + 1, $counter->count(), 'services_resetter clears the memo');
    }

    /**
     * 2.26 (audit ZNM-L1): the sidebar state is merged into the latest stored row, and a first write that loses the
     * unique key to another request merges over that request's row instead of failing.
     */
    public function testTheSidebarStateMergesIntoTheStoredRowAndSurvivesAFirstWriteRace(): void
    {
        $ana      = $this->user('Ana');
        $registry = $this->get(ManagerRegistry::class);
        $refs     = $this->get(ChatUserReferences::class);
        assert($registry instanceof ManagerRegistry);
        assert($refs instanceof ChatUserReferences);
        // Another request writes Ana's first row while this one is about to insert it.
        $racing = new class($registry, $refs) extends ChatUserSettingsRepository {
            public int $lost = 0;

            protected function insertRow(ChatUserSettings $settings): ?UniqueConstraintViolationException
            {
                $other = new ChatUserSettings($settings->getUser());
                $other->setSidebarState(['channels' => true, 'dm' => true], 'recent');
                ChatKitRows::insert($this->getEntityManager(), $other);
                $lost = parent::insertRow($settings);
                $this->lost += $lost instanceof UniqueConstraintViolationException ? 1 : 0;

                return $lost;
            }
        };
        $row = $racing->mergeSidebarState($ana, ['conversations' => true, 'dm' => false], 'unread', ['channels', 'conversations', 'dm']);
        self::assertSame(1, $racing->lost);
        self::assertSame(['collapsed' => ['conversations' => true, 'dm' => false, 'channels' => true], 'mode' => 'unread'], $row->getSidebarState(), 'merged over the row that won');
        self::assertTrue($this->em->isOpen());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_user_settings'));

        // Another tab's write since this request read the row is kept: the merge starts from the latest stored state.
        $repository = $this->get(ChatUserSettingsRepository::class);
        self::assertSame('unread', $repository->forUser($ana)->getSidebarState()['mode']);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_user_settings SET sidebar_state = ? WHERE id = ?', [json_encode(['collapsed' => ['channels' => false, 'gone' => true], 'mode' => 'recent']), $row->getId()]);
        $again = $repository->mergeSidebarState($ana, ['dm' => true], null, ['channels', 'conversations', 'dm']);
        // 2.38 (spec 023): a section the viewer does not see now keeps its fold, after the visible ones.
        self::assertSame(['collapsed' => ['dm' => true, 'channels' => false, 'gone' => true], 'mode' => 'recent'], $again->getSidebarState(), 'a section not visible now keeps its fold');
        self::assertSame($again, $repository->forUser($ana), 'the memo holds the stored row');
        // Only the mode: every stored fold is kept.
        self::assertSame(['dm' => true, 'channels' => false, 'gone' => true], $repository->mergeSidebarState($ana, [], 'unread', [])->getSidebarState()['collapsed']);
        // At the key limit, the folds of sections not visible now go first; the ones sent and the visible ones stay.
        $full = [];
        foreach (range(1, ChatUserSettings::SIDEBAR_STATE_MAX_KEYS) as $i) {
            $full['hidden' . $i] = true;
        }
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_user_settings SET sidebar_state = ? WHERE id = ?', [json_encode(['collapsed' => ['channels' => true] + $full, 'mode' => 'recent']), $row->getId()]);
        $repository->reset();
        $capped = $repository->mergeSidebarState($ana, ['dm' => false], null, ['channels', 'dm'])->getSidebarState()['collapsed'];
        self::assertCount(ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, $capped);
        self::assertSame(['dm' => false, 'channels' => true], array_slice($capped, 0, 2, true), 'sent first, then the visible sections');
        self::assertArrayNotHasKey('hidden' . ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, $capped, 'the last hidden fold is dropped');

        // A new person: the plain first write.
        $luis = $this->user('Luis');
        self::assertSame(['collapsed' => ['conversations' => true], 'mode' => 'recent'], $repository->mergeSidebarState($luis, ['conversations' => true], null, ['conversations'])->getSidebarState());
    }

    /**
     * 2.34 (client API, the person): locked() changes the person's row under a write lock; a first write that loses the
     * unique key to another request changes that request's row instead (its change is kept); a refused claim writes
     * nothing; a failing change writes nothing of itself (audit ZOW-M1: the defaults row, written before the locked
     * unit, stays and reads as the defaults).
     */
    public function testLockedChangesTheLatestRowAndSurvivesAFirstWriteRace(): void
    {
        $ana      = $this->user('Ana');
        $registry = $this->get(ManagerRegistry::class);
        $refs     = $this->get(ChatUserReferences::class);
        assert($registry instanceof ManagerRegistry);
        assert($refs instanceof ChatUserReferences);
        $racing = new class($registry, $refs) extends ChatUserSettingsRepository {
            public int $lost = 0;

            protected function insertRow(ChatUserSettings $settings): ?UniqueConstraintViolationException
            {
                $other = new ChatUserSettings($settings->getUser());
                $other->setVolume(10);
                ChatKitRows::insert($this->getEntityManager(), $other);
                $lost = parent::insertRow($settings);
                $this->lost += $lost instanceof UniqueConstraintViolationException ? 1 : 0;

                return $lost;
            }
        };
        $sound = $racing->locked($ana, static function (ChatUserSettings $row): string {
            $row->setSendKey('ctrl_enter');

            return $row->getSendKey();
        });
        self::assertSame('ctrl_enter', $sound);
        self::assertSame(1, $racing->lost);
        self::assertTrue($this->em->isOpen());
        self::assertSame([10, 'ctrl_enter'], [(int) $this->em->getConnection()->fetchOne('SELECT volume FROM nowo_chat_user_settings'), (string) $this->em->getConnection()->fetchOne('SELECT send_key FROM nowo_chat_user_settings')], 'both changes kept');

        $repository = $this->get(ChatUserSettingsRepository::class);
        $refusal    = null;
        try {
            $repository->locked($ana, static fn (ChatUserSettings $row): null => null, static fn (): bool => false);
        } catch (Throwable $refused) {
            $refusal = $refused;
        }
        self::assertInstanceOf(ChatIdempotencyConflict::class, $refusal, 'a refused claim aborts the unit');
        $luis    = $this->user('Luis');
        $refusal = null;
        try {
            $repository->locked($luis, static function (ChatUserSettings $row): bool {
                $row->setVolume(1);
                if ($row->getId() !== null) {
                    throw new InvalidArgumentException('refused');
                }

                return true;
            });
        } catch (Throwable $refused) {
            $refusal = $refused;
        }
        self::assertInstanceOf(InvalidArgumentException::class, $refusal, 'the change refused');
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_user_settings'), 'Luis\'s defaults row, written before the unit');
        $this->em->clear();
        self::assertSame('pop', $this->get(ChatUserSettingsRepository::class)->locked($luis, static fn (ChatUserSettings $row): string => $row->getSound()));
    }

    /**
     * 2.34: runRecorded() records a short list of strings with the key, answers it on a replay, and refuses the key
     * for another request.
     */
    public function testRecordedKeysReplayWhatTheyRecorded(): void
    {
        $ana         = $this->user('Ana');
        $idempotency = $this->get(ChatIdempotency::class);
        $settings    = $this->get(ChatUserSettingsRepository::class);
        $runs        = 0;
        $write       = static function (Closure $claim, Closure $complete) use ($settings, $ana, &$runs): array {
            return $settings->locked($ana, static function () use ($complete, &$runs): array {
                ++$runs;
                $complete(['7']);

                return ['7'];
            }, $claim);
        };
        self::assertSame([['7'], false], $idempotency->runRecorded($ana, 'client:x', ChatIdempotency::hash(['a']), $write));
        self::assertSame([['7'], true], $idempotency->runRecorded($ana, 'client:x', ChatIdempotency::hash(['a']), $write));
        self::assertSame(1, $runs);
        $this->expectExceptionMessage('idempotency_mismatch');
        $idempotency->runRecorded($ana, 'client:x', ChatIdempotency::hash(['b']), $write);
    }
}
