<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Closure;
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use RuntimeException;

use function array_column;
use function array_filter;
use function array_values;
use function count;
use function in_array;

/**
 * 2.51 (spec 028): the test host's hold service: what the test lists is kept; `$failing` throws on that question.
 */
final class TestPurgeHold implements ChatPurgeHoldInterface
{
    /** @var list<string> Conversation uuids */
    public array $conversations = [];

    /** @var list<string> Author keys */
    public array $authors = [];

    public bool $deleted = false;

    /** The question that throws (method name). */
    public ?string $failing = null;

    /** @var (Closure(string): void)|null Called on every question */
    public ?Closure $hook = null;

    /** @var array<int, mixed>|null An answer given as it is (a host bug) */
    public ?array $raw = null;

    /** @var list<array{string, mixed}> The questions, in order */
    public array $asked = [];

    public function heldConversations(array $conversations): array
    {
        $this->note(__FUNCTION__, $conversations);

        // @phpstan-ignore return.type (`$raw` is a host's wrong answer, on purpose)
        return $this->raw ?? array_values(array_filter(array_column($conversations, 'conversation'), fn (string $uuid): bool => in_array($uuid, $this->conversations, true)));
    }

    public function heldAuthors(array $authorKeys): array
    {
        $this->note(__FUNCTION__, $authorKeys);

        return array_values(array_filter($authorKeys, fn (string $key): bool => in_array($key, $this->authors, true)));
    }

    public function keepsDeletedBody(string $conversationUuid, string $authorKey): bool
    {
        $this->note(__FUNCTION__, [$conversationUuid, $authorKey]);

        return $this->deleted || in_array($conversationUuid, $this->conversations, true) || in_array($authorKey, $this->authors, true);
    }

    /**
     * How often a question was asked.
     */
    public function count(string $question): int
    {
        return count(array_filter($this->asked, static fn (array $asked): bool => $asked[0] === $question));
    }

    private function note(string $question, mixed $about): void
    {
        $this->asked[] = [$question, $about];
        if ($this->hook instanceof Closure) {
            ($this->hook)($question);
        }
        if ($this->failing === $question) {
            throw new RuntimeException('hold service down');
        }
    }
}
