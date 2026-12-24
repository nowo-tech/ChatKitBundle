<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use function array_filter;
use function array_flip;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function is_string;

/**
 * 2.38 (spec 023): what the client API offers one person in one context, as the host's ChatClientFeaturePolicyInterface
 * answers it: the client API features (the `me.features` names, {@see self::FEATURES}) and the conversation kinds
 * ({@see self::KINDS}). Null means "every one" (no restriction). The policy narrows only: a feature the server does not
 * offer (a switch off, a missing scope) stays off whatever the policy answers.
 *
 * - A feature tied to a kind ({@see self::FEATURE_KINDS}) is allowed only when its kind is allowed too (opening a
 *   direct conversation needs `direct`, channel management `channel`, support `support`).
 * - A feature that needs another ({@see self::FEATURE_NEEDS}) is allowed only with it (`supportWrite` needs `support`).
 * - Other people's support conversations (an agent's view of tickets) need `supportInbox`.
 * - Names that are not features or kinds grant nothing.
 *
 * Immutable; a value of one request (FrankenPHP worker mode: never kept across requests).
 */
final readonly class ChatClientFeatures
{
    /**
     * Every feature name the policy may grant: the `me.features` booleans (2.38 adds `readMarks` and `threads`), except
     * `serverLogout` (logout always answers) and `realtimeEvents` (a format, not a feature).
     */
    public const array FEATURES = [
        'realtime', 'send', 'threadReply', 'reactions', 'editOwn', 'deleteOwn', 'search', 'conversationSearch',
        'attachments', 'threadAttachments', 'threadBroadcast', 'cards', 'notificationPreviews', 'desktopPresence', 'previews', 'filesTab',
        'unfurls', 'unfurlRemove', 'links', 'mute', 'close', 'members', 'references', 'mentions', 'channelManagement',
        'channelCreate', 'channelExplore', 'contacts', 'openDirect', 'cardActions', 'markUnread', 'threadRead',
        'messageInfo', 'editHistory', 'saved', 'save', 'pins', 'pin', 'messageLinks', 'forward', 'person', 'status',
        'autoReply', 'settings', 'quickReplies', 'quickReplyWrite', 'sidebarState', 'closeRead', 'typing', 'buzz',
        'pinnedLinks', 'pinnedLinkWrite', 'linkPreviews', 'hostEntries', 'support', 'supportWrite', 'supportInbox',
        'supportInboxWrite', 'readMarks', 'threads',
    ];

    /** The conversation kinds (ConversationKind values). */
    public const array KINDS = ['direct', 'channel', 'support'];

    /** The features of the support only mode (D-20261223-07): the person's own tickets, nothing else. */
    public const array SUPPORT_ONLY = ['support', 'supportWrite', 'send'];

    /** Features that are allowed only with a conversation kind. */
    public const array FEATURE_KINDS = [
        'contacts'          => 'direct',
        'openDirect'        => 'direct',
        'channelManagement' => 'channel',
        'channelCreate'     => 'channel',
        'channelExplore'    => 'channel',
        'support'           => 'support',
        'supportWrite'      => 'support',
        'supportInbox'      => 'support',
        'supportInboxWrite' => 'support',
    ];

    /** Features that are allowed only with another feature. */
    public const array FEATURE_NEEDS = [
        'supportWrite'      => 'support',
        'supportInbox'      => 'support',
        'supportInboxWrite' => 'supportInbox',
        'threadAttachments' => 'attachments',
        // 2.42 (spec 027): "Also send to #channel" is a thread reply.
        'threadBroadcast' => 'threadReply',
    ];

    /** @var array<string, int>|null */
    private ?array $featureSet;

    /** @var array<string, int>|null */
    private ?array $kindSet;

    /**
     * @param list<string>|null $features The features allowed (names of {@see self::FEATURES}); null: every one
     * @param list<string>|null $kinds The conversation kinds allowed (names of {@see self::KINDS}); null: every one
     */
    public function __construct(?array $features = null, ?array $kinds = null)
    {
        $this->featureSet = $features === null ? null : self::known($features, self::FEATURES);
        $this->kindSet    = $kinds === null ? null : self::known($kinds, self::KINDS);
    }

    /**
     * Every feature and every kind: the client API as without a policy.
     *
     * @return self The value
     */
    public static function all(): self
    {
        return new self();
    }

    /**
     * Nothing: `GET me` and the lists answer, empty, every other route `403 feature_unavailable`.
     *
     * @return self The value
     */
    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * The support only mode: {@see self::SUPPORT_ONLY} and the `support` kind (the person's own tickets).
     *
     * @return self The value
     */
    public static function supportOnly(): self
    {
        return new self(self::SUPPORT_ONLY, ['support']);
    }

    /**
     * Whether anything is narrowed (false: every feature and every kind).
     *
     * @return bool True when restricted
     */
    public function restricted(): bool
    {
        return $this->featureSet !== null || $this->kindSet !== null;
    }

    /**
     * Whether the kinds are narrowed.
     *
     * @return bool True when some kind is not allowed
     */
    public function kindsRestricted(): bool
    {
        return $this->kindSet !== null && count($this->kindSet) < count(self::KINDS);
    }

    /**
     * Whether a feature is allowed (its kind and the feature it needs too).
     *
     * @param string $feature A name of {@see self::FEATURES}
     *
     * @return bool True when allowed
     */
    public function allows(string $feature): bool
    {
        if ($this->featureSet !== null && !isset($this->featureSet[$feature])) {
            return false;
        }
        if ($this->featureSet === null && !in_array($feature, self::FEATURES, true)) {
            return false;
        }
        $kind = self::FEATURE_KINDS[$feature] ?? null;
        if ($kind !== null && !$this->allowsKind($kind)) {
            return false;
        }
        $needs = self::FEATURE_NEEDS[$feature] ?? null;

        return $needs === null || $this->allows($needs);
    }

    /**
     * Whether conversations of a kind are allowed.
     *
     * @param string $kind A name of {@see self::KINDS}
     *
     * @return bool True when allowed
     */
    public function allowsKind(string $kind): bool
    {
        return $this->kindSet === null ? in_array($kind, self::KINDS, true) : isset($this->kindSet[$kind]);
    }

    /**
     * The kinds allowed, in {@see self::KINDS} order (`me.conversationKinds`).
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_values(array_filter(self::KINDS, $this->allowsKind(...)));
    }

    /**
     * The known names of a list, as a set.
     *
     * @param list<string> $names
     * @param list<string> $known
     *
     * @return array<string, int>
     */
    private static function known(array $names, array $known): array
    {
        $valid = array_flip($known);
        $set   = [];
        foreach ($names as $name) {
            if (is_string($name) && isset($valid[$name])) {
                $set[$name] = 1;
            }
        }

        return array_flip(array_keys($set));
    }
}
