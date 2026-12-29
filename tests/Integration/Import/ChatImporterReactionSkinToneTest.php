<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_map;
use function array_replace_recursive;
use function sort;

/**
 * 2.50 (CK-REACTION-TONES), on every database of the CI matrix: with `reaction_skin_tones`, the import keeps a toned
 * reaction under the same rule as `react` (an accepted modifier base plus exactly one Fitzpatrick modifier, the base
 * without VS16), stored exactly: the base and its toned forms are different reactions of one person. Anything else is
 * dropped and counted. Off, a toned reaction is dropped, as before.
 */
final class ChatImporterReactionSkinToneTest extends ImportTestCase
{
    protected function chatKitConfig(): array
    {
        return array_replace_recursive(parent::chatKitConfig(), ['profiles' => ['default' => ['reaction_skin_tones' => $this->name() !== 'testOffDropsTones']]]);
    }

    public function testTonedReactionsAreKeptExactly(): void
    {
        $ana   = $this->user('Ana');
        $bea   = $this->user('Bea');
        $run   = $this->begin($ana);
        $view  = $this->upsert($run);
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Hi', self::at(1), reactions: [
            new ChatImportReaction('👍', [$ana]),
            new ChatImportReaction("👍\u{1F3FB}", [$ana, $bea]),
            new ChatImportReaction("👍\u{1F3FF}", [$bea]),
            new ChatImportReaction("✌\u{1F3FD}", [$ana]),
            // Refused: a non-modifier base, two modifiers, VS16 kept before the modifier, a ZWJ sequence.
            new ChatImportReaction("🚀\u{1F3FB}", [$ana]),
            new ChatImportReaction("👍\u{1F3FB}\u{1F3FB}", [$ana]),
            new ChatImportReaction("✌\u{FE0F}\u{1F3FD}", [$ana]),
            new ChatImportReaction("🤷\u{1F3FB}\u{200D}\u{2640}\u{FE0F}", [$ana]),
        ])]);

        self::assertSame([5, 4], [$chunk->count('reactions'), $chunk->count('reactionsDropped')]);
        $this->em->clear();
        $stored = array_map(static fn (ChatReaction $row): string => $row->getEmoji(), $this->em->getRepository(ChatReaction::class)->findAll());
        sort($stored);
        $expected = ['👍', "👍\u{1F3FB}", "👍\u{1F3FB}", "👍\u{1F3FF}", "✌\u{1F3FD}"];
        sort($expected);
        self::assertSame($expected, $stored);
    }

    public function testOffDropsTones(): void
    {
        $ana   = $this->user('Ana');
        $run   = $this->begin($ana);
        $view  = $this->upsert($run);
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Hi', self::at(1), reactions: [
            new ChatImportReaction('👍', [$ana]),
            new ChatImportReaction("👍\u{1F3FB}", [$ana]),
        ])]);

        self::assertSame([1, 1], [$chunk->count('reactions'), $chunk->count('reactionsDropped')]);
    }
}
