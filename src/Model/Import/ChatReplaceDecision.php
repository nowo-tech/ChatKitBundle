<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use InvalidArgumentException;

use function preg_match;

/**
 * 2.45 (section 4.3): the answer of ChatHistoryReplacePolicyInterface::mayReplace(): allow, or refuse with a host reason
 * (`legal_hold`, `retention_lock`, `forbidden`, or the host's own `[a-z_]{1,32}`), echoed as
 * ChatImportException::$hostReason of `replace_forbidden`.
 */
final readonly class ChatReplaceDecision
{
    public const string LEGAL_HOLD     = 'legal_hold';
    public const string RETENTION_LOCK = 'retention_lock';
    public const string FORBIDDEN      = 'forbidden';

    /**
     * @param string|null $refusal Null to allow; else the reason
     *
     * @throws InvalidArgumentException A reason outside `[a-z_]{1,32}`
     */
    private function __construct(public ?string $refusal)
    {
        if ($refusal !== null && preg_match('/^[a-z_]{1,32}$/', $refusal) !== 1) {
            throw new InvalidArgumentException('A replace refusal is [a-z_]{1,32}.');
        }
    }

    /**
     * The replace may go ahead.
     */
    public static function allow(): self
    {
        return new self(null);
    }

    /**
     * The replace is refused.
     *
     * @param string $reason `legal_hold`, `retention_lock`, `forbidden` or a host code `[a-z_]{1,32}`
     *
     * @throws InvalidArgumentException A reason outside `[a-z_]{1,32}`
     */
    public static function refuse(string $reason = self::FORBIDDEN): self
    {
        return new self($reason);
    }

    /**
     * Whether the replace may go ahead.
     */
    public function allowed(): bool
    {
        return $this->refusal === null;
    }
}
