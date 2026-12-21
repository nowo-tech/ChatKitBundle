<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Card\ChatBots;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Contract\ChatReferenceProviderInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;
use Nowo\ChatKitBundle\Model\ChatCard;
use Nowo\ChatKitBundle\Model\ChatCardAction;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use Nowo\ChatKitBundle\Model\ChatCardText;
use Nowo\ChatKitBundle\Model\ChatReference;
use Nowo\ChatKitBundle\Model\ChatReferenceScope;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_flip;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function html_entity_decode;
use function implode;
use function is_array;
use function is_string;
use function preg_match;
use function preg_match_all;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function strip_tags;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PHP_INT_MAX;
use const PREG_SET_ORDER;

/**
 * References to application items in messages (`/task deploy` → `#[Deploy the API](task:42)`), through the tagged
 * ChatReferenceProviderInterface services. Writing: the command menu and the search offer only what the
 * conversation's audience may open (ChatReferenceScope); on send and edit a token is kept only when its provider
 * resolves it for that audience, anything else is stored as plain text. Reading: the stored HTML holds an empty
 * slot per token (no type, id or title); each slot is filled for the viewer at read time — a card, or the neutral
 * "Content not visible" chip. Resolutions are cached per viewer for the current request, emptied at every request boundary
 * (ChatRequestBoundaryListener) and by `kernel.reset`.
 */
final class ChatReferences implements ResetInterface
{
    /** A reference token: `#[Title](type:id)`. Group 1 is the title, 2 the type, 3 the id. */
    public const string TOKEN = '/#\[([^\[\]\n]{1,120})\]\(([a-z][a-z0-9_-]{0,31}):([A-Za-z0-9_-]{1,64})\)/u';

    /** A code block or span (group 1), or a token (groups 2-4). */
    private const string CODE_OR_TOKEN = '/(```.*?```|`[^`\n]+`)|#\[([^\[\]\n]{1,120})\]\(([a-z][a-z0-9_-]{0,31}):([A-Za-z0-9_-]{1,64})\)/su';

    /** What ChatMarkdownRenderer writes for each token: an empty slot filled for the viewer at read time. */
    public const string SLOT = '<span class="nowo-chat-ref-slot"></span>';

    /** 1.36 (audit UB-2): the title of a forwarded token the forwarder could not open. */
    public const string NEUTRAL_TITLE = '…';

    /** 1.37: placeholder of a fenced block while validate() reads the tokens around it (a private-use character). */
    private const string FENCE_MARK = "\u{F8FF}";

    /**
     * 2.29: placeholder (mark, index, space, mark) of a provider's generic card line while the Markdown markers are removed, so
     * the line itself is never read as Markdown. A noncharacter; plainText() first takes out the ones typed in a message or
     * held by a title, so every placeholder is its own (audit ZOC-L1).
     */
    private const string LINE_MARK = "\u{FDD0}";

    /** 2.29 (audit ZOC-L1): what a typed LINE_MARK becomes: a private-use character, which the plain text leaves out. */
    private const string LINE_MARK_TYPED = "\u{E000}";

    /** 1.10.1: a slot alone in its paragraph (only cards, spaces and line breaks) becomes a full-width card. */
    private const string BLOCK_SLOT = '<span class="nowo-chat-ref-slot" data-block></span>';

    /** At most this many references are kept in one message; later tokens stay plain text. */
    public const int MAX_REFERENCES = 10;

    /** 2.6 (spec 259): the refusal of a message holding a card the author may not share here. */
    public const string CARD_NOT_ALLOWED = 'card_not_allowed';

    /** 2.6 (spec 259): the refusal of a malformed `cards` field. */
    public const string INVALID_CARDS = 'invalid_cards';

    /** At most this many items are offered by one search. */
    public const int SEARCH_LIMIT = 8;

    private const string DOMAIN = 'NowoChatKitBundle';

    /** 2.17 (FR-017): card actions shown inline on a narrow card; the ones after them are repeated in the "More" menu. */
    private const int CARD_ACTIONS_INLINE_MIN = 2;

    /** @var array<string, ChatReferenceProviderInterface>|null */
    private ?array $byKey = null;

    /** @var array<int|string, array<string, ChatReference|false>> viewer key => `type:id` => card (false: not readable) */
    private array $resolved = [];

    /** @var array<string, array<string, ChatReference|false>> 2.6: card scope key => `type:id` => card (false: hidden) */
    private array $cardsResolved = [];

    /**
     * Builds the service from the tagged providers, the access checks (direct peers) and the translator.
     *
     * @param iterable<ChatReferenceProviderInterface> $providers The application's reference providers
     * @param ChatCards|null $cards 2.6 (spec 259): typed cards (their tokens share the reference grammar)
     * @param ChatBots|null $bots 2.16 (Beacon spec 275): the bot-only card types (no person may share them)
     */
    public function __construct(
        #[AutowireIterator(ChatReferenceProviderInterface::TAG)]
        private readonly iterable $providers,
        private readonly ChatAccess $access,
        private readonly TranslatorInterface $translator,
        private readonly ?ChatCards $cards = null,
        private readonly ?ChatBots $bots = null,
    ) {
    }

    /**
     * Forgets the resolutions of the finished request (worker mode).
     */
    public function reset(): void
    {
        $this->resolved      = [];
        $this->cardsResolved = [];
    }

    /**
     * Whether any provider is registered (the dock offers `/` and `#` only then).
     *
     * @return bool True with at least one provider
     */
    public function isEnabled(): bool
    {
        return $this->providers() !== [];
    }

