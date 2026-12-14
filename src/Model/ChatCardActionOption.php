<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function preg_match;

/**
 * 2.16 (Beacon spec 275): one option of a `select` card action (ChatCardActionHandlerInterface::options()): an opaque
 * value the host recognises (Beacon: a member's public id) and its plain-text label.
 */
final readonly class ChatCardActionOption
{
    /** An option value: letters, digits, `_ . : -`, 1 to 64 characters. */
    public const string VALUE_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}\z/';

    /** Longest label (characters). */
    public const int LABEL_MAX = 80;

    public string $label;

    /**
     * @param string $value The opaque value posted back (VALUE_PATTERN)
     * @param string $label Translated label (plain text, clipped)
     *
     * @throws InvalidArgumentException When the value or the label is not valid
     */
    public function __construct(public string $value, string $label)
    {
        if (preg_match(self::VALUE_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('A card action option value must match ' . self::VALUE_PATTERN . '.');
        }
        $this->label = ChatCardText::required($label, self::LABEL_MAX, 'A card action option');
    }

    /**
     * @return array{value: string, label: string}
     */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label];
    }
}
