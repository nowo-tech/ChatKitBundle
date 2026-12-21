<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Card;

use Nowo\ChatKitBundle\Contract\ChatCardPreviewLineInterface;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;
use Nowo\ChatKitBundle\Enum\ChatCardState;
use Nowo\ChatKitBundle\Model\ChatCard;
use Nowo\ChatKitBundle\Model\ChatCardAction;
use Nowo\ChatKitBundle\Model\ChatCardFact;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use RuntimeException;

/**
 * 2.16 (Beacon spec 275): `alert` (bot-only in the tests' `bots` config). canShare() says yes to anyone, so a refused
 * human send proves the bot-only rule. A viewer with the `triage` role sees *Resolve* (post) and *Assign* (select); one
 * with `view` sees the card without actions; anyone else gets nothing (the neutral chip). 2.29: its generic line is the
 * store's (none by default: `chat.card_secret`).
 */
final class TestAlertCardProvider implements ChatCardPreviewLineInterface
{
    /** The title of every alert (never in push, previews or search: the type is a secret). */
    public const string TITLE = 'NullPointer in checkout';

    public function __construct(private readonly TestAlertStore $store)
    {
    }

    public function key(): string
    {
        return 'alert';
    }

    public function label(): string
    {
        return 'Issue alert';
    }

    public function icon(): string
    {
        return 'bell';
    }

    public function isSecret(): bool
    {
        return true;
    }

    public function previewLine(?string $locale = null): string
    {
        if ($this->store->failLine) {
            throw new RuntimeException('no line for ' . self::TITLE);
        }

        return $this->store->lines[$locale ?? ''] ?? '';
    }

    public function canShare(ChatCardScope $authorScope, string $id): bool
    {
        return true;
    }

    public function render(ChatCardScope $readerScope, array $ids): array
    {
        $role = $this->store->roles[$readerScope->viewerPublicId] ?? null;
        if ($role === null) {
            return [];
        }
        $cards = [];
        foreach ($ids as $id) {
            $status   = $this->store->status[$id] ?? 'unresolved';
            $assignee = $this->store->assignee[$id] ?? null;
            $actions  = $role === 'triage' ? [ChatCardAction::post('resolve', 'Resolve'), ChatCardAction::select('assign', 'Assign'), new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/issues/' . $id)] : [];
            if ($role === 'triage' && $this->store->wide) {
                // 2.17 (FR-017): Beacon's issue card: five actions, and a sixth that is over the cap.
                $actions = [ChatCardAction::post('resolve', 'Resolve'), ChatCardAction::post('archive', 'Archive'), ChatCardAction::select('assign', 'Assign'), ChatCardAction::post('analyze', 'Analyze with AI'), new ChatCardAction('open', 'Open issue', ChatCardActionKind::Open, '/issues/' . $id), ChatCardAction::post('escalate', 'Escalate')];
            }
            $cards[$id] = new ChatCard(ChatCardState::Open, self::TITLE, 'checkout.php', $status, 'danger', [new ChatCardFact('Assignee', $assignee === null ? '—' : $this->store->assignees[$assignee] ?? $assignee)], $actions);
        }

        return $cards;
    }
}
