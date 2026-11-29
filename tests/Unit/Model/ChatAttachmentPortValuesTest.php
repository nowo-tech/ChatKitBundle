<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Model;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreview;
use Nowo\ChatKitBundle\Model\ChatLinkUnfurl;
use Nowo\ChatKitBundle\Model\ChatStoredFile;
use Nowo\ChatKitBundle\Unfurl\ChatUnfurlText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function hash;
use function str_repeat;

/**
 * 2.12 (spec 008): the port value objects refuse what ChatKit would not store, and the unfurl sanitizer keeps plain
 * text and host images only.
 */
final class ChatAttachmentPortValuesTest extends TestCase
{
    public function testAStoredFileNeedsAKeyASizeAndAHash(): void
    {
        $file = new ChatStoredFile('0190a0a0-0000-7000-8000-000000000000', 5, hash('sha256', 'bytes'));
        self::assertSame(5, $file->size);
        foreach ([['', 1, hash('sha256', 'x'), 'invalid_storage_key'], [str_repeat('a', 37), 1, hash('sha256', 'x'), 'invalid_storage_key'], ['a/b', 1, hash('sha256', 'x'), 'invalid_storage_key'], ['.', 1, hash('sha256', 'x'), 'invalid_storage_key'], ['..', 1, hash('sha256', 'x'), 'invalid_storage_key'], ['k', 0, hash('sha256', 'x'), 'invalid_size'], ['k', 1, 'ABC', 'invalid_sha256']] as [$key, $size, $sha, $error]) {
            try {
                new ChatStoredFile($key, $size, $sha);
                self::fail($error);
            } catch (InvalidArgumentException $refused) {
                self::assertSame($error, $refused->getMessage());
            }
        }
    }

    /**
     * @param array{0: string, 1: int|null, 2: int|null} $values
     */
    #[DataProvider('invalidPreviews')]
    public function testAPreviewIsAFrameOrAnImageWithSaneDimensions(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ChatAttachmentPreview(...$values);
    }

    /**
     * @return iterable<string, array{array{0: string, 1: int|null, 2: int|null}}>
     */
    public static function invalidPreviews(): iterable
    {
        yield 'mode' => [['video', null, null]];
        yield 'width' => [['frame', 0, null]];
        yield 'height' => [['image', 10, 5000]];
    }

    public function testTheUnfurlSanitizer(): void
    {
        self::assertNull(ChatUnfurlText::card(new ChatLinkUnfurl("  \u{200B}\n ")), 'no title, no card');
        $card = ChatUnfurlText::card(new ChatLinkUnfurl('Title', '', '', '/img/a.png', 0, 4096));
        self::assertSame(['title' => 'Title', 'description' => null, 'site_name' => null, 'image_url' => '/img/a.png', 'image_width' => null, 'image_height' => 4096], $card);
        foreach (['//cdn.example/a.png', 'https://x.example/a.png', '/\\x', '/a b', 'javascript:alert(1)', 'data:image/png;base64,AA', '/' . str_repeat('a', 2048)] as $bad) {
            self::assertNull(ChatUnfurlText::image($bad), $bad);
        }
        self::assertNull(ChatUnfurlText::image(null));
        self::assertSame('a b', ChatUnfurlText::text("a\u{0007}\u{2028}b", 10));
        self::assertSame('', ChatUnfurlText::text("\xC3\x28", 10), 'invalid UTF-8 is dropped');
    }
}
