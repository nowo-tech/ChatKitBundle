<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Model;

use Closure;
use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentDownloads;
use Nowo\ChatKitBundle\Model\ChatFileDelivery;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatPreviewDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function assert;
use function fopen;
use function fwrite;
use function is_resource;
use function ob_get_clean;
use function ob_start;
use function rewind;
use function str_repeat;
use function strlen;

/**
 * 2.12 (spec 008): the delivery and preview values of the storage and preview ports (no HTTP type in the ports,
 * REQ-ARCH-001 rule 3) and the answers ChatKit builds from them.
 */
final class ChatFileDeliveryTest extends TestCase
{
    public function testAStreamIsWrittenOnceAndClosed(): void
    {
        [$stream, $handle] = self::stream('hello');
        $delivery          = ChatFileDelivery::stream($stream);
        self::assertFalse($delivery->isRedirect());
        self::assertSame([200, 5, null, null], [$delivery->status, $delivery->length, $delivery->contentRange, $delivery->location]);
        $chunks = '';
        $delivery->writeTo(static function (string $chunk) use (&$chunks): void {
            $chunks .= $chunk;
        });
        self::assertSame('hello', $chunks);
        self::assertFalse(is_resource($handle), 'closed after the copy');
        $this->expectException(LogicException::class);
        $delivery->writeTo(static function (string $chunk): void {
        });
    }

    public function testAStreamThatStopsEarlyEndsTheCopy(): void
    {
        $stream = new ChatFileStream(10, static fn (int $length): string => '', static fn (): bool => false, static function (): void {
        });
        $copied = 0;
        ChatFileDelivery::stream($stream)->writeTo(static function (string $chunk) use (&$copied): void {
            ++$copied;
        });
        self::assertSame(0, $copied);
    }

    public function testAPartialDeliveryCarriesItsRange(): void
    {
        [$stream] = self::stream('ell');
        $delivery = ChatFileDelivery::partial($stream, 1, 3, 5);
        self::assertSame([206, 3, 'bytes 1-3/5'], [$delivery->status, $delivery->length, $delivery->contentRange]);
        $response = ChatAttachmentDownloads::toResponse($delivery, 'text/plain');
        self::assertSame(206, $response->getStatusCode());
        self::assertSame(['text/plain', '3', 'bytes 1-3/5', 'bytes'], [$response->headers->get('Content-Type'), $response->headers->get('Content-Length'), $response->headers->get('Content-Range'), $response->headers->get('Accept-Ranges')]);
        ob_start();
        $response->sendContent();
        self::assertSame('ell', ob_get_clean());
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function badRanges(): iterable
    {
        yield 'negative' => [-1, 1, 5, 3];
        yield 'reversed' => [3, 1, 5, 3];
        yield 'past the end' => [1, 5, 5, 3];
        yield 'wrong length' => [0, 1, 5, 3];
    }

    #[DataProvider('badRanges')]
    public function testABadRangeIsRefused(int $first, int $last, int $total, int $size): void
    {
        [$stream] = self::stream(str_repeat('x', $size));
        $this->expectException(InvalidArgumentException::class);
        ChatFileDelivery::partial($stream, $first, $last, $total);
    }

    public function testARedirectGoesToAnHttpUrlOrALocalPath(): void
    {
        $delivery = ChatFileDelivery::redirect('https://bucket.example/a?X-Amz-Expires=60');
        self::assertTrue($delivery->isRedirect());
        self::assertSame([302, null], [$delivery->status, $delivery->length]);
        $response = ChatAttachmentDownloads::toResponse($delivery, 'text/plain');
        self::assertSame([302, 'https://bucket.example/a?X-Amz-Expires=60'], [$response->getStatusCode(), $response->headers->get('Location')]);
        self::assertSame('/storage/signed/a?e=1', ChatFileDelivery::redirect('/storage/signed/a?e=1')->location);
        self::assertSame('http://minio:9000/a', ChatFileDelivery::redirect('http://minio:9000/a')->location);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLocations(): iterable
    {
        yield 'script' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,x'];
        yield 'protocol-relative' => ['//evil.example/a'];
        yield 'backslash' => ['/\\evil.example'];
        yield 'header injection' => ["https://a.example/\r\nSet-Cookie: x"];
        yield 'space' => ['https://a.example/a b'];
        yield 'relative' => ['a/b'];
        yield 'no host' => ['https:///a'];
        yield 'line separator' => ["/a\u{2028}b"];
        yield 'no-break space' => ["https://x.example/\u{00a0}"];
        yield 'too long' => ['https://a.example/' . str_repeat('a', 8200)];
    }

    #[DataProvider('badLocations')]
    public function testARedirectToAnythingElseIsRefused(string $location): void
    {
        $this->expectException(InvalidArgumentException::class);
        ChatFileDelivery::redirect($location);
    }

    public function testAWrittenBodyIsCheckedAndWritten(): void
    {
        $delivery = ChatFileDelivery::written(static function (Closure $write): void {
            $write('ab');
            $write('c');
        }, 206, 3, 'bytes 0-2/9');
        $out = '';
        $delivery->writeTo(static function (string $chunk) use (&$out): void {
            $out .= $chunk;
        });
        self::assertSame(['abc', 'bytes 0-2/9'], [$out, $delivery->contentRange]);
        self::assertSame(200, ChatFileDelivery::written(static function (Closure $write): void {
        }, 200, 0)->status);
        foreach ([[416, 0, null], [206, 1, null], [200, 1, 'bytes 0-0/1'], [206, 1, 'bytes=0-0'], [200, -1, null]] as [$status, $length, $range]) {
            try {
                ChatFileDelivery::written(static function (Closure $write): void {
                }, $status, $length, $range);
                self::fail('refused');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPreviewDocuments(): void
    {
        $page = ChatPreviewDocument::html('<p>x</p>', "default-src 'none'; sandbox");
        self::assertSame(['<p>x</p>', 'text/html; charset=UTF-8', "default-src 'none'; sandbox"], [$page->body, $page->mediaType, $page->policy]);
        self::assertNull(ChatPreviewDocument::html('<p>x</p>')->policy);
        $image = ChatPreviewDocument::image('png-bytes', 'image/png');
        self::assertSame(['png-bytes', 'image/png', null], [$image->body, $image->mediaType, $image->policy]);
        foreach ([['x', 'image/svg+xml'], ['', 'image/png'], ['x', 'text/html']] as [$bytes, $type]) {
            try {
                ChatPreviewDocument::image($bytes, $type);
                self::fail('refused');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        ChatPreviewDocument::html(str_repeat('a', ChatPreviewDocument::MAX_BYTES + 1));
    }

    /**
     * @return array{ChatFileStream, resource}
     */
    private static function stream(string $bytes): array
    {
        $handle = fopen('php://memory', 'r+');
        assert($handle !== false);
        fwrite($handle, $bytes);
        rewind($handle);

        return [ChatFileStream::fromResource($handle, strlen($bytes)), $handle];
    }
}