    /**
     * The scope of someone writing in a conversation: the writer, plus the other person of a direct conversation.
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $user The writer
     *
     * @return ChatReferenceScope The scope
     */
    public function scopeFor(ChatConversation $conversation, ChatUserInterface $user): ChatReferenceScope
    {
        $audience = [$user];
        $peer     = $conversation->isDirect() ? $this->access->directPeer($conversation, $user) : null;
        if ($peer instanceof ChatUserInterface && !ChatUserReferences::same($peer, $user)) {
            $audience[] = $peer;
        }

        return new ChatReferenceScope($user, $audience, $conversation);
    }

    /**
     * The commands offered in the scope: one per provider whose type the audience may open somewhere in it.
     *
     * @param ChatReferenceScope $scope Writer, audience and conversation
     *
     * @return list<array{key: string, label: string, icon: string}> The commands
     */
    public function types(ChatReferenceScope $scope): array
    {
        $types = [];
        foreach ($this->providers() as $key => $provider) {
            if ($provider->isAvailable($scope)) {
                $types[] = ['key' => $key, 'label' => $provider->label(), 'icon' => $provider->icon()];
            }
        }

        return $types;
    }

    /**
     * Items of one type (or of every offered type with `*`) matching the query, readable by the whole audience.
     *
     * @param ChatReferenceScope $scope Writer, audience and conversation
     * @param string $type A type key, or `*` for all
     * @param string $query Search text
     *
     * @return list<ChatReference> At most SEARCH_LIMIT items
     */
    public function search(ChatReferenceScope $scope, string $type, string $query): array
    {
        $found = [];
        foreach ($this->providers() as $key => $provider) {
            if (($type === '*' || $type === $key) && $provider->isAvailable($scope)) {
                foreach ($provider->search($scope, $query, self::SEARCH_LIMIT) as $reference) {
                    // A provider answers for its own type only.
                    if ($reference->type === $key) {
                        $found[] = $reference;
                    }
                }
            }
        }

        return array_slice($found, 0, self::SEARCH_LIMIT);
    }

