<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Entity;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function hash;

/**
 * 2.12 (spec 008): the mapped card row (ChatKit writes it through DBAL; the entity carries the mapping and the schema).
 */
final class ChatMessageUnfurlTest extends TestCase
{
    public function testItHoldsOneCardOfOneLink(): void
    {
        $now     = new DateTimeImmutable('2026-11-29 10:00');
        $message = new ChatMessage(ChatConversation::channel('project:a', $now), new TestUser('Ana'), 'https://a.example/', '<p>x</p>', $now);
        $url     = 'https://a.example/';
        $card    = new ChatMessageUnfurl($message, $url, hash('sha256', $url), ChatMessageUnfurl::READY, 'Title', null, 'A', '/img/a.png', 64, 32, $now);
        self::assertSame($message, (new ReflectionProperty($card, 'message'))->getValue($card));
        self::assertSame(ChatMessageUnfurl::READY, (new ReflectionProperty($card, 'state'))->getValue($card));
        self::assertNull((new ReflectionProperty($card, 'id'))->getValue($card));
    }
}
