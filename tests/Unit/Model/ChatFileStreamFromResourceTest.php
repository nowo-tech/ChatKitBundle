<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Model;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentPreviews;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use PHPUnit\Framework\TestCase;

use function assert;
use function fclose;
use function fopen;
use function fwrite;
use function is_resource;
use function rewind;

/**
 * 2.12 (spec 008): the public stream factory for host storages (bounded, closes the resource), the `storage_full`
 * refusal and the preview policy kept from a strict provider.
 */
final class ChatFileStreamFromResourceTest extends TestCase
{
    public function testReadsAreBoundedAndTheResourceIsClosed(): void
    {
        $handle = fopen('php://memory', 'r+');
        assert($handle !== false);
        fwrite($handle, 'hello world and more');
        rewind($handle);
        $stream = ChatFileStream::fromResource($handle, 11);
        self::assertSame(11, $stream->size);
        self::assertFalse($stream->eof());
        self::assertSame('hello', $stream->read(5));
        self::assertSame(' world', $stream->read(100));
        self::assertTrue($stream->eof());
        self::assertSame('', $stream->read(10));
        self::assertSame('', $stream->read(0));
        $stream->close();
        self::assertFalse(is_resource($handle));
        self::assertTrue($stream->eof());

        // A shorter file than announced ends at its end; a resource closed by someone else is not closed twice.
        $short = fopen('php://memory', 'r+');
        assert($short !== false);
        fwrite($short, 'ab');
        rewind($short);
        $stream = ChatFileStream::fromResource($short, 10);
        self::assertSame('ab', $stream->read(10));
        self::assertSame('', $stream->read(10));
        self::assertTrue($stream->eof());
        fclose($short);
        self::assertTrue($stream->eof());
        $stream->close();
    }

    public function testItNeedsAnOpenStreamAndASize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ChatFileStream::fromResource('not a stream', 1); // @phpstan-ignore argument.type (the runtime check under test)
    }

    public function testANegativeSizeIsRefused(): void
    {
        $handle = fopen('php://memory', 'r');
        assert($handle !== false);
        $this->expectException(InvalidArgumentException::class);
        ChatFileStream::fromResource($handle, -1);
    }

    public function testStorageFullIs507(): void
    {
        self::assertSame(507, (new ChatAttachmentRefused(ChatAttachmentRefused::STORAGE_FULL))->status);
    }

    public function testAStrictProviderPolicyIsKeptWithOurFrameAncestors(): void
    {
        self::assertSame("default-src 'none'; img-src data:; sandbox; frame-ancestors 'self'", ChatAttachmentPreviews::policyFor("default-src 'none'; img-src data:; sandbox"));
        self::assertSame("default-src 'none'; style-src 'sha256-AbC+/12='; sandbox; frame-ancestors 'self'", ChatAttachmentPreviews::policyFor("default-src 'none'; frame-ancestors *; style-src 'sha256-AbC+/12='; sandbox;"));
        self::assertSame("default-src 'none'; style-src 'unsafe-inline' data:; img-src blob: 'nonce-x1'; sandbox; frame-ancestors 'self'", ChatAttachmentPreviews::policyFor("default-src 'none'; style-src 'unsafe-inline' data:; img-src blob: 'nonce-x1'; sandbox"));
        foreach ([null, 'host-policy', "default-src 'none'; sandbox allow-popups", "default-src 'none'; img-src https://tracker.example; sandbox", "default-src 'none'; img-src https:; sandbox",
            "default-src 'none'; img-src *; sandbox", "default-src 'none'; img-src 'self'; sandbox", "default-src 'none'; connect-src 'none'; sandbox", "default-src 'none'; sandbox; report-uri /r",
            "default-src 'none'; img-src 'unsafe-inline'; sandbox", "default-src 'none' data:; sandbox", "default-src 'none'; img-src 'none' data:; sandbox", "default-src 'none'; img-src; sandbox",
            "default-src 'none'; default-src 'none'; sandbox", "default-src 'none'; sandbox\tallow-forms", "default-src 'none'; sandbox\x00", "default-src 'none'; sandbox allow-scripts", "default-src 'none'; sandbox allow-same-origin", "default-src 'none'; script-src 'unsafe-inline'; sandbox", "default-src 'self'; sandbox", "default-src 'none'", "default-src 'none'; sandbox\r\nX: y"] as $weak) {
            self::assertSame(ChatAttachmentPreviews::POLICY, ChatAttachmentPreviews::policyFor($weak));
        }
    }
}