    /**
     * Reference tokens of a text, outside code spans and blocks, in order (duplicates kept: one per rendered slot).
     *
     * @param string $body Message Markdown
     *
     * @return list<array{title: string, type: string, id: string}> The tokens
     */
    public static function parse(string $body): array
    {
        // 1.37 (audit VA4-3): the same safe titles as every renderer, so tokens and slots always match.
        $text = (string) preg_replace(['/```.*?```/s', '/`[^`\n]+`/'], ' ', self::safeTitles($body));
        preg_match_all(self::TOKEN, $text, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): array => ['title' => $match[1], 'type' => $match[2], 'id' => $match[3]], $matches);
    }

    /**
     * Validates the tokens of a message about to be stored: a token stays only when its provider resolves the item
     * for the writer's scope (its title becomes the item's current title); a forged, foreign, unknown or unreadable
     * token — or one past MAX_REFERENCES — becomes the plain text `#Title` the writer typed.
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $author The writer
     * @param string $body Normalized message Markdown
     * @param list<string> $alreadyShared 2.6: `type:id` of the cards the stored message already holds (an edit): not asked again
     * @param string|null $contextKey 2.6 (audit ZCI-M1): the client API context of the write (null on the web)
     * @param bool $api 2.6 (audit ZCI-M1): the write comes through the client API
     *
     * @throws InvalidArgumentException `card_not_allowed` (2.6): a card the author may not share here, or past MAX_REFERENCES
     *
     * @return string The body to store
     */
    public function validate(ChatConversation $conversation, ChatUserInterface $author, string $body, array $alreadyShared = [], ?string $contextKey = null, bool $api = false): string
    {
        // 1.37 (audit VA4-1): no token title keeps a backtick, before the code spans are told apart.
        $body   = self::safeTitles($body);
        $tokens = self::parse($body);
        if ($tokens === []) {
            return $body;
        }
        $scope     = $this->scopeFor($conversation, $author);
        $ids       = [];
        $cardTypes = [];
        $cardCount = 0;
        foreach ($tokens as $token) {
            if ($this->isCardType($token['type'])) {
                $cardTypes[$token['type']] = true;
                ++$cardCount;

                continue;
            }
            $ids[$token['type']][$token['id']] = true;
        }
        // 2.6 (audit ZCI-L1): every card counts towards the cap, so a message with more cards than MAX_REFERENCES is
        // refused before any host call (at most MAX_REFERENCES canShare() calls per message).
        if ($cardCount > self::MAX_REFERENCES) {
            throw new InvalidArgumentException(self::CARD_NOT_ALLOWED);
        }
        // 2.6 (spec 259, Q-259-9): every card must be shareable by the author here, or the whole message is refused
        // (a card never becomes plain text: its opaque id would sit in the body). Asked once per card, outside any lock,
        // with the scope the author writes from (audit ZCI-M1: the client API flag and context).
        if ($cardTypes !== []) {
            $this->assertShareable(ChatCards::scope($author, $conversation, $contextKey, $api), $tokens, $alreadyShared);
        }
        $valid = [];
        foreach ($ids as $type => $set) {
            $provider = $this->providers()[$type] ?? null;
            foreach ($provider?->resolve($scope, array_map('strval', array_keys($set))) ?? [] as $id => $reference) {
                if ($reference instanceof ChatReference && isset($set[(string) $id]) && $reference->type === $type) {
                    $valid[$type . ':' . $id] = $reference;
                }
            }
        }
        $kept = 0;

        // 1.37 (audit VA5-2): fenced blocks are set aside first, as parse() and the renderer cut them, so a token is
        // replaced only where parse() found it (a lone backtick before a fence no longer shifts the pairing).
        $fences = [];
        if (!str_contains($body, self::FENCE_MARK)) {
            $body = (string) preg_replace_callback('/```.*?```/s', static function (array $match) use (&$fences): string {
                $fences[] = $match[0];

                return self::FENCE_MARK . (count($fences) - 1) . self::FENCE_MARK;
            }, $body);
        }

        // Code spans and blocks are kept as written (their tokens are never rendered as cards).
        $validated = (string) preg_replace_callback(self::CODE_OR_TOKEN, static function (array $match) use ($valid, $cardTypes, &$kept): string {
            if ($match[1] !== '') {
                return $match[1];
            }
            if (isset($cardTypes[$match[3]])) {
                // 2.6: a card is stored with the neutral title only, and counts towards MAX_REFERENCES (refused past it).
                if ($kept >= self::MAX_REFERENCES) {
                    throw new InvalidArgumentException(self::CARD_NOT_ALLOWED);
                }
                ++$kept;

                return '#[' . self::NEUTRAL_TITLE . '](' . $match[3] . ':' . $match[4] . ')';
            }
            $reference = $valid[$match[3] . ':' . $match[4]] ?? null;
            if (!$reference instanceof ChatReference || $kept >= self::MAX_REFERENCES) {
                return '#' . $match[2];
            }
            ++$kept;

            return self::token($reference);
        }, $body);

        return $fences === [] ? $validated : (string) preg_replace_callback('/' . self::FENCE_MARK . '(\d+)' . self::FENCE_MARK . '/u', static fn (array $match): string => $fences[(int) $match[1]], $validated);
    }

    /**
     * 1.37 (audits VA3-7, VA4-1): the body with the title of every `#reference`-shaped token made safe — its backticks
     * become spaces — anywhere in the text, code spans and blocks included (a lone backtick earlier on the line, an
     * escaped one, a quote or a list item could otherwise pair with a title's backtick and turn the stored title into
     * code that every reader sees). Messages stored by 1.9–1.36 may hold such a title. Every reader of tokens goes
     * through it: {@see self::parse()}, validate(), plainText(), neutralizeFor() and the renderer, so slots and tokens
     * always match.
     *
     * @param string $body Stored Markdown
     *
     * @return string The body to render or read tokens from
     */
    public static function safeTitles(string $body): string
    {
        if (!str_contains($body, '`')) {
            return $body;
        }

        return (string) preg_replace_callback(self::TOKEN, static function (array $match): string {
            if (!str_contains($match[1], '`')) {
                return $match[0];
            }
            $title = trim(str_replace('`', ' ', $match[1]));

            return '#[' . ($title === '' ? '?' : $title) . '](' . $match[2] . ':' . $match[3] . ')';
        }, $body);
    }

    /**
     * 1.37 (audits VA5-1/2): text shown as code with every `#reference`-shaped token as `#[…](type:id)`, so code never
     * shows a reference title (whatever pairing of backticks or fences put the token there). Accepted loss: token-shaped
     * text a writer typed inside code reads as `#[…](type:id)`.
     *
     * @param string $code The content of an inline code span or a fenced block
     *
     * @return string The content to escape and show
     */
    public static function neutralTokens(string $code): string
    {
        return str_contains($code, '#[') ? (string) preg_replace(self::TOKEN, '#[' . self::NEUTRAL_TITLE . ']($2:$3)', $code) : $code;
    }

    /**
     * 1.37 (audits VA3-7, VA5-1/2): whether a stored message must be rendered again before it is shown: its body holds a
     * token title with a backtick, or its stored render shows a token with a real title (1.9–1.36 showed code as
     * written, and a validated title could end up inside code).
     *
     * @param string $body Stored Markdown
     * @param string $html Stored render
     *
     * @return bool True when the stored render must not be served
     */
    public static function isUnsafeStored(string $body, string $html): bool
    {
        if (self::hasUnsafeTitles($body)) {
            return true;
        }
        if (!str_contains($html, '#[')) {
            return false;
        }
        preg_match_all(self::TOKEN, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches);
        foreach ($matches[1] as $title) {
            if ($title !== self::NEUTRAL_TITLE) {
                return true;
            }
        }

        return false;
    }

    /**
     * 1.37 (audit VA3-7): whether {@see self::safeTitles()} changes the body (its stored HTML must be rendered again).
     *
     * @param string $body Stored Markdown
     *
     * @return bool True when a token title outside code holds a backtick
     */
    public static function hasUnsafeTitles(string $body): bool
    {
        return self::safeTitles($body) !== $body;
    }

    /**
     * The token of an item: `#[Title](type:id)` (brackets, backticks and line breaks in the title become spaces; 1.37,
     * audit VA3-7: a backtick in a stored title opened a code span that cut the token open and showed the title raw).
     *
     * @param ChatReference $reference The item
     *
     * @return string The token
     */
    public static function token(ChatReference $reference): string
    {
        $title = trim((string) preg_replace('/[\[\]\s`]+/u', ' ', $reference->title));

        return '#[' . mb_substr($title === '' ? '?' : $title, 0, 120) . '](' . $reference->type . ':' . $reference->id . ')';
    }

    /**
     * Resolves the references of several messages for a viewer at once (one resolve() per type: no N+1).
     *
     * @param ChatUserInterface $viewer The reader
     * @param iterable<ChatMessage> $messages Messages about to be shown
     * @param string|null $contextKey 2.6: the client API context (typed cards)
     * @param bool $api 2.6: the cards are rendered for the client API
     */
    public function prime(ChatUserInterface $viewer, iterable $messages, ?string $contextKey = null, bool $api = false): void
    {
        $tokens = [];
        // 2.6: cards are rendered per conversation (their scope names it): one render() per type and conversation.
        $byConversation = [];
        foreach ($messages as $message) {
            if (!$message->isDeleted() && !$message->isBot()) {
                $parsed = self::parse($message->getBody());
                if ($parsed === []) {
                    continue;
                }
                $tokens                = [...$tokens, ...$parsed];
                $conversation          = $message->getConversation();
                $uuid                  = $conversation->getUuid();
                $byConversation[$uuid] = [$conversation, [...($byConversation[$uuid][1] ?? []), ...$parsed]];
            }
        }
        $this->resolveFor($viewer, $tokens);
        if ($this->cards?->isEnabled() === true) {
            foreach ($byConversation as [$conversation, $parsed]) {
                $this->resolveFor($viewer, $parsed, ChatCards::scope($viewer, $conversation, $contextKey, $api));
            }
        }
    }

    /**
     * The message HTML with its reference slots filled for the viewer, and the cards it may see (the editor turns them
     * back into tokens). Without a viewer (one realtime payload for every member) the slots stay empty and `pending`
     * tells the client to fetch the message for its user.
     *
     * @param string $html Stored HTML (ChatMarkdownRenderer)
     * @param string $body Stored Markdown (its tokens, in slot order)
     * @param ChatUserInterface|null $viewer The reader; null for viewer-neutral payloads
     * @param ChatConversation|null $conversation 2.6: the message's conversation (typed cards are rendered in it; without
     *                                            it every card is the neutral chip)
     * @param string|null $contextKey 2.6 (audit ZCI-L3): the client API context of the request
     * @param bool $api 2.6 (audit ZCI-L3): rendered for the client API
     * @param string|null $botKey 2.16 (audit ZJK-1): the bot that posted the message ({@see ChatMessage::getBotKey()});
     *                            null for a person: a bot-only card type is then the neutral chip
     *
     * @return array{html: string, references: list<array<string, mixed>>, pending: bool} The filled HTML, the readable cards and whether slots wait for a viewer
     */
    public function fill(string $html, string $body, ?ChatUserInterface $viewer, ?ChatConversation $conversation = null, ?string $contextKey = null, bool $api = false, ?string $botKey = null): array
    {
        if (!str_contains($html, self::SLOT)) {
            return ['html' => $html, 'references' => [], 'pending' => false];
        }
        if (!$viewer instanceof ChatUserInterface) {
            return ['html' => $html, 'references' => [], 'pending' => true];
        }
        $tokens   = self::parse($body);
        $cards    = $this->honoured($this->resolveFor($viewer, $tokens, $this->cardScope($viewer, $conversation, $contextKey, $api)), $botKey);
        $readable = [];
        $index    = 0;
        // Paragraphs holding only cards (and spaces / line breaks): full-width cards; cards within text stay compact chips.
        $html = (string) preg_replace_callback(
            '~<p>((?:\s|<br\s*/?>|' . preg_quote(self::SLOT, '~') . ')+)</p>~',
            static fn (array $match): string => '<p>' . str_replace(self::SLOT, self::BLOCK_SLOT, $match[1]) . '</p>',
            $html,
        );
        $html = (string) preg_replace_callback('/' . preg_quote(self::SLOT, '/') . '|' . preg_quote(self::BLOCK_SLOT, '/') . '/', function (array $match) use ($tokens, $cards, &$readable, &$index): string {
            $token     = $tokens[$index++] ?? null;
            $reference = $token === null ? null : ($cards[$token['type'] . ':' . $token['id']] ?? null);
            if ($reference instanceof ChatReference) {
                $readable[$reference->key()] = $reference->toArray();
            }

            return $this->chip($reference, $match[0] === self::BLOCK_SLOT);
        }, $html);

        return ['html' => $html, 'references' => array_values($readable), 'pending' => false];
    }

    /**
     * Plain text of a message for a viewer (conversation previews, push bodies, e-mail digests): a readable reference
     * becomes `#Title`, any other the neutral "Content not visible".
     *
     * @param ChatMarkdownRenderer $markdown The renderer (plain-text rules)
     * @param string $body Stored Markdown
     * @param ChatUserInterface $viewer The reader
     * @param int $maxLength Maximum length in characters
     * @param string|null $locale Locale of the placeholder; null for the current one
     * @param ChatConversation|null $conversation 2.6: the message's conversation (typed cards: a secret card the reader
     *                                            may see reads "🔑 Shared a secret" (2.29: or its type's own
     *                                            generic line, ChatCardPreviewLineInterface), never its title; without it every
     *                                            card reads "Content not visible")
     * @param string|null $contextKey 2.6 (audit ZCI-L3): the client API context of the request
     * @param bool $api 2.6 (audit ZCI-L3): rendered for the client API
     * @param string|null $botKey 2.16 (audit ZJK-1): the bot that posted the message; null for a person (a bot-only
     *                            card type then reads "Content not visible")
     *
     * @return string The plain text
     */
    public function plainText(ChatMarkdownRenderer $markdown, string $body, ChatUserInterface $viewer, int $maxLength, ?string $locale = null, ?ChatConversation $conversation = null, ?string $contextKey = null, bool $api = false, ?string $botKey = null): string
    {
        // Audit ZOC-L1: a typed mark could remove a card's line or repeat it. Replaced, not deleted: taking it out of
        // `#[…](ale⟨mark⟩rt:a1)` here would make a card the message does not hold.
        $body  = str_replace(self::LINE_MARK, self::LINE_MARK_TYPED, self::safeTitles($body));
        $lines = [];
        if (preg_match(self::TOKEN, $body) === 1) {
            $cards = $this->honoured($this->resolveFor($viewer, self::parse($body), $this->cardScope($viewer, $conversation, $contextKey, $api)), $botKey);
            // 1.37 (audit VA2-2): a token inside a code span or block is text as written, never resolved (as validate() and
            // neutralizeFor() treat it).
            $body = (string) preg_replace_callback(self::CODE_OR_TOKEN, function (array $match) use ($cards, $locale, &$lines): string {
                if ($match[1] !== '') {
                    return $match[1];
                }
                $reference = $cards[$match[3] . ':' . $match[4]] ?? null;
                if ($reference instanceof ChatReference && $reference->card instanceof ChatCard && $this->cards?->isSecret($reference->type) !== false) {
                    // 2.6 (Q-259-9): a secret card's title never leaves the reader's own card. 2.29: its type's own generic
                    // line when the provider gives one.
                    $line = $this->cards?->previewLine($reference->type, $locale);
                    if ($line !== null) {
                        $lines[] = $line;

                        // The space keeps the placeholder out of a link address, which the plain text drops (audit ZOC-v-L1).
                        return self::LINE_MARK . (count($lines) - 1) . ' ' . self::LINE_MARK;
                    }

                    return $this->translator->trans('chat.card_secret', [], self::DOMAIN, $locale);
                }

                return $reference instanceof ChatReference ? '#' . str_replace(self::LINE_MARK, '', $reference->title) : '[' . $this->restricted($locale) . ']';
            }, $body);
        }
        if ($lines === []) {
            return $markdown->plainText($body, $maxLength);
        }
        $text = (string) preg_replace_callback('/' . self::LINE_MARK . '(\d{1,4}) ' . self::LINE_MARK . '/u', static fn (array $match): string => $lines[(int) $match[1]] ?? '', $markdown->plainText($body, PHP_INT_MAX));

        return ChatMarkdownRenderer::cut($text, $maxLength);
    }

    /**
     * 1.36 (audit UB-2): the text a forward copies — every #reference token stays (each reader of the copy sees what they
     * may open), but a token the forwarder may not open loses its title (`#[…](type:id)`), so the copy, its export, its
     * snapshot and its events never carry a title the forwarder could not read. Code spans and blocks stay as written.
     *
     * @param ChatUserInterface $viewer The forwarder
     * @param string $body The source's Markdown
     *
     * @return string The Markdown to copy
     */
    public function neutralizeFor(ChatUserInterface $viewer, string $body): string
    {
        $body   = self::safeTitles($body);
        $tokens = self::parse($body);
        if ($tokens === []) {
            return $body;
        }
        $cards = $this->resolveFor($viewer, $tokens);

        return (string) preg_replace_callback(self::CODE_OR_TOKEN, static function (array $match) use ($cards): string {
            if ($match[1] !== '') {
                return $match[1];
            }
            $reference = $cards[$match[3] . ':' . $match[4]] ?? null;

            return $reference instanceof ChatReference ? self::token($reference) : '#[' . self::NEUTRAL_TITLE . '](' . $match[3] . ':' . $match[4] . ')';
        }, $body);
    }

    /**
     * 2.4 (client API v1): the cards of a message body's #reference tokens the reader may open, resolved like fill()
     * (one resolve() per type, cached for the request). Tokens inside code are not references. An item the reader may
     * not open is absent: the client API shows the neutral placeholder for it.
     *
     * @param ChatUserInterface $viewer The reader
     * @param string $body Stored Markdown
     * @param ChatConversation|null $conversation 2.6: the message's conversation (typed cards)
     * @param string|null $contextKey 2.6: the client API context of the request
     * @param bool $api 2.6: rendered for the client API (false: the dock)
     * @param string|null $botKey 2.16.1 (audit ZJK-6): the bot that posted the message ({@see ChatMessage::getBotKey()});
     *                            null for a person: a bot-only card type is then absent (the neutral placeholder)
     *
     * @return array<string, ChatReference> `type:id` => card
     */
    public function cardsFor(ChatUserInterface $viewer, string $body, ?ChatConversation $conversation = null, ?string $contextKey = null, bool $api = true, ?string $botKey = null): array
    {
        $tokens = self::parse($body);

        return $tokens === [] ? [] : $this->honoured($this->resolveFor($viewer, $tokens, $conversation instanceof ChatConversation && $this->cards?->isEnabled() === true ? ChatCards::scope($viewer, $conversation, $contextKey, $api) : null), $botKey);
    }

    /**
     * 2.4 (client API v1): the label and icon of a reference type (its provider's); null for a type no provider has.
     *
     * @param string $type The type key
     *
     * @return array{label: string, icon: string}|null The type's label and icon
     */
    public function typeView(string $type): ?array
    {
        $provider = $this->providers()[$type] ?? null;
        if ($provider === null) {
            $card = $this->cards?->typeView($type);

            return $card === null ? null : ['label' => $card['label'], 'icon' => $card['icon']];
        }

        return ['label' => $provider->label(), 'icon' => $provider->icon()];
    }

    /**
     * 2.6 (spec 259): every reference and card type key (a composer action's slash alias may not take one).
     *
     * @return list<string>
     */
    public function typeKeys(): array
    {
        return [...array_keys($this->providers()), ...($this->cards?->keys() ?? [])];
    }

    /**
     * 2.6 (spec 259): whether a type is a typed card type.
     *
     * @param string $type The type key
     */
    public function isCardType(string $type): bool
    {
        return $this->cards?->isCardType($type) === true;
    }

    /**
     * 2.6: whether a stored body holds a typed card token (outside code). Forwarding such a message is refused in v1.
     *
     * @param string $body Stored Markdown
     */
    public function hasCards(string $body): bool
    {
        return $this->cardTokens($body) !== [];
    }

    /**
     * 2.6: the typed card tokens of a body (outside code), each once, in order.
     *
     * @param string $body Markdown
     *
     * @return list<array{type: string, id: string}>
     */
    public function cardTokens(string $body): array
    {
        if ($this->cards?->isEnabled() !== true || !str_contains($body, '#[')) {
            return [];
        }
        $cards = [];
        foreach (self::parse($body) as $token) {
            if ($this->cards->isCardType($token['type'])) {
                $cards[$token['type'] . ':' . $token['id']] = ['type' => $token['type'], 'id' => $token['id']];
            }
        }

        return array_values($cards);
    }

    /**
     * 2.6 (spec 259): the body with the cards of a write body's `cards` field (`[{type, id}]`) appended, each as its own
     * paragraph (a full-width card), with the neutral title. validate() then asks canShare() for each.
     *
     * @param string $body The text
     * @param mixed $cards The decoded `cards` field (null: none)
     *
     * @throws InvalidArgumentException `invalid_cards` (not a list of at most MAX_REFERENCES `{type, id}` objects of
     *                                  strings) or `card_not_allowed` (a type that is not a card type)
     *
     * @return string The body to send
     */
    public function withCards(string $body, mixed $cards): string
    {
        if ($cards === null || $cards === []) {
            return $body;
        }
        if (!is_array($cards) || !array_is_list($cards) || count($cards) > self::MAX_REFERENCES) {
            throw new InvalidArgumentException(self::INVALID_CARDS);
        }
        $tokens = [];
        foreach ($cards as $card) {
            if (!is_array($card) || array_keys($card) !== ['type', 'id'] && array_keys($card) !== ['id', 'type']) {
                throw new InvalidArgumentException(self::INVALID_CARDS);
            }
            $type = $card['type'];
            $id   = $card['id'];
            if (!is_string($type) || !is_string($id) || preg_match(ChatCardText::KEY_PATTERN, $type) !== 1 || preg_match(ChatCardText::ID_PATTERN, $id) !== 1) {
                throw new InvalidArgumentException(self::INVALID_CARDS);
            }
            if (!$this->isCardType($type)) {
                throw new InvalidArgumentException(self::CARD_NOT_ALLOWED);
            }
            $tokens[$type . ':' . $id] = '#[' . self::NEUTRAL_TITLE . '](' . $type . ':' . $id . ')';
        }
        $text = rtrim($body);

        return ($text === '' ? '' : $text . "\n\n") . implode("\n\n", $tokens);
    }

    /**
     * 2.6 (spec 259): an edit changes the text only. The card tokens of the new text are dropped and the stored
     * message's cards are appended again, unchanged (a card is shared once, at send; to remove one, delete the message).
     *
     * @param string $stored The stored body
     * @param string $edited The new text
     *
     * @return string The body to store
     */
    public function keepCards(string $stored, string $edited): string
    {
        $kept = $this->cardTokens($stored);
        if ($kept === [] && $this->cardTokens($edited) === []) {
            return $edited;
        }
        $text = (string) preg_replace_callback(self::CODE_OR_TOKEN, fn (array $match): string => $match[1] !== '' ? $match[1] : ($this->isCardType($match[3]) ? '' : $match[0]), self::safeTitles($edited));

        return $this->withCards(trim($text), $kept);
    }

    /**
     * 2.4 (client API v1): whether a card URL may be followed (root-relative, never `//host`, or http(s); no spaces or
     * control characters), as the dock's chips decide.
     *
     * @param string $url The card's URL
     *
     * @return bool True when safe to link
     */
    public static function isSafeLink(string $url): bool
    {
        return preg_match('~^(?:/(?![/\\\\])|https?://)~i', $url) === 1 && preg_match('/[\x00-\x20]/', $url) !== 1;
    }

    /**
     * The neutral placeholder of an item the reader may not open ("Content not visible").
     *
     * @param string|null $locale Locale; null for the current one
     *
     * @return string The translated placeholder
     */
    public function restricted(?string $locale = null): string
    {
        return $this->translator->trans('chat.reference_restricted', [], self::DOMAIN, $locale);
    }

    /**
     * Cards of the tokens readable by the viewer (cached per viewer for the request).
     *
     * @param list<array{title: string, type: string, id: string}> $tokens
     *
     * @return array<string, ChatReference> `type:id` => card
     */
    private function resolveFor(ChatUserInterface $viewer, array $tokens, ?ChatCardScope $cardScope = null): array
    {
        $viewerId   = (string) ChatUserReferences::key($viewer);
        $cache      = $this->resolved[$viewerId] ?? [];
        $missing    = [];
        $cardTokens = [];
        foreach ($tokens as $token) {
            if ($this->isCardType($token['type'])) {
                $cardTokens[] = $token;

                continue;
            }
            if (!isset($cache[$token['type'] . ':' . $token['id']])) {
                $missing[$token['type']][$token['id']] = true;
            }
        }
        $scope = ChatReferenceScope::reader($viewer);
        foreach ($missing as $type => $set) {
            $ids      = array_map('strval', array_keys($set));
            $provider = $this->providers()[$type] ?? null;
            $found    = $provider?->resolve($scope, $ids) ?? [];
            foreach ($ids as $id) {
                $reference                = $found[$id] ?? null;
                $cache[$type . ':' . $id] = $reference instanceof ChatReference && $reference->type === $type && $reference->id === $id ? $reference : false;
            }
        }
        $this->resolved[$viewerId] = $cache;
        $found                     = array_filter($cache, static fn (ChatReference|false $reference): bool => $reference !== false);

        return $cardTokens === [] || !$cardScope instanceof ChatCardScope ? $found : $found + $this->renderCards($cardScope, $cardTokens);
    }

    /**
     * 2.16 (audit ZJK-1): whether a card of this type may show in a message posted by `$botKey` (null: a person). A
     * bot-only type shows only in a card message of a bot that lists it: never in a person's message or automatic
     * reply, including old messages that shared the type before it became bot-only.
     *
     * @param string $type The card type
     * @param string|null $botKey The bot that posted the message; null for a person
     */
    public function isHonoured(string $type, ?string $botKey): bool
    {
        return $this->bots?->isBotOnly($type) !== true || ($botKey !== null && $this->bots->mayPost($botKey, $type));
    }

    /**
     * 2.16 (audit ZJK-1): the resolved references without the bot-only cards the message's author may not show.
     *
     * @param array<string, ChatReference> $resolved `type:id` => reference
     *
     * @return array<string, ChatReference>
     */
    private function honoured(array $resolved, ?string $botKey): array
    {
        return array_filter($resolved, fn (ChatReference $reference): bool => !$reference->card instanceof ChatCard || $this->isHonoured($reference->type, $botKey));
    }

    /**
     * 2.6: the cards of the tokens the reader may see in the scope (cached per scope for the request).
     *
     * @param list<array{title: string, type: string, id: string}> $tokens Card tokens
     *
     * @return array<string, ChatReference> `type:id` => card
     */
    private function renderCards(ChatCardScope $scope, array $tokens): array
    {
        $cards = $this->cards;
        // Only reached for card tokens, which only exist with the card service.
        assert($cards instanceof ChatCards);
        $key     = $scope->key();
        $cache   = $this->cardsResolved[$key] ?? [];
        $missing = [];
        foreach ($tokens as $token) {
            if (!isset($cache[$token['type'] . ':' . $token['id']])) {
                $missing[$token['type']][$token['id']] = true;
            }
        }
        foreach ($missing as $type => $set) {
            $ids   = array_map('strval', array_keys($set));
            $found = $cards->render($scope, $type, $ids);
            foreach ($ids as $id) {
                $card                     = $found[$id] ?? null;
                $cache[$type . ':' . $id] = $card instanceof ChatCard ? new ChatReference($type, $id, $card->title, '', $card->subtitle, $card->badge, $card->tone, $card) : false;
            }
        }
        $this->cardsResolved[$key] = $cache;

        return array_filter($cache, static fn (ChatReference|false $reference): bool => $reference !== false);
    }

    /**
     * 2.6: the web card scope of a reader in a conversation (null without a conversation or card provider).
     */
    private function cardScope(ChatUserInterface $viewer, ?ChatConversation $conversation, ?string $contextKey = null, bool $api = false): ?ChatCardScope
    {
        return $conversation instanceof ChatConversation && $this->cards?->isEnabled() === true ? ChatCards::scope($viewer, $conversation, $contextKey, $api) : null;
    }

    /**
     * 2.6: refuses the message when the author may not share one of its cards here (`card_not_allowed`). Cards already
     * in the stored message (an edit keeps them) are not asked again.
     *
     * @param ChatCardScope $scope The author, the conversation and where the author writes from
     * @param list<array{title: string, type: string, id: string}> $tokens The body's tokens
     * @param list<string> $alreadyShared `type:id` of the cards the message already holds
     *
     * @throws InvalidArgumentException `card_not_allowed`
     */
    private function assertShareable(ChatCardScope $scope, array $tokens, array $alreadyShared): void
    {
        $cards = $this->cards;
        // Only reached for card tokens, which only exist with the card service.
        assert($cards instanceof ChatCards);
        $asked  = [];
        $shared = array_flip($alreadyShared);
        foreach ($tokens as $token) {
            $key = $token['type'] . ':' . $token['id'];
            if (!$cards->isCardType($token['type']) || isset($asked[$key]) || isset($shared[$key])) {
                continue;
            }
            $asked[$key] = true;
            // 2.16 (Beacon spec 275): a bot's card type is never shared by a person, whatever canShare() answers.
            if ($this->bots?->isBotOnly($token['type']) === true || !$cards->canShare($scope, $token['type'], $token['id'])) {
                throw new InvalidArgumentException(self::CARD_NOT_ALLOWED);
            }
        }
    }

    /**
     * The card of a readable item, or the neutral chip (no title, type, project, status or id). `$block`: alone in its
     * paragraph (full-width card), otherwise a compact chip within the text; the title attribute carries the full text.
     */
    private function chip(?ChatReference $reference, bool $block = false): string
    {
        $variant = $block ? ' nowo-chat-ref--block' : '';
        if (!$reference instanceof ChatReference) {
            return '<span class="nowo-chat-ref nowo-chat-ref--restricted' . $variant . '"><span class="nowo-chat-ref__icon" data-icon="lock" data-icon-size="14" aria-hidden="true"></span><span class="nowo-chat-ref__title">' . $this->escape($this->restricted()) . '</span></span>';
        }
        if ($reference->card instanceof ChatCard) {
            return $this->cardHtml($reference, $reference->card, $block);
        }
        $provider = $this->providers()[$reference->type];
        $card     = $reference->toArray();
        $inner    = '<span class="nowo-chat-ref__icon" data-icon="' . $this->escape($provider->icon()) . '" data-icon-size="14" aria-hidden="true"></span>'
            . '<span class="nowo-chat-ref__type">' . $this->escape($provider->label()) . '</span>'
            . '<span class="nowo-chat-ref__title">' . $this->escape($card['title']) . '</span>'
            . ($card['subtitle'] === '' ? '' : '<span class="nowo-chat-ref__subtitle">' . $this->escape($card['subtitle']) . '</span>')
            . ($card['badge'] === '' ? '' : '<span class="nowo-chat-ref__badge nowo-chat-ref__badge--' . $card['tone'] . '">' . $this->escape($card['badge']) . '</span>');
        $full       = implode(' · ', array_filter([$provider->label(), $card['title'], $card['subtitle'], $card['badge']], static fn (string $part): bool => $part !== ''));
        $attributes = ' data-ref-type="' . $this->escape($reference->type) . '" title="' . $this->escape($full) . '"';

        return self::isSafeLink($reference->url)
            ? '<a class="nowo-chat-ref' . $variant . '" href="' . $this->escape($reference->url) . '"' . $attributes . '>' . $inner . '</a>'
            : '<span class="nowo-chat-ref' . $variant . '"' . $attributes . '>' . $inner . '</span>';
    }

    /**
     * 2.6 (spec 259): a typed card as the reader sees it: type, title, subtitle, badge, facts and actions (same-origin
     * links; `data-card-dialog` ones open in the dock's dialog). Every text escaped; the card itself is no link. 2.29:
     * `data-card-line` is the generic line of a secret type whose provider gives one (the dock's own previews and copies).
     */
    private function cardHtml(ChatReference $reference, ChatCard $card, bool $block): string
    {
        $type = $this->cards?->typeView($reference->type) ?? ['label' => '', 'icon' => 'key', 'secret' => true];
        $head = '<span class="nowo-chat-ref__icon" data-icon="' . $this->escape($type['icon']) . '" data-icon-size="14" aria-hidden="true"></span>'
            . ($type['label'] === '' ? '' : '<span class="nowo-chat-ref__type">' . $this->escape($type['label']) . '</span>')
            . '<span class="nowo-chat-ref__title">' . $this->escape($card->title) . '</span>'
            . ($card->subtitle === '' ? '' : '<span class="nowo-chat-ref__subtitle">' . $this->escape($card->subtitle) . '</span>')
            . ($card->badge === '' ? '' : '<span class="nowo-chat-ref__badge nowo-chat-ref__badge--' . $card->tone . '">' . $this->escape($card->badge) . '</span>');
        $facts = '';
        foreach ($card->facts as $fact) {
            $facts .= '<span class="nowo-chat-card__fact" role="listitem"><span class="nowo-chat-card__fact-label">' . $this->escape($fact->label) . '</span> <span class="nowo-chat-card__fact-value">' . $this->escape($fact->value) . '</span></span>';
        }
        // 2.16 (Beacon spec 275): `post` / `select` actions are buttons the dock sends to the card action route (no URL).
        // 2.17 (FR-017): each action carries its slot; from the third on they are repeated in the "More" menu, and CSS
        // (a container query) shows the first 3 inline (2 on a narrow card) and hides their copies in the menu.
        $actions = '';
        $menu    = '';
        foreach ($card->actions as $slot => $action) {
            $actions .= $this->cardActionHtml($action, $slot, false);
            if ($slot >= self::CARD_ACTIONS_INLINE_MIN) {
                $menu .= $this->cardActionHtml($action, $slot, true);
            }
        }
        if ($menu !== '') {
            $actions .= '<button type="button" class="nowo-chat-card__more" data-card-more aria-haspopup="menu" aria-expanded="false">' . $this->escape($this->translator->trans('chat.card_more', [], self::DOMAIN)) . '</button>'
                . '<span class="nowo-chat-card__menu" popover="auto" data-card-menu><span class="nowo-chat-card__menu-list" focusgroup="menu nomemory" aria-label="' . $this->escape($this->translator->trans('chat.card_more_actions', [], self::DOMAIN)) . '">' . $menu . '</span></span>';
        }

        $line = $this->cards?->previewLine($reference->type);

        return '<span class="nowo-chat-ref nowo-chat-card nowo-chat-card--' . $card->state->value . ($block ? ' nowo-chat-ref--block' : '') . '" data-ref-type="' . $this->escape($reference->type) . '" data-card-type="' . $this->escape($reference->type) . '" data-card-id="' . $this->escape($reference->id) . '" data-card-secret="' . ($type['secret'] ? '1' : '0') . '"' . ($line === null ? '' : ' data-card-line="' . $this->escape($line) . '"') . '>'
            . '<span class="nowo-chat-card__head">' . $head . '</span>'
            . ($facts === '' ? '' : '<span class="nowo-chat-card__facts" role="list">' . $facts . '</span>')
            . ($actions === '' ? '' : '<span class="nowo-chat-card__actions" data-card-actions="' . count($card->actions) . '">' . $actions . '</span>')
            . '</span>';
    }

    /**
     * 2.17: one card action, inline or as an item of the "More" menu (same attributes, so the dock wires both the same
     * way). Links stay links; `post` / `select` are buttons. A `select` item of the menu has no `aria-expanded` (its
     * drop-down opens in place of the "More" button).
     */
    private function cardActionHtml(ChatCardAction $action, int $slot, bool $inMenu): string
    {
        $class = 'nowo-chat-card__action nowo-chat-card__action--' . $action->kind->value . ($inMenu ? ' nowo-chat-card__menu-item' : '');
        $data  = ' data-card-action="' . $action->key . '" data-card-slot="' . $slot . '"';
        if ($action->kind->isHandled()) {
            return '<button type="button" class="' . $class . '"' . $data . ' data-card-run="' . $action->kind->value . '"' . ($action->kind === ChatCardActionKind::Select && !$inMenu ? ' aria-expanded="false"' : '') . '>' . $this->escape($action->label) . '</button>';
        }

        return '<a class="' . $class . '" href="' . $this->escape($action->url) . '"' . $data . ($action->dialog ? ' data-card-dialog' : '') . '>' . $this->escape($action->label) . '</a>';
    }

    /**
     * Providers by key. A key that is not a valid type, or a second provider of the same key, is a configuration
     * error: it fails loudly instead of letting service order decide which provider answers.
     *
     * @return array<string, ChatReferenceProviderInterface>
     */
    private function providers(): array
    {
        if ($this->byKey === null) {
            $byKey = [];
            foreach ($this->providers as $provider) {
                $key = $provider->key();
                if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $key) !== 1 || isset($byKey[$key])) {
                    throw new LogicException(sprintf('Chat reference provider %s: the key "%s" is invalid or already taken.', $provider::class, $key));
                }
                $byKey[$key] = $provider;
            }
            // 2.6: a card type and a reference type share the token grammar, so a key belongs to one of them only.
            foreach ($this->cards?->keys() ?? [] as $key) {
                if (isset($byKey[$key])) {
                    throw new LogicException(sprintf('Chat card type "%s" is also a reference type: card and reference keys must be unique.', $key));
                }
            }
            // @igor-ignore - built once from the container's immutable provider list, not per-request state.
            $this->byKey = $byKey;
        }

        return $this->byKey;
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
