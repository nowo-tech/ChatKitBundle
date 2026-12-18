<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Repository\ChatReactionRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function mb_ord;
use function sort;

/**
 * 2.25 (audit ZMP-M1, ZMP-L1), on every database of the CI matrix: one person's different emoji on one message are
 * different reactions (native toggle and import). The emoji column gets the exact collation, so MySQL / MariaDB
 * `_unicode_ci` no longer weighs every emoji the same. On a schema that still folds them (the UPGRADING ALTER not run),
 * the native toggle never removes the other emoji and the import drops and counts the second one instead of failing.
 */
final class ChatImporterReactionEmojiTest extends ImportTestCase
{
    public function testOnePersonsTwoEmojiAreTwoNativeReactions(): void
    {
        [$first, $second] = $this->twoEmoji();
        $ana              = $this->user('Ana');
        $message          = $this->nativeMessage($ana);
        $service          = $this->get(ChatService::class);

        $service->toggleReaction($ana, $message, $first);
        $service->toggleReaction($ana, $message, $second);
        self::assertSame($this->sorted([$first, $second]), $this->emojiOf($message));

        $service->toggleReaction($ana, $message, $second);
        self::assertSame([$first], $this->emojiOf($message), 'toggling one emoji leaves the other');
    }

    public function testOnePersonsTwoEmojiAndARepeatedEntryAreImported(): void
    {
        [$first, $second] = $this->twoEmoji();
        $ana              = $this->user('Ana');
        $bea              = $this->user('Bea');
        $run              = $this->begin($ana);
        $view             = $this->upsert($run);
        $chunk            = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Hi', self::at(1), reactions: [
            new ChatImportReaction($first, [$ana]),
            new ChatImportReaction($second, [$ana, $bea]),
            // A source's variant mapped to the same emoji: one emoji, each person once (ZMP-L1).
            new ChatImportReaction($first, [$ana, $bea]),
        ])]);

        self::assertSame([4, 0, 0], [$chunk->count('reactions'), $chunk->count('reactionsDropped'), $chunk->count('reactorsDropped')]);
        self::assertSame(4, $this->em->getRepository(ChatReaction::class)->count([]));
    }

    public function testAFoldingSchemaNeverLosesAReactionNorFailsTheChunk(): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // Only MySQL / MariaDB collations fold emoji; the other platforms compare them byte for byte already.
            self::assertTrue($connection->createSchemaManager()->tablesExist(['nowo_chat_reaction']));

            return;
        }
        // The schema of a host that has not run the 2.25 ALTER.
        $connection->executeStatement('ALTER TABLE nowo_chat_reaction MODIFY emoji VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
        [$first, $second] = $this->twoEmoji();
        $ana              = $this->user('Ana');
        $message          = $this->nativeMessage($ana);
        $service          = $this->get(ChatService::class);
        $service->toggleReaction($ana, $message, $first);
        $service->toggleReaction($ana, $message, $second);
        self::assertSame([$first], $this->emojiOf($message), 'the other emoji is kept, never removed');

        $run   = $this->begin($ana);
        $view  = $this->upsert($run);
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Hi', self::at(1), reactions: [
            new ChatImportReaction($first, [$ana]),
            new ChatImportReaction($second, [$ana]),
        ])]);
        self::assertSame([1, 1, 1], [$chunk->imported, $chunk->count('reactions'), $chunk->count('reactionsDropped')]);
    }

    public function testAFoldedLookupOfAnotherEmojiIsNotThisReaction(): void
    {
        [$first, $second] = $this->twoEmoji();
        $ana              = $this->user('Ana');
        $message          = $this->nativeMessage($ana);
        $folded           = new ChatReaction($message, $ana, $first, new DateTimeImmutable());
        // What a folding collation answers for the second emoji: the person's first one.
        $registry = $this->kernel->getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $repository = $this->getMockBuilder(ChatReactionRepository::class)->setConstructorArgs([$registry])->onlyMethods(['findOneBy'])->getMock();
        $repository->method('findOneBy')->willReturn($folded);

        self::assertNull($repository->findOneFor($message, $ana, $second));
        self::assertSame($folded, $repository->findOneFor($message, $ana, $first));
    }

    /**
     * Two accepted emoji outside the Basic Multilingual Plane (the ones `_unicode_ci` weighs the same).
     *
     * @return array{string, string}
     */
    private function twoEmoji(): array
    {
        /** @var list<string> $accepted */
        $accepted = $this->kernel->getContainer()->getParameter('nowo_chat_kit.accepted_reactions');
        $wide     = array_values(array_filter($accepted, static fn (string $emoji): bool => mb_ord($emoji) > 0xFFFF));
        self::assertGreaterThanOrEqual(2, count($wide));

        return [$wide[0], $wide[1]];
    }

    private function nativeMessage(TestUser $author): ChatMessage
    {
        $conversation = $this->createChannel($author, 'Native room')->getConversation();

        return $this->get(ChatService::class)->send($author, $conversation, 'Hola');
    }

    /**
     * @return list<string>
     */
    private function emojiOf(ChatMessage $message): array
    {
        $this->em->clear();

        return $this->sorted(array_map(static fn (ChatReaction $reaction): string => $reaction->getEmoji(), $this->em->getRepository(ChatReaction::class)->findBy(['message' => $message->getId()])));
    }

    /**
     * @param list<string> $emoji
     *
     * @return list<string>
     */
    private function sorted(array $emoji): array
    {
        sort($emoji);

        return $emoji;
    }
}
