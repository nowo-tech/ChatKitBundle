<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface;
use Nowo\ChatKitBundle\Model\ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

use function count;
use function get_debug_type;
use function is_array;
use function is_bool;
use function is_string;

/**
 * 2.46: the host links of the dock's *Channel settings* (ChatChannelSettingsLinksInterface providers, tag priority
 * order), as the `links` of `GET /chat/api/channels/{uuid}`.
 *
 * Exception policy (fail closed, the panel always opens): a provider that throws contributes no link for this request,
 * whatever it had built (a half-made per-viewer decision is never shown) — the provider class and the exception class
 * are logged as a warning, never the message (it may carry personal data); an element that is not a ChatHostLink is
 * dropped alone (warning with its type). Once MAX_LINKS links are collected the remaining providers are not asked.
 *
 * Stateless (`final readonly`, FrankenPHP worker mode without kernel reset): nothing is memoised, every call asks the
 * providers again.
 */
final readonly class ChatChannelSettingsLinks
{
    /** Most links shown in one channel's settings (over all providers). */
    public const int MAX_LINKS = 10;

    /**
     * @param iterable<ChatChannelSettingsLinksInterface> $providers The application's providers (priority order)
     * @param LoggerInterface|null $logger Where a failing provider or a dropped element is reported
     */
    public function __construct(
        #[AutowireIterator(ChatChannelSettingsLinksInterface::TAG)]
        private iterable $providers = [],
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether at least one provider is registered (without one the settings carry no `links` key).
     */
    public function enabled(): bool
    {
        foreach ($this->providers as $provider) {
            return true;
        }

        return false;
    }

    /**
     * The links of a channel's settings for its viewer.
     *
     * @param ChatUserInterface $viewer Who opened the settings
     * @param array<string, mixed> $channel The dock's `channel` object (ChatChannelViews::channel())
     *
     * @return list<array{label: string, url: string, icon: string}>|null Null when no provider is registered
     */
    public function linksFor(ChatUserInterface $viewer, array $channel): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $view  = self::view($channel);
        $links = [];
        foreach ($this->providers as $provider) {
            if (count($links) >= self::MAX_LINKS) {
                $this->logger?->notice('ChatKit: {max} channel settings links reached; the remaining providers are not asked.', ['max' => self::MAX_LINKS, 'provider' => get_debug_type($provider)]);

                break;
            }
            foreach ($this->linksOf($provider, $viewer, $view) as $link) {
                if (count($links) >= self::MAX_LINKS) {
                    $this->logger?->notice('ChatKit: more than {max} channel settings links; the others are not shown.', ['max' => self::MAX_LINKS, 'provider' => get_debug_type($provider)]);

                    break;
                }
                $links[] = $link->toArray();
            }
        }

        return $links;
    }

    /**
     * The valid links of one provider (none when it throws).
     *
     * @return list<ChatHostLink>
     */
    private function linksOf(ChatChannelSettingsLinksInterface $provider, ChatUserInterface $viewer, ChatChannelView $view): array
    {
        try {
            $answer = $provider->linksFor($viewer, $view);
        } catch (Throwable $failure) {
            $this->logger?->warning('ChatKit: a channel settings links provider failed; its links are not shown.', ['provider' => get_debug_type($provider), 'exception' => $failure::class]);

            return [];
        }
        $links = [];
        foreach ($answer as $link) {
            // @phpstan-ignore instanceof.alwaysTrue (the list is the host's: anything may be in it)
            if ($link instanceof ChatHostLink) {
                $links[] = $link;

                continue;
            }
            $this->logger?->warning('ChatKit: a channel settings links provider answered something else than a ChatHostLink; it is not shown.', ['provider' => get_debug_type($provider), 'item' => get_debug_type($link)]);
        }

        return $links;
    }

    /**
     * The port's view of the dock's `channel` object.
     *
     * @param array<string, mixed> $channel
     */
    private static function view(array $channel): ChatChannelView
    {
        $permissions = is_array($channel['permissions'] ?? null) ? $channel['permissions'] : [];
        $myRole      = $channel['myRole'] ?? null;

        return new ChatChannelView(
            self::text($channel, 'uuid'),
            self::text($channel, 'key'),
            self::text($channel, 'conversationUuid'),
            self::text($channel, 'scope'),
            self::text($channel, 'name'),
            self::text($channel, 'visibility'),
            ($channel['archived'] ?? false) === true,
            is_string($myRole) ? $myRole : null,
            is_bool($permissions['manage'] ?? null) && $permissions['manage'],
        );
    }

    /**
     * @param array<string, mixed> $channel
     */
    private static function text(array $channel, string $key): string
    {
        $value = $channel[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
