<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface;
use Nowo\ChatKitBundle\Model\ChatWebUrlTarget;
use RuntimeException;

/**
 * 2.18: the host's web URLs of the client API tests (`https://chat.example.test/messages/{conversation}` plus a message
 * or thread anchor), recording every target; switches make it answer something unusable or throw.
 */
final class TestWebUrlResolver implements ChatWebUrlResolverInterface
{
    /** @var list<ChatWebUrlTarget> */
    public array $asked = [];

    /** An answer given instead of the URL (e.g. a relative or `javascript:` one). */
    public ?string $answer = null;

    /** urlFor() throws. */
    public bool $fail = false;

    public function urlFor(ChatWebUrlTarget $target): string
    {
        $this->asked[] = $target;
        if ($this->fail) {
            throw new RuntimeException('router down for ' . $target->conversationUuid);
        }
        if ($this->answer !== null) {
            return $this->answer;
        }
        $base = 'https://chat.example.test/messages/' . $target->conversationUuid;

        return match ($target->type) {
            ChatWebUrlTarget::MESSAGE => $base . ($target->threadRootUuid === null ? '' : '/thread/' . $target->threadRootUuid) . '#m-' . $target->messageUuid,
            ChatWebUrlTarget::THREAD  => $base . '/thread/' . $target->threadRootUuid,
            default                   => $base,
        };
    }
}
