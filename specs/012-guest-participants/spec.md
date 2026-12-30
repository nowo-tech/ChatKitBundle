# Feature specification: Guest participants — 2.22

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Draft (spec only; nothing implemented). Owner questions Q-G-1..Q-G-18 below are open.
**Request**: host application request 2026-12-15 "ChatKit — guest participants" (host application spec 286 block A, owner decision
D-20261215-06). The host application's own spec (`specs/286-chat-guests/` on its branch `docs/1.204.0-chat-guests`) owns the
invitation, the one-time code, the `^/guest/` firewall and session, the organisation switch, the plan limit, the admin
screens, the e-mails and the GDPR lookup by e-mail; this spec covers only what ChatKit must provide.
**Owner priority (2026-12-15)**: a host application request, so it goes ahead of plan work. Proposed slot: **2.22.0, around
2027-01-22**, right after 2.21.0 (import, spec 011) and 2.21.1 (guest linking). Parts C, D and B of spec 010's plan move
one release later again (Q-G-1).
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md)
**Depends on**:

- [spec 010](../010-chatkit-owned-channels/spec.md) (2.19.0 / 2.20.0): `nowo_chat_channel` (`scope_key`, `archived_at`,
  `visibility`), `nowo_chat_channel_rule`, `ChatChannelPolicyInterface`, `ChatChannelVoter`, `ChatChannelsInterface`,
  `ChatChannelChangedEvent`, the channel → conversation lock order;
- [spec 011](../011-import-api/spec.md) (2.21.0 / 2.21.1): guest authors (`nowo_chat_guest_author`,
  `nowo_chat_message.guest_author_id`), `ChatImportAuthor::guest()`, `ChatGuestAuthorsInterface`,
  `ChatPersonalData::exportGuest()` / `eraseGuest()`, `ChatGuestErasedEvent`, client API `author.kind` /
  `author.guest`, the read floor `nowo_chat_conversation.import_floor_message_id`, `import_state`.

Guests join **ChatKit-owned channels only** (spec 010). Host-owned channels (`ChatChannelSourceInterface`) have no
`scope_key` ChatKit can check, so they never take guests.

## Table of contents

- [Summary](#summary)
- [Today's model (2.18 + specs 010 / 011)](#todays-model-218--specs-010--011)
- [User scenarios](#user-scenarios)
- [Names at a glance](#names-at-a-glance)
- [Guest identity and participation](#guest-identity-and-participation)
- [Guest principal resolution](#guest-principal-resolution)
- [Keeping guests off every user path](#keeping-guests-off-every-user-path)
- [The guest voter](#the-guest-voter)
- [Read floor: `joined_at` and `floor_message_id`](#read-floor-joined_at-and-floor_message_id)
- [Posting, editing and deleting as a guest](#posting-editing-and-deleting-as-a-guest)
- [What a guest sees of other content](#what-a-guest-sees-of-other-content)
- [Mentions](#mentions)
- [Payloads: `author.kind` everywhere](#payloads-authorkind-everywhere)
- [The guest surface (dock mode `guest`)](#the-guest-surface-dock-mode-guest)
- [Members' side](#members-side)
- [Moderation and removal](#moderation-and-removal)
- [Realtime](#realtime)
- [Unread for the host digest](#unread-for-the-host-digest)
- [Events](#events)
- [Privacy (GDPR)](#privacy-gdpr)
- [Worker mode and concurrency](#worker-mode-and-concurrency)
- [Limits](#limits)
- [Configuration](#configuration)
- [Database migrations](#database-migrations)
- [Security](#security)
- [Tests plan](#tests-plan)
- [Delivery plan](#delivery-plan)
- [Success criteria](#success-criteria)
- [Out of scope](#out-of-scope)
- [Owner questions](#owner-questions)

## Summary

A guest author of spec 011 with `source: "invite"` becomes a **guest participant**: a person without a host account who
reads and writes in the ChatKit-owned channels they were invited to, only from the moment they joined, always labelled
*Guest*. The host authenticates the guest (the host application: link + one-time code, its own firewall and cookie) and tells ChatKit
who the guest is through a new port, `ChatGuestPrincipalInterface`. ChatKit stores the membership
(`nowo_chat_guest_participant`), decides every guest action with its own voter (`ChatGuestVoter`), serves a reduced
dock (`guest` mode) on host-mounted routes and keeps guests away from every user route, user voter, directory, picker,
presence and read receipt: anything a guest is not allowed to see answers **404**.

The host manages memberships through `ChatGuestParticipantsInterface` (join, `removeGuestFromConversation`, list) and
reads per-guest unread counts for its e-mail digest through `ChatGuestUnreadInterface`. Everything is off until a
profile sets `guests.enabled: true` (env only, never a runtime setting).

## Today's model (2.18 + specs 010 / 011)

Read from the code at 2.18.1 (`main`) and the merged specs 010 and 011:

- **Who the caller is.** Web routes resolve the token's user through `ChatCurrentUserPort::resolve()` and then require
  `ChatUserInterface` + `ChatAccess::isReachable()` (`ChatApiController::chatUser()`); anything else answers
  `401 unauthorized`. Lookups go through `find()` / `findMessage()`, which answer `404 not_found` when the voter says no.
  The client API (`/chat/v1`, routes `nowo_chat_api_v1_*`) resolves a Bearer token with
  `ChatClientPrincipalResolverInterface` (401 / 403 `insufficient_scope` / 403 `module_forbidden`).
- **`ChatVoter`** (`nowo_chat.view|send|moderate|resolve`, `nowo_chat.message.*`) votes only when the resolved user is a
  `ChatUserInterface` and reachable; `ChatVoter::decide()` is the token-free twin the facades use. Spec 010 adds
  `ChatChannelVoter` (`nowo_chat.channel.*`). Neither has any notion of a guest.
- **Guest authors (2.21)** are inert: own table, no credentials, never a `ChatUserInterface`, never a voter subject,
  never in `ChatDirectoryInterface`, the picker, mentions, members, presence, reactions, read receipts or DMs; a forged
  call with a guest uuid answers 404 like an unknown user. Spec 011 says linking (2.21.1) is the only later change; this
  spec relaxes "never a member / never posts" **for `source: invite` only** and keeps everything else.
- **Messages**: `ChatMessage::MAX_LENGTH` = 4000, `ChatMessage::EDIT_WINDOW_SECONDS` = 900 (edit and delete-own),
  `ChatMarkdownRenderer` sanitises, `ChatMentions::TOKEN` = `@[name](publicId)` with `publicId` `[A-Za-z0-9_-]{1,64}`,
  `ChatMentions::GROUP_TOKEN` = `@channel` / `@here`, `ChatMentions::MAX_MENTIONS` = 20. Since 2.21 a message has
  `author_id` **or** `guest_author_id` (or neither).
- **Order and unread**: the timeline is ordered by row id. `ChatMessageRepository::countUnreadByConversation()` counts
  top-level, not deleted messages with `m.id > COALESCE(p.last_read_message_id, 0)` not written by the reader
  (`author_id IS NULL` counts as unread, so guest-authored messages are already unread for members). 2.21 adds the
  per-conversation `import_floor_message_id` (`effective cursor = MAX(participant cursor, floor)`, portable `CASE`).
  Threads keep their own cursor (`nowo_chat_thread_read`).
- **Realtime**: one private topic per user (`ChatTopics::forUser()` = `/nowo-chat/users/<publicId>`); the server decides
  the recipients on every publish (`ChatRecipients::of()`, `ChatPublisher`), subscriber JWTs only grant the caller's
  own topic (`ChatRealtimeTransportInterface::subscriberToken()`).
- **Budgets**: `limits.send_per_minute`, `actions_per_minute`, `reads_per_minute`, `typing_per_minute`,
  `mention_all_per_hour` … keyed by the person's public id (Symfony rate limiters).
- **Events**: `ChatMessageSentEvent`, `ChatThreadReplyEvent`, `ChatMentionEvent` carry the message entity and are read by
  host listeners (the host application webhooks, audit) that assume a person or a system author.
- **Dock**: `dock.html.twig` renders nothing for visitors without a chat user ("Guests and unreachable accounts get
  nothing"); one external deferred script `js/nowo-chat.js` from the `nowo_chat_kit` asset package (REQ-ASSETS-004), no
  inline script; theme tokens `--nowo-chat-*` over UiKit `--nowo-ui-*` (REQ-UI-003).
- **GDPR**: `ChatPersonalData::export()` / `erase()` for users; 2.21 adds `exportGuest()` / `eraseGuest()` and says the
  purge deletes guest rows left without messages.
- **Concurrency**: one `ChatKitWrites::runRecovering()` unit per action; `ChatKitRowLock` on the `nowo_chat_channel` row,
  then `ChatConversationRepository::lockActivity()` on the conversation (spec 010 order); send locks only the
  conversation.

## User scenarios

- **US-01 (P1)**: Elena, admin of `#acme-rollout`, invites `luis@acme.example` in the host application. After the code step the host application calls
  `ChatGuestAuthorsInterface::upsertInvited()` and `ChatGuestParticipantsInterface::join()`; Luis lands on
  `/guest/chat`, sees only `#acme-rollout`, from his join on, and writes. Members see "Luis (Acme) · Guest".
- **US-02 (P1)**: Luis is invited to `#acme-support` too; the same guest uuid joins a second conversation; his list shows
  both, each with its own floor.
- **US-03 (P1)**: Luis copies a member URL (`/chat/api/conversations/<uuid>`, `/chat/v1/me`, a file URL, the search
  dialog) with his guest session: every one answers 404 (or the host's login), never data.
- **US-04 (P1)**: Luis guesses the uuid of another channel, a DM, a message older than his join or a thread whose root
  is older: 404, the same answer as an unknown uuid.
- **US-05 (P1)**: Luis tries to attach a file, use `/secret`, buzz or start a conversation: 422 with a stable code; the
  dock offers none of it.
- **US-06 (P1)**: Elena removes Luis from `#acme-rollout` while he is typing: his next request there answers 404, the
  channel leaves his list at once (realtime hint), his half-sent message is either stored before the removal or refused.
- **US-07 (P1)**: Ana (member) types `@Lu` in `#acme-rollout` and gets Luis in the autocomplete; in `#internal`, where
  Luis is not, he is not offered and a pasted guest token stays plain text.
- **US-08 (P2)**: the host application's daily digest job asks `ChatGuestUnreadInterface` for Luis: "3 unread in #acme-support from
  Elena, Marta", no text.
- **US-09 (P2)**: Luis asks for erasure; the host application finds his uuid and calls `ChatPersonalData::eraseGuest()`: his messages
  become *Former guest* tombstones, his participations go, his sessions end on the host side.
- **US-10 (P1)**: a host that never enables `guests` sees no change: same routes, same answers, same queries.

## Names at a glance

| Kind | Name | Notes |
|------|------|-------|
| Host port (required when `guests.enabled`) | `ChatGuestPrincipalInterface` | `resolve(ChatRequestContext): ?ChatGuestPrincipal` |
| Model | `ChatGuestPrincipal` | `final readonly`: `guestUuid`, `scopeKey`, `conversationUuids`, `expiresAt`, `locale`, `sessionRef` |
| Host facade | `ChatGuestParticipantsInterface` | `isAvailable`, `join`, `removeGuestFromConversation`, `removeGuestEverywhere`, `participations`, `guestsOf` |
| Guest facade | `ChatGuestMessagesInterface` | `conversations`, `messages`, `thread`, `post`, `edit`, `delete`, `markRead`, `markThreadRead`, `leave`, `mentionCandidates` |
| Host facade | `ChatGuestUnreadInterface` | `unreadFor(guestUuid)`, `unreadForMany(list)` |
| 2.21 facade, extended | `ChatGuestAuthorsInterface` | + `upsertInvited(scopeKey, externalId, displayName)`, `rename(guestUuid, displayName)` |
| Voter | `ChatGuestVoter` | attributes `nowo_chat.guest.view`, `.post`, `.reply`, `.edit`, `.delete`, `.read` on `ChatGuestSubject` |
| Request guard | `ChatGuestExclusionListener` + `ChatGuestRequestState` | 404 on every non-guest ChatKit route when a guest resolves |
| Exception | `ChatGuestException` | stable `code` (list in [Posting](#posting-editing-and-deleting-as-a-guest)) |
| Events | `ChatGuestJoinedEvent`, `ChatGuestRemovedEvent`, `ChatGuestMessagePostedEvent`, `ChatGuestMessageChangedEvent` | ids only; 2.21 `ChatGuestErasedEvent` reused |
| Tables | `nowo_chat_guest_participant`, `nowo_chat_guest_thread_read` | DDL in [Database migrations](#database-migrations) |
| Routes | `nowo_chat_guest_*` from `@NowoChatKitBundle/Resources/config/routes_guest.php` | host-mounted (the host application: prefix `/guest/chat`) |
| Twig | `@NowoChatKitBundle/guest.html.twig`, `nowo_chat_guest_config()` | dock mode `guest` |
| Script | `js/nowo-chat-guest.js` (source `guest-dock.ts`) | separate entry; no member-only code |
| Realtime topic | `/nowo-chat/guests/<guestUuid>` (`ChatTopics::forGuest()`) | one private topic per guest (Q-G-17) |

## Guest identity and participation

### Identity (2.21 table, new source)

- A guest participant is a `nowo_chat_guest_author` row with `source = 'invite'`. The host creates or reuses it with
  `ChatGuestAuthorsInterface::upsertInvited(string $scopeKey, string $externalId, string $displayName): string` (returns
  the guest uuid; idempotent on the 2.21 unique `(scope_key, source, external_id)`; the host application's external id is its own
  `ChatGuest` id, e.g. `beacon:guest:<uuid>`, `ChatChannelKey` character rule).
- `rename(string $guestUuid, string $displayName): void`: the guest edits the name at join (the host application). Same display-name
  rules as 2.21 (1–80 characters, control / format / bidi classes refused). No suffix is stored or added for `invite`
  (the *Guest* badge carries the label; imports keep "Name (Slack)").
- Imported guests (`source: slack`, …) stay inert: `join()` refuses them (`guest_not_invitable`). A Slack guest who is
  later invited gets a **new** `invite` guest; linking the two is out of scope (2.21.1 links guests to accounts, not to
  each other).
- Erased guests (`erased_at` set) cannot join, post or resolve as principals (`guest_erased`, 404 on the surface).

### Participation (new table)

`nowo_chat_guest_participant`, one row per (conversation, guest), unique `(conversation_id, guest_author_id)`:

| Column | Notes |
|--------|-------|
| `conversation_id` | FK → `nowo_chat_conversation`, `ON DELETE CASCADE`. Must be a ChatKit-owned **channel** (`ConversationKind::Channel` with a `nowo_chat_channel` row). |
| `guest_author_id` | FK → `nowo_chat_guest_author`, `ON DELETE CASCADE`. `source = invite`. |
| `joined_at` | Time of the (last) join. Display only ("You joined on …"), never used for ordering. |
| `floor_message_id` | The read floor: the highest message id of the conversation (top level and replies) when the guest joined, set under the conversation lock. See [Read floor](#read-floor-joined_at-and-floor_message_id). |
| `last_read_message_id` | The guest's read cursor (like `nowo_chat_participant.last_read_message_id`). |
| `removed_at`, `removed_reason` | Null while active. `removed` (admin / moderator), `left` (the guest), `erased`, `channel_gone`. |
| `added_by_*`, `removed_by_*` | User references, `SET NULL`, both user-reference modes. Audit only. |
| `version` | Optimistic version, bumped on join / remove / rejoin. |
| `created_at`, `updated_at` | |

Rules:

- **Channels only**: DMs, groups (spec 010 part B), support tickets and host-owned channels refuse a join
  (`guest_conversation_unsupported`). Part B (2.26 since the 2026-12-17 renumbering; 2.25 in Q-G-1) must keep this refusal; a test pins it.
- **Same scope**: `nowo_chat_channel.scope_key` must equal the guest's `scope_key`, byte for byte
  (`guest_scope_mismatch`); there are no cross-organisation channels.
- **Not archived, not importing**: `archived_at IS NULL` and `import_state` null or `sealed`
  (`channel_archived`, `channel_not_found`).
- **Never** a `nowo_chat_participant` row, a `nowo_chat_channel_rule`, a user row, a directory entry or a recipient of
  user features (presence, push, typing, read receipts, saved messages, mentions inbox).
- `join()` on an active row is a no-op (same view, `joined: false`); on a removed row it **rejoins**: `removed_*` cleared,
  `joined_at` = now and a **new** floor (Q-G-9). Invitation, plan limit and "who may invite" are the host's checks;
  ChatKit records `added_by` and enforces only its own invariants (channel kind, scope, state, `max_per_conversation`,
  `max_conversations_per_guest`).

### `ChatGuestParticipantsInterface` (host facade)

```php
interface ChatGuestParticipantsInterface
{
    /** guests.enabled && channels.enabled for the current profile; cheap, no DB call, never memoised. */
    public function isAvailable(): bool;

    /** Joins (or rejoins) a guest to a ChatKit-owned channel conversation; idempotent while active. */
    public function join(string $guestUuid, string $conversationUuid, ?ChatUserInterface $invitedBy = null): ChatGuestParticipationView;

    /** Ends one participation (removed by an admin / moderator, or by the host on its own revocations); false when already gone. */
    public function removeGuestFromConversation(string $guestUuid, string $conversationUuid, ?ChatUserInterface $actor = null, ChatGuestRemoval $reason = ChatGuestRemoval::Removed): bool;

    /** Ends every active participation of the guest (host "remove everywhere", block); returns how many ended. */
    public function removeGuestEverywhere(string $guestUuid, ?ChatUserInterface $actor = null): int;

    /** Active (and, with $includeRemoved, removed) participations of a guest. */
    public function participations(string $guestUuid, bool $includeRemoved = false): array;              // list<ChatGuestParticipationView>

    /** Active guests of a conversation, for a viewer allowed to see the channel (members modal); [] otherwise. */
    public function guestsOf(string $conversationUuid, ChatUserInterface $viewer): array;                 // list<ChatGuestMemberView>
}
```

- `ChatGuestParticipationView {guestUuid, conversationUuid, channelUuid, scopeKey, joinedAt, removedAt, removedReason,
  joined: bool}`; `ChatGuestMemberView {guestUuid, displayName, initials, joinedAt}` (no e-mail: ChatKit never stores
  one).
- `removeGuestFromConversation()` with an actor checks `ChatChannelVoter::MANAGE` on the channel (channel admin or scope
  moderator; Q-G-15) and throws `ChatGuestException(guest_remove_forbidden)` otherwise; with `actor: null` it is a host
  system action (the host application: invitation revoked, plan limit lowered, switch off, block).
- `ChatGuestRemoval` enum: `Removed`, `Left`, `Erased`, `ChannelGone`.

## Guest principal resolution

```php
interface ChatGuestPrincipalInterface
{
    /**
     * The guest of this request, or null. Called at most once per request (memo keyed by the main request), never
     * cached across requests. Return null for no guest, an expired or revoked session, a blocked guest, or when the
     * host's switch is off.
     */
    public function resolve(ChatRequestContext $request): ?ChatGuestPrincipal;
}

final readonly class ChatGuestPrincipal
{
    public function __construct(
        public string $guestUuid,               // nowo_chat_guest_author.uuid
        public string $scopeKey,                // the organisation scope (spec 010 scope_key)
        public array $conversationUuids,        // list<string>, the host's allowed conversations (≤ 200)
        public ?DateTimeImmutable $expiresAt,   // session expiry; caps the realtime token
        public ?string $locale = null,          // one of the 7 locales, else the request's
        public ?string $sessionRef = null,      // opaque host id for audit (never a secret)
    ) {}
}
```

ChatKit **never trusts the principal alone**. On every request `ChatGuestAccess::allowedConversations()` intersects,
in one query:

1. the principal's `conversationUuids` (deduplicated, ≤ 200, UUID shape checked; more → the request is refused as if
   `resolve()` returned null, logged once);
2. active participation rows of `guestUuid` (`removed_at IS NULL`);
3. the guest row: exists, `source = 'invite'`, `erased_at IS NULL`, `scope_key = principal.scopeKey` (binary);
4. the channel: ChatKit-owned, `scope_key = principal.scopeKey`, not archived, not importing;
5. the profile: `guests.enabled` and `channels.enabled`.

Only conversations passing all five are visible. So a host that forgets to drop a revoked conversation from the session
still loses it the moment ChatKit removes the row, and a ChatKit row the host no longer lists is hidden as well (both
sides must agree). The query uses `uniq_nowo_chat_guest_participant` and the conversation and channel primary keys.

Profile: the principal is resolved for the request's profile (`ChatRequestContexts`), like every other port.

## Keeping guests off every user path

Three independent layers; any one of them is enough to deny, and the security matrix tests each alone:

1. **Separate types.** `ChatGuestPrincipal` is not a `ChatUserInterface` and cannot be made one (final class, no user
   methods). No user facade (`ChatMessagingInterface`, `ChatServiceInterface`, `ChatAccessInterface`,
   `ChatChannelsInterface`, `ChatImportInterface`, …) accepts it. A guest uuid passed where a user public id is expected
   goes through `ChatActorResolver` / `ChatDirectoryInterface`, finds nobody and answers as for an unknown user (false /
   404), as 2.21 already pins.
2. **`ChatGuestExclusionListener`** (kernel `request`, after the router, priority below the firewall): when
   `guests.enabled` and the matched route is a ChatKit route that is **not** a guest route — `nowo_chat_api_*`,
   `nowo_chat_page*`, `nowo_chat_search_*`, `nowo_chat_file`, `nowo_chat_api_v1_*` (client API), and every route a later
   release adds outside `nowo_chat_guest_*` — it calls `ChatGuestPrincipalInterface::resolve()`; a non-null answer ends
   the request with `404 not_found` (JSON on API routes, the host's 404 page otherwise), before any controller, voter or
   query runs. The listener stores the decision in `ChatGuestRequestState` (a main-request attribute
   `_nowo_chat_guest`).
3. **Voters refuse a guest request.** `ChatVoter` and `ChatChannelVoter` return false when `ChatGuestRequestState` says
   the main request belongs to a guest, whatever the token holds (a host whose guest user class happens to implement
   `ChatUserInterface` is still safe). `ChatGuestVoter` never reads the token at all (below).

The reverse direction: guest routes resolve the principal first; no principal → 404. A request where **both** a chat
user (token) and a guest principal resolve is ambiguous: guest routes answer 404 and user routes answer 404 (layer 2);
it is logged once per request at `warning` with the route name only. The host application's separate firewalls (`^/guest/` cookie
with `Path=/guest`) make this case impossible in practice; ChatKit does not rely on it.

The client API and the desktop client are user-only: `ChatClientApiGuard` also checks `ChatGuestRequestState`, and a guest
never gets a client token (host rule, the host application FR-021).

## The guest voter

`ChatGuestVoter` votes on a `ChatGuestSubject {principal: ChatGuestPrincipal, target: ChatConversation|ChatMessage}`
built by the guest controller or the guest facade **after** `resolve()`. It never looks at the security token, so a user
token cannot satisfy it and a guest principal cannot reach `ChatVoter`. `ChatGuestVoter::decide()` is the token-free
twin used by `ChatGuestMessagesInterface`. Deny by default, re-read every request, no memo beyond the request.

| Attribute | Subject | Granted when |
|-----------|---------|--------------|
| `nowo_chat.guest.view` | conversation | conversation ∈ `ChatGuestAccess::allowedConversations()` |
| `nowo_chat.guest.view` | message | view on its conversation, and `COALESCE(thread_root_id, id) > floor_message_id`, and the message is not an import placeholder |
| `nowo_chat.guest.post` | conversation | view, `guests.enabled`, not archived (re-read under the conversation lock when writing) |
| `nowo_chat.guest.reply` | message (root) | view on the root, `post` on its conversation, root `canStartThread()`, threads offered (`ChatMenuOptions::threadsEnabled()`) |
| `nowo_chat.guest.edit` | message | view, `guest_author_id` = the guest, not deleted, `isWithinEditWindow(now)`, not a system / bot / buzz row, `post` on its conversation |
| `nowo_chat.guest.delete` | message | view, own (as edit), not deleted, within the edit window |
| `nowo_chat.guest.read` | conversation or root | view |

Every other attribute, subject or combination is denied, and every denial on the guest surface is **404 `not_found`**
(the same body as an unknown uuid), except content refusals on an allowed action, which are 422
([Posting](#posting-editing-and-deleting-as-a-guest)).

## Read floor: `joined_at` and `floor_message_id`

Order is by id (house rule), so the floor is an **id**, not a time: imported channels (2.21) hold messages whose
`created_at` is years older than their id order, and a clock skew must not open history. `joined_at` is kept for
display only.

- At join, under the conversation lock: `floor_message_id = COALESCE(MAX(m.id), 0)` over the conversation (top level and
  replies), and never below `import_floor_message_id` (imports are sealed before a guest can join; the `MAX` already
  covers it).
- **Visible to the guest**: a top-level message with `m.id > floor`; a reply whose **root** has `id > floor`
  (`COALESCE(m.thread_root_id, m.id) > floor`). A reply posted after the join under an older root is invisible, and the
  root's thread cannot be opened (404). Pins, links tab, files tab and search are not offered to guests at all
  ([What a guest sees](#what-a-guest-sees-of-other-content)).
- **Timeline page** (`ChatGuestMessagesInterface::messages()`): the member query `findPage()` plus
  `AND m.id > :floor AND m.thread_root_id IS NULL`; `before` / `after` cursors are clamped to the floor. Uses
  `idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, …)` as today.
- **Thread page**: the root must pass the view rule; replies are `findReplies()` unchanged (all replies of a visible root
  are newer than the floor).
- **Guest unread** (conversation badges, list, `ChatGuestUnreadInterface`), one query for all the guest's conversations:

```sql
SELECT m.conversation_id AS cid, COUNT(m.id) AS n
  FROM nowo_chat_message m
  JOIN nowo_chat_guest_participant gp
    ON gp.conversation_id = m.conversation_id
   AND gp.guest_author_id = :guest
   AND gp.removed_at IS NULL
 WHERE m.conversation_id IN (:ids)
   AND m.thread_root_id IS NULL
   AND m.deleted_at IS NULL
   AND (m.guest_author_id IS NULL OR m.guest_author_id <> :guest)
   AND m.id > CASE WHEN COALESCE(gp.last_read_message_id, 0) > gp.floor_message_id
                   THEN COALESCE(gp.last_read_message_id, 0) ELSE gp.floor_message_id END
 GROUP BY m.conversation_id
```

  Portable `CASE` instead of `GREATEST` (SQLite), physical names from the metadata (table prefix, REQ-ORM-002), `:ids`
  as `ArrayParameterType::INTEGER`. `:guest` is the guest row id (an integer; no user-reference mode involved).
- **Guest thread unread**: `nowo_chat_guest_thread_read (participant_id, root_message_id, last_read_reply_id)`,
  replies `id > COALESCE(last_read_reply_id, 0)` under visible roots, not written by the guest.
- **Members' queries do not change**: guest-authored rows have `author_id IS NULL`, which
  `countUnreadByConversation()` already counts as unread for every member; the 2.21 import floor applies as specified
  there.
- `markRead()` moves `last_read_message_id` forward only (never below the floor, never backwards; `UPDATE … SET
  last_read_message_id = :id WHERE … AND COALESCE(last_read_message_id, 0) < :id`). "Mark unread" is not offered to
  guests.

## Posting, editing and deleting as a guest

`ChatGuestMessagesInterface` (framework-free; used by the guest controller, usable by the host):

```php
interface ChatGuestMessagesInterface
{
    public function conversations(ChatGuestPrincipal $guest): array;                                        // list<ChatGuestConversationView>
    public function messages(ChatGuestPrincipal $guest, string $conversationUuid, ?string $before = null, ?string $after = null, int $limit = 50): ChatGuestPage;
    public function thread(ChatGuestPrincipal $guest, string $conversationUuid, string $rootUuid, ?string $before = null, ?string $after = null, int $limit = 50): ChatGuestPage;
    public function post(ChatGuestPrincipal $guest, string $conversationUuid, string $body, ?string $threadRootUuid = null, ?string $idempotencyKey = null): ChatGuestMessageView;
    public function edit(ChatGuestPrincipal $guest, string $conversationUuid, string $messageUuid, string $body): ChatGuestMessageView;
    public function delete(ChatGuestPrincipal $guest, string $conversationUuid, string $messageUuid): void;
    public function markRead(ChatGuestPrincipal $guest, string $conversationUuid, string $messageUuid): void;
    public function markThreadRead(ChatGuestPrincipal $guest, string $conversationUuid, string $rootUuid, string $replyUuid): void;
    public function leave(ChatGuestPrincipal $guest, string $conversationUuid): void;
    public function mentionCandidates(ChatGuestPrincipal $guest, string $conversationUuid, string $query, int $limit = 10): array; // list<ChatGuestMentionCandidate>
}
```

- **Same pipeline as members**: the body goes through the `send` body pipeline of `ChatMessaging` (trim, `MAX_LENGTH`
  4000, `ChatMarkdownRenderer`, reserved card / secret-slot tokens neutralised, link extraction into
  `ChatMessageLink`), with a new internal origin `ChatWriteOrigin::Guest` (2.21 introduces `ChatWriteOrigin` with
  `Native` and `Import`). The row has `author_id = NULL`, `guest_author_id = <guest>`, `kind = text`.
- **Refused for guests (422, `ChatGuestException` codes)**: `guest_attachments_refused` (any `attachments` field, any
  draft), `guest_secret_refused` (a `/secret` command or a secret-slot token), `guest_command_refused` (any other slash
  command, including `/buzz`, `/away`, …), `guest_conversation_refused` (open a DM, group, ticket or channel). Reactions,
  buzz, pins, saves, forwards, link pinning, card actions and "mark unread" have **no guest route**: 404 on the surface,
  `guest_action_refused` (422) on the facade.
- **No unfurl** on a guest message: `ChatLinkUnfurlFetcherInterface` is never called for `ChatWriteOrigin::Guest`; the
  links are stored plain. Link previews of members' messages are shown to guests only as stored (no fetch on view).
- **Edit / delete own**: the member window (`EDIT_WINDOW_SECONDS` = 900, Q-G-2), same revision rows as members
  (`ChatMessageRevision`), same tombstone ("Message deleted"). A guest never deletes someone else's message.
- **`@channel` / `@here`** from a guest stay plain text (never granted), whatever the channel's mention policy.
- **Idempotency**: `post()` with an `Idempotency-Key` (surface: header) claims a `nowo_chat_idempotency` row scoped to
  `guest:<guestUuid>` in the same unit; a retry racing the first attempt replays the same message.
- **Budgets** ([Limits](#limits)): `guests.limits.posts_per_minute` / `posts_per_day` per guest uuid (Q-G-5), on top of
  the conversation's existing per-conversation protections; 429 `rate_limited` with `Retry-After`.
- **Leave**: `leave()` = `removeGuestFromConversation(reason: Left)` by the guest; leaving the last conversation is a
  host concern (the host application ends the session).

Other `ChatGuestException` codes: `guests_disabled`, `guest_not_found`, `guest_not_invitable`, `guest_erased`,
`guest_scope_mismatch`, `guest_conversation_unsupported`, `channel_not_found`, `channel_archived`,
`guest_limit_reached` (per conversation), `guest_conversations_limit_reached` (per guest), `guest_remove_forbidden`,
`invalid_body`, `too_long`, `edit_window_closed`, `rate_limited`, `conflict`. On the surface every "not found / not
allowed" code maps to 404, content codes to 422, budgets to 429, `conflict` to 409 `CONFLICT_001` + `Retry-After`.

## What a guest sees of other content

The guest view is built by a dedicated `ChatGuestPresenter` (not `ChatPresenter` with flags), so a member-only field
cannot leak by omission:

| Content | Shown to a guest |
|---------|------------------|
| Member author | `kind: "user"`, display name, initials, `uuid: null`, `handle` (below), no avatar URL, no badges except `bot` / `guest`, no presence, no profile |
| Guest author | `kind: "guest"`, display name, initials, *Guest* badge; `mine: true` on their own |
| Bot card (2.16) | "Card not available" placeholder (card data is computed per member viewer) |
| Reference cards (`ChatReferenceProviderInterface`), secret slots (2.10), card slots | "Not visible" placeholder; providers are never called with a guest |
| Attachments of member messages | "File not available" chip, no link; every file route is user-only (404) |
| Link unfurls already stored on member messages | shown as stored (title, site, image proxied as for members) — Q-G-14 |
| Reactions on messages | emoji + count only, never who reacted (Q-G-14) |
| Pins | no pins panel; a pin line pointing at a message the guest cannot see shows "pinned a message" without the snippet |
| Forwarded snippets | shown as members see them (a member chose to share them) |
| Read receipts, "seen by", message info, edit history of others | never (Q-G-3) |
| Presence, typing, status texts, auto-replies' "away" state | never (Q-G-4) |
| Channel | name, description, *This channel has guests*, archived state; never the rule list, groups or the member count |

`handle` = an opaque per-conversation id of a member (`HMAC-SHA256(guests.handle_key, conversationId . ':' . publicId)`
cut to 22 base64url characters), used only to insert a mention; it cannot be reused in another conversation or on a
user route, and the guest never learns a member's public id. The key is derived from `kernel.secret` at container build
(never stored in the database, never logged).

## Mentions

- **Guest token**: `@[Luis (Acme)](guest:<uuid>)`, a new `ChatMentions::GUEST_TOKEN`
  (`/@\[([^\[\]\n]{1,80})\]\(guest:([0-9a-f-]{36})\)/u`). The existing `TOKEN` cannot match it (the colon is outside
  `[A-Za-z0-9_-]`), so 2.18 parsers and old clients leave it as text.
- **Members mentioning a guest** (Q-G-10): granted only when the guest has an **active** participation in **that**
  conversation at send / edit time (checked under the conversation lock); otherwise the token becomes plain `@name`.
  Members' mention autocomplete (`/conversations/{uuid}/members` and the client API `members`) lists active guests of
  that conversation only, in a separate `guests` array. A guest mention writes **no** `nowo_chat_message_mention` row
  (the table is person-only); it renders highlighted for the guest, counts in `ChatGuestUnreadView::mentions`, sends no
  push.
- **Guests mentioning members** (Q-G-11): the guest's composer inserts `@[name](member:<handle>)`; the server maps the
  handle back to the member of that conversation and stores the normal `@[name](publicId)` token, so rendering, mention
  rows, the mentions inbox, `ChatMentionEvent` and push for the mentioned member work as for any mention, subject to
  `ChatMentions::MAX_MENTIONS`. An unknown or foreign handle becomes plain text.
- **Candidates for a guest** (`mentionCandidates()`): members of that conversation (person rules and group members via
  `ChatGroupSourceInterface::members()`, reachable, in scope) and its other active guests, matched on display name,
  ≤ 10 per call, `{kind, handle | guestUuid, name, initials}` only; budget `guests.limits.mention_lookups_per_minute`.
- **Erasure** rewrites guest tokens like user tokens: `eraseGuest()` replaces `@[name](guest:<uuid>)` in every body with
  `@…` (`ChatPersonalData::ERASED_MENTION`), batched by `ERASE_BATCH`.

## Payloads: `author.kind` everywhere

One shape for a guest author, in every member-facing payload (web dock JSON, page mode, client API v1, the host application's MCP read
models built on the client API views, realtime `message` events, push and digest texts):

```json
"author": {
  "kind": "guest",
  "uuid": null,
  "name": "Luis (Acme)",
  "initials": "LA",
  "avatarUrl": null,
  "bot": false,
  "badges": [{"key": "guest", "label": "Guest"}],
  "guest": {"id": "6d1f…", "source": "invite"}
}
```

- `kind` is the 2.21 enum (`user | guest | bot | system`); `uuid: null` means clients that open a profile or DM from
  `author.uuid` do nothing (as for a deleted user). An erased guest shows `name: "Former guest"`, no `guest.id`.
- The *Guest* badge: translation key `chat.guest.badge` in the 7 locales (en, es, fr, de, it, pt, nl), the same badge
  component as the 2.13 author badges (`_author_badges.html.twig`).
- Members' actions on a guest: no profile popover, no "Message", no add-to-channel; forged calls with a guest uuid on
  `POST /api/direct`, the members routes, `channels/{uuid}/members`, mentions or reactions answer 404 / plain text as in
  2.21.
- Client API v1 (additive, OpenAPI + parity test): message `author` as above; conversation rows of a channel with guests
  gain `channel.guests: {count}`; `GET conversations/{uuid}/members` gains `guests: [{id, name, initials, joinedAt}]`
  (users stay in their array, unchanged). `me.features` gains nothing (members need no flag to read guest messages).
- MCP: ChatKit ships no MCP server; the host application's `chat_*` read tools reuse the client API views and carry the same `kind`. No
  tool may target a guest (DM, mention, member add), and guests never use MCP.
- Guest-side payloads come only from `ChatGuestPresenter` ([What a guest sees](#what-a-guest-sees-of-other-content)).

## The guest surface (dock mode `guest`)

**Routes** (`@NowoChatKitBundle/Resources/config/routes_guest.php`, names `nowo_chat_guest_*`, the host imports them
under its own prefix and firewall; the host application: `/guest/chat`):

| Method | Path | Action |
|--------|------|--------|
| GET | `` | page (dock in `guest` mode, full page) |
| GET | `/api/conversations` | the guest's channels with unread counts |
| GET | `/api/conversations/{uuid}/messages` | timeline since join (`before` / `after`) |
| POST | `/api/conversations/{uuid}/messages` | post (body, `threadRoot?`, `Idempotency-Key`) |
| PATCH / DELETE | `/api/conversations/{uuid}/messages/{messageUuid}` | edit own / delete own |
| GET / POST | `/api/conversations/{uuid}/messages/{messageUuid}/thread` | thread of a visible root / reply |
| POST | `/api/conversations/{uuid}/messages/{messageUuid}/thread/read` | thread cursor |
| POST | `/api/conversations/{uuid}/read` | read cursor |
| GET | `/api/conversations/{uuid}/mentions` | mention candidates (`q`) |
| POST | `/api/conversations/{uuid}/leave` | leave the channel |
| GET | `/api/realtime` | hub URL + subscriber token for the guest topic |
| GET | `/api/csrf` | CSRF token (id `nowo_chat_guest`) |

Every write needs the `X-CSRF-TOKEN` header (token id `nowo_chat_guest`, distinct from the members' id) and passes the
same `Sec-Fetch-Site` / `Origin` check as `ChatApiController::sameOrigin()` (403 `invalid_csrf` / `cross_origin`).
Reads within `guests.limits.reads_per_minute`.

**UI** (Twig `@NowoChatKitBundle/guest.html.twig` + TypeScript `src/Resources/assets/src/guest-dock.ts`, built to
`public/js/nowo-chat-guest.js` and `public/css/nowo-chat-guest.css`):

- Shows: the guest's channels (name, unread badge, mention dot), the timeline since join with a "You joined on …"
  marker at the top, a Markdown text composer with mention autocomplete, threads of visible roots, own edit / delete
  (inside the window), "Leave channel", the realtime connection or polling (`guests.poll_seconds`).
- Never shows: directory, people picker, DMs, new conversation, search, settings, quick replies, saved, pins, files,
  links tab, status / presence, reactions picker, buzz, attach button, message info, forward, mark unread.
- A **separate entry**: the guest page loads only `nowo-chat-guest.js` (shared modules `format.ts`, `mention.ts`,
  `realtime.ts`, `dom.ts`, `logger.ts` are bundled in), never `nowo-chat.js`, so member-only code is not shipped to
  guests. REQ-ASSETS-001 (Vite strategy), REQ-ASSETS-002 (English JSDoc), REQ-ASSETS-003 (kebab-case file names),
  REQ-ASSETS-004 (`asset('js/nowo-chat-guest.js', 'nowo_chat_kit')`), REQ-ASSETS-005 (console line
  `📦 [nowo-chat-guest] script loaded (build <id>)`).
- **Host branding**: `guests.layout_template` (a UiKit layout, default `nowo_ui_kit.layouts.blank`) with the host's
  header block (organisation name, *Guest*, *Sign out* — host URLs); `--nowo-chat-*` tokens over the host's UiKit
  `--nowo-ui-*` tokens (REQ-UI-003); no host menu is rendered by ChatKit.
- **Strict CSP**: no inline script or style attribute; configuration in `data-*` attributes and one
  `<script type="application/json">`; every `<script>` / `<link>` ChatKit prints carries `nonce="{{ nowo_chat_csp_nonce
  }}"` when the host passes it (the host application: its per-request nonce); no `eval`, no `new Function`, no `innerHTML` with
  untrusted text (rendered HTML comes only from the server sanitiser); `connect-src` needs only the host origin and the
  hub.
- **WCAG 2.1 AA**: landmarks (`nav` channel list, `main` timeline, `form` composer), a polite live region for new
  messages and a single assertive announcement on access loss, visible focus, 44 px targets at 390 px, keyboard-only
  flows (tab order, `Escape` closes the thread panel, arrow keys in the autocomplete listbox), `prefers-reduced-motion`,
  contrast checked in both UiKit themes; axe in Playwright. Chrome Modern Web Guidance (house rule) for dialogs,
  `popover`, `:user-valid`, container queries.
- 7 locales (`principal.locale`, else the request locale); all strings under `chat.guest.*`.

## Members' side

- The channel header shows *This channel has guests* (`chat.guest.channel_has_guests`) while it has an active guest; the
  members panel lists guests in their own section with the *Guest* badge and no actions (host admin screens own
  invite / revoke / remove, through the facade).
- Guest messages carry the badge everywhere they appear (timeline, threads, search hits, forwarded snippets, pins,
  notifications, push, members' digest). `from:` search does not target guests.
- System lines (Q-G-16): `chat.guest.joined` ("Luis (Acme) joined as a guest") and `chat.guest.left` ("Luis (Acme) is no
  longer in the channel") — no actor name, for removals, leaves and erasures alike. Guests see lines after their
  floor (including their own join line).
- Members' read receipts, "seen by" and message info never list guests; presence and typing never include guests.
- Guest messages reach members like any message: realtime, unread, push, the members' digest, mentions inbox (when a
  guest mentions them). `ChatMessageSentEvent` / `ChatThreadReplyEvent` are **not** dispatched for guest posts (host
  listeners assume a person or system author); hosts listen to `ChatGuestMessagePostedEvent` instead. `ChatMentionEvent`
  is dispatched for members a guest mentions, with a new additive getter `guestAuthorUuid(): ?string`.

## Moderation and removal

- **Delete a guest's message**: `ChatVoter::MODERATE` holders (support agents who can view, spec 010 scope moderators)
  as today, plus **channel admins** of that channel for guest-authored messages only (new message attribute
  `nowo_chat.message.moderate_guest`; Q-G-15). Shown as "Removed by a moderator", `deletedReason: moderator`; existing
  `ChatMessageDeletedEvent`.
- **Remove a guest**: `ChatGuestParticipantsInterface::removeGuestFromConversation()` (admin / moderator, or host system
  action). In one unit: `removed_at`, `removed_reason`, `removed_by`, `version + 1`, the system line. After commit:
  `ChatGuestRemovedEvent`, the realtime `guest_access_revoked` hint to the guest topic (conversation uuid only), and a
  `channel` hint to members (header and members panel refresh).
- **Access is lost on the next request**: the guest's next call finds no active row in the intersection
  ([Principal resolution](#guest-principal-resolution)) and answers 404; nothing is cached across requests.
- **Realtime revocation**: publishes for a conversation go only to guests with an active row, re-read at publish time
  (`ChatGuestRecipients::of()`), so the removed guest stops receiving that conversation's events at once even though
  their subscriber token is still valid for their own topic ([Realtime](#realtime)). The dock drops the channel on the
  hint and shows "You no longer have access to this channel" (Q-G-8).
- **Channel archived for everyone** (Q-G-7): guests lose access while archived (404, `conversation_closed` hint), rows
  stay; unarchive gives access back with the same floor. Public ↔ private changes nothing for guests. A purged
  conversation cascades its participant rows (`removed_reason` is not needed then).
- The guest's own messages stay after removal (author name kept, *Guest* badge) until a moderator deletes them or the
  guest is erased.

## Realtime

- **One private topic per guest**: `ChatTopics::forGuest($guestUuid)` = `/nowo-chat/guests/<guestUuid>` (Q-G-17).
  The host application asked for per-conversation topics; with a hub such as Mercure a JWT cannot be revoked before it expires, so a
  per-conversation grant would keep streaming a channel to a removed guest until expiry. With one topic per guest and
  the recipients decided by the server on every publish (the 2.18 model for users), removal stops delivery at once and
  the token needs no reissue when the guest joins a channel.
- **Token**: `GET /api/realtime` on the guest surface returns `{hubUrl, token, expiresAt}` minted through the configured
  `ChatRealtimeTransportInterface::subscriberToken([forGuest(uuid)], min(now + guests.realtime_token_ttl,
  principal.expiresAt))` (default 600 s); a host with its own transport mints it there, so the token is always the
  host's. The dock refreshes it before expiry with the existing backoff in `realtime.ts`; a refresh after removal
  from every channel or after the session ended answers 404 and the dock stops.
- **Events to guests**: `message` / `message_updated` / `message_deleted` (guest-shaped payload, floor rule),
  `thread_reply`, `guest_unread`, `guest_access_revoked`, `conversation_closed`, `conversation_reopened`. Never:
  `typing`, `presence`, `status`, `read` (receipts), `reaction` details (counts arrive with `message_updated`),
  `pins`, `links`, `saved`, `preferences`, `attachment`.
- `ChatNotifier` builds guest payloads with `ChatGuestPresenter` per publish (one payload per conversation, the same for
  every guest of it: nothing in it is guest-specific except `mine`, which the dock computes from its own uuid).
- No push, no Web Push, no desktop notification for guests (`ChatPushSenderInterface` is never called for a guest).

## Unread for the host digest

```php
interface ChatGuestUnreadInterface
{
    /** Unread per active conversation of one guest (no text). */
    public function unreadFor(string $guestUuid): array;                        // list<ChatGuestUnreadView>

    /** The same for up to 500 guests at once (digest job), one query per kind; unknown or erased uuids are left out. */
    public function unreadForMany(array $guestUuids): array;                    // array<string, list<ChatGuestUnreadView>>
}
```

`ChatGuestUnreadView {conversationUuid, channelUuid, channelName, unread, mentions, authors: list<string>, newestAt}`:
`unread` from the guest unread SQL above, `mentions` = unread messages carrying the guest's token, `authors` = up to 5
distinct display names of the unread messages' authors (members and other guests, newest first), `newestAt` = time of
the newest unread message. **Never message text** (Q-G-13). Archived or importing channels are left out. Cheap: two
grouped queries per call (counts, authors via a window over the newest 200 unread ids per conversation).

## Events

All dispatched after commit, ids and enums only (no names, no texts, no e-mail):

- `ChatGuestJoinedEvent {guestUuid, conversationUuid, channelUuid, scopeKey, invitedByRef|null, rejoined: bool}`
- `ChatGuestRemovedEvent {guestUuid, conversationUuid, channelUuid, scopeKey, actorRef|null, actorCapacity:
  admin|moderator|guest|system, reason: removed|left|erased|channel_gone}`
- `ChatGuestMessagePostedEvent {guestUuid, conversationUuid, messageUuid, threadRootUuid|null, scopeKey}`
- `ChatGuestMessageChangedEvent {guestUuid, conversationUuid, messageUuid, action: edited|deleted}`
- 2.21 `ChatGuestErasedEvent` (reused).

Spec 010's `ChatChannelChangedEvent` gains the changes `guest_joined` / `guest_removed` (additive enum cases) so the host application's
`chat.channel_changed` audit rows cover guests without a second listener.

## Privacy (GDPR)

- **`ChatPersonalData::exportGuest($guestUuid)`** (2.21) adds `participations`: per row `conversationUuid`, channel name,
  `joinedAt`, `removedAt`, `removedReason`, `lastReadAt`; and the messages the guest posted (text, time, channel name,
  edits), next to the imported ones.
- **`eraseGuest($guestUuid)`** (2.21) additionally: removes every participation (`removeGuestEverywhere(reason: Erased)`,
  realtime revocation), deletes `nowo_chat_guest_participant` and `nowo_chat_guest_thread_read` rows, tombstones posted
  messages and their revisions like imported ones, rewrites guest mention tokens to `@…`; the author shows *Former
  guest*. The host erases its own rows (e-mail, sessions, invitations) and looks the guest up by e-mail on its side,
  then calls `eraseGuest(uuid)`.
- **Purge**: conversation deletion cascades participant rows; `nowo:chat:purge` also deletes removed participation rows
  older than `guests.removed_retention_days` (default 90). The 2.21 rule "guest rows left without messages are deleted"
  is amended: a guest row is deleted only when it has **no messages and no participation row** (an invited guest who has
  not posted yet must survive the purge).
- Retention of guest messages follows the channel's `retention_days` like any message.
- No e-mail, IP or session data is stored by ChatKit for guests. Threat and data notes go to `docs/SECURITY.md` and
  `docs/USAGE.md` ("Guest participants").

## Worker mode and concurrency

REQ-RUNTIME-003 and [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md):

- **Worker mode** (kernel reset false): no guest, principal, participation, handle or policy answer is kept in a service
  between requests. The resolved principal and the allowed-conversation set live in `ChatGuestRequestMemo`, keyed by the
  main request and implementing `ResetInterface` (as `ChatChannelRequestMemo`); `ChatGuestRequestState` is a request
  attribute. The handle key is a container parameter (immutable). Rate limiters use the cache pool. Igor runs on the new
  services; a worker test serves guest A, member B and guest C requests on one kernel and checks no answer leaks.
- **Write units**: one `ChatKitWrites::runRecovering()` unit per action; side effects (realtime, events, system-line
  publish) after commit. Lost savepoint: roll back to the entry level, close the connection if that rollback fails,
  rethrow the original exception.
- **Lock order** (extends spec 010): `nowo_chat_channel` row (`ChatKitRowLock`) → `nowo_chat_conversation` row
  (`lockActivity()`) → `nowo_chat_guest_participant` row(s) sorted by id. The guest author row is locked only on its own
  (erasure step 1, rename), never while holding the others.
  - **Join / rejoin**: channel → conversation → participant upsert. The unique `(conversation_id, guest_author_id)` is the
    last line: a duplicate-key error rolls the unit back and the facade retries once (the retry finds the row and
    returns it, `joined: false`); a second failure throws `conflict`. Archived / importing state, `max_per_conversation`
    (count of active rows) and `max_conversations_per_guest` are read **under** the locks.
  - **Remove**: channel → conversation → participant row; already removed → `false` (idempotent).
  - **Join vs remove**: serialised by the same locks; whichever commits last wins and its event is the last one.
  - **Post / edit / delete vs remove**: the guest write takes the conversation lock and re-reads the participation
    (`removed_at IS NULL`) and the archived flag under it; removal takes the channel then the conversation lock. Either
    the post commits first (it stays; a moderator may delete it) or it is refused with 404. Covered by a two-process
    test.
  - **Post vs archive**: as spec 010 (archive locks channel then conversation).
  - **Mention of a guest vs remove**: the member's send checks the guest's participation under the conversation lock it
    already holds, so a removed guest is never granted a mention.
  - **Erasure**: (1) a short unit locks only the guest author row and sets `erased_at` (from then on `join`, `resolve`
    and posts refuse); (2) per conversation: conversation lock → delete participation rows → tombstone the guest's
    messages in `ERASE_BATCH` batches; (3) a final pass re-checks for rows with `guest_author_id` created after step 2
    started and repeats (2) for them. No unit holds the guest row and a conversation lock together, so no cycle with
    join or post.
  - **Read cursors**: monotonic `UPDATE … WHERE COALESCE(last_read_message_id, 0) < :id`, no lock beyond the row.
- **Idempotency**: `join()` (natural key), `removeGuestFromConversation()` (state), `post()` (`Idempotency-Key`, scoped
  `guest:<uuid>`), `markRead()` (monotonic). `upsertInvited()` relies on the 2.21 unique key with the same
  retry-once rule.
- **Conflicts**: lock waits / deadlocks answer 409 `CONFLICT_001` + `Retry-After` on the surface,
  `ChatGuestException(conflict)` on the facades.
- **Tests**: two worker processes × MySQL 8 / MariaDB 11 / PostgreSQL 16: join raced by two calls (one row), join vs
  remove, post vs remove, post vs archive, mention-of-guest vs remove, erasure vs post, rejoin vs remove.

## Limits

| Limit | Default | Max | Over the limit |
|-------|---------|-----|----------------|
| `guests.max_per_conversation` (active guests) | 50 | 500 | `guest_limit_reached` (Q-G-6) |
| `guests.max_conversations_per_guest` (active) | 50 | 200 | `guest_conversations_limit_reached` |
| Principal `conversationUuids` | 200 | — | principal ignored (404), logged |
| `guests.limits.posts_per_minute` (per guest) | 20 | — | 429 (Q-G-5) |
| `guests.limits.posts_per_day` (per guest) | 500 | — | 429 |
| `guests.limits.actions_per_minute` (edit, delete, read cursors, leave) | 60 | — | 429 |
| `guests.limits.reads_per_minute` | 120 | — | 429 |
| `guests.limits.mention_lookups_per_minute` | 30 | — | 429 |
| Body | `MAX_LENGTH` 4000 | — | `too_long` (422) |
| Mentions per message | `MAX_MENTIONS` 20 | — | extra tokens plain text |
| Mention candidates per call | 10 | 20 | cut |
| Page size (timeline / thread) | 50 | 100 | cut |
| `guests.realtime_token_ttl` | 600 s | 3600 s | capped by `principal.expiresAt` |
| `unreadForMany()` guests per call | 500 | — | `ChatGuestException(chunk_too_large)` |

The host's plan limit (the host application: active guests per organisation) is separate and checked by the host before `join()`.
Query budget: the guest timeline page and conversation list stay within 8 queries for 50 messages and 25 channels
(test).

## Configuration

Per profile (REQ-CFG-001):

```yaml
guests:
    enabled: false                 # env only (never a runtime setting); needs channels.enabled: true; build fails otherwise
    principal: null                # service id of ChatGuestPrincipalInterface (required when enabled)
    layout_template: null          # UiKit layout of the guest page (null: nowo_ui_kit.layouts.blank)
    max_per_conversation: 50
    max_conversations_per_guest: 50
    realtime_token_ttl: 600
    poll_seconds: 30               # polling when no realtime transport
    removed_retention_days: 90
    limits:
        posts_per_minute: 20
        posts_per_day: 500
        actions_per_minute: 60
        reads_per_minute: 120
        mention_lookups_per_minute: 30
```

`guests.enabled` accepts a literal or `%env(bool:…)%` and is deliberately **not** offered to the runtime settings
contract (`RUNTIME_SOURCES`): turning guests on is a deployment decision, not an admin toggle; the host's own
per-organisation switch (the host application) works through the principal and `join()`.

## Database migrations

2.22.0 adds two tables; no existing column or index changes (the 2.21 `guest_author_id` column and index are reused).
ChatKit ships no Doctrine migration class (house rule): UPGRADING "To 2.22.0" will give the `doctrine:migrations:diff`
path and this expected DDL. `UserReferenceListener` / `StringReferenceSchemaGuard` cover `added_by_*` / `removed_by_*` in
both user-reference modes; `TablePrefixListener` applies the prefix.

MySQL 8 / MariaDB 11 (table prefix omitted; user reference shown in `relation` mode):

```sql
CREATE TABLE nowo_chat_guest_participant (
  id INT AUTO_INCREMENT NOT NULL,
  conversation_id INT NOT NULL,
  guest_author_id INT NOT NULL,
  joined_at DATETIME NOT NULL,
  floor_message_id INT DEFAULT 0 NOT NULL,
  last_read_message_id INT DEFAULT NULL,
  removed_at DATETIME DEFAULT NULL,
  removed_reason VARCHAR(16) DEFAULT NULL,
  added_by_id INT DEFAULT NULL,
  removed_by_id INT DEFAULT NULL,
  version INT DEFAULT 1 NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE INDEX uniq_nowo_chat_guest_participant (conversation_id, guest_author_id),
  INDEX idx_nowo_chat_guest_participant_guest (guest_author_id, removed_at),
  PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_guest_participant
  ADD CONSTRAINT fk_nowo_chat_guest_participant_conversation
    FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_nowo_chat_guest_participant_guest
    FOREIGN KEY (guest_author_id) REFERENCES nowo_chat_guest_author (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_nowo_chat_guest_participant_added_by
    FOREIGN KEY (added_by_id) REFERENCES user (id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_nowo_chat_guest_participant_removed_by
    FOREIGN KEY (removed_by_id) REFERENCES user (id) ON DELETE SET NULL;

CREATE TABLE nowo_chat_guest_thread_read (
  id INT AUTO_INCREMENT NOT NULL,
  participant_id INT NOT NULL,
  root_message_id INT NOT NULL,
  last_read_reply_id INT DEFAULT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE INDEX uniq_nowo_chat_guest_thread_read (participant_id, root_message_id),
  INDEX idx_nowo_chat_guest_thread_read_root (root_message_id),
  PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_guest_thread_read
  ADD CONSTRAINT fk_nowo_chat_guest_thread_read_participant
    FOREIGN KEY (participant_id) REFERENCES nowo_chat_guest_participant (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_nowo_chat_guest_thread_read_root
    FOREIGN KEY (root_message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
```

PostgreSQL 16: the same with `SERIAL`, `TIMESTAMP(0) WITHOUT TIME ZONE` (`DATETIME_IMMUTABLE` comments as Doctrine emits
them), FKs inline or as `ALTER TABLE … ADD CONSTRAINT`, and the indexes as `CREATE [UNIQUE] INDEX` statements. Both
tables are new and empty, so no `CONCURRENTLY` / `NOT VALID` step is needed. In `doctrine.user_reference: id` mode
`added_by_id` / `removed_by_id` are `VARCHAR(…)` without FK (house rule).

Notes:

- `idx_nowo_chat_guest_participant_guest (guest_author_id, removed_at)` serves "my channels" for a guest, the
  intersection query and erasure; the unique key's prefix serves "active guests of a conversation" (count for
  `max_per_conversation`, members panel, recipients).
- Hosts that never enable `guests` still get the empty tables (one schema for every profile); `doctrine:schema:validate`
  stays clean.

## Security

- **Deny by default, 404 everywhere**: three layers keep guests off user paths
  ([above](#keeping-guests-off-every-user-path)); every guest-surface denial is indistinguishable from "unknown".
- **Both sides must agree** on access (principal ∩ ChatKit rows); removal, archive, erasure and the host's revocation
  each end access on the next request without cache.
- **Scope isolation**: the guest row, the channel and the principal must carry the same `scope_key`, byte for byte.
- **Floor by id**: no clock or `created_at` can expose history before the join; replies under older roots stay hidden.
- **Content**: members' sanitiser and caps; no attachments, secrets, commands, buzz, reactions, unfurls or
  `@channel` from guests; references, cards, slots and files of members render as placeholders; no member public id,
  avatar URL, presence or receipt reaches a guest (opaque per-conversation handles).
- **Impersonation**: a guest name can look like a member's; the *Guest* badge is always shown and never removable by
  the guest; no avatar image; the look-alike check is the host's at invite (the host application) — ChatKit refuses control / bidi /
  format characters as in 2.21.
- **CSRF / origin**: separate CSRF id, same-origin check on writes, `SameSite=Strict` cookie on the host side.
- **Resource limits**: per-guest budgets, page caps, principal list cap, `unreadForMany()` cap.
- Threat notes for `docs/SECURITY.md`: user-route reachability with a guest session, principal over-grant by the host,
  history leak through threads / pins / receipts, realtime after removal, mention abuse (guest ↔ member), handle
  replay across conversations, impersonation by display name, ambiguous principals, CSP on the guest page.

## Tests plan

- **Unit**: `ChatGuestPrincipal` validation; `ChatGuestVoter` table (every attribute × own / foreign / before floor /
  after floor / removed / archived / importing / erased / other scope / DM / group / ticket); floor rule for replies;
  handle derivation (per conversation, not reversible, not valid elsewhere); `GUEST_TOKEN` vs `TOKEN` (no cross-match);
  `ChatGuestPresenter` field allow-list (a snapshot of every key it may emit); 422 codes per refused content.
- **Integration (MySQL 8, MariaDB 11, PostgreSQL 16, SQLite; both user-reference modes)**: `upsertInvited` /
  `rename`; join / rejoin / remove / leave / `removeGuestEverywhere`; channels-only and scope rules; caps; the guest
  unread SQL (floor, cursor, own messages, deleted, threads, import floor); members' unread unchanged with guest
  messages; `unreadForMany()` (authors, mentions, no text); purge rules (removed rows after 90 days, invited guest
  without messages kept); export / erase with participations, mention rewrite, *Former guest*.
- **Security matrix** (functional, both firewalls layouts: host-like split firewalls and a single firewall):
  - every route of the router whose name starts with `nowo_chat_` and **not** `nowo_chat_guest_` (web API, page,
    search, sidebar, files, attachments, cards, links, unfurls, client API v1 `nowo_chat_api_v1_*`), each method, with a
    request where the guest principal resolves and no user → **404**; the same with a user token **and** a guest
    principal → **404**; a route list snapshot makes a new route fail the test until it is classified;
  - every `nowo_chat_guest_*` route with a user token and no guest → 404; with a guest and a conversation not in the
    intersection (not invited, removed, archived, importing, other scope, DM, group, ticket, unknown uuid) → 404; with a
    message before the floor, a reply under an older root, someone else's message (edit / delete) → 404; with a body
    carrying attachments, `/secret`, a secret-slot token, `/buzz`, another slash command → **422**; outside the edit
    window → 422 `edit_window_closed`; without CSRF or cross-origin → 403; over budget → 429;
  - forged member actions on a guest (DM open, member add, reaction user, mention outside the channel, profile) → 404 /
    plain text, on web, client API and facades;
  - `ChatVoter` / `ChatChannelVoter` with a guest request state and a `ChatUserInterface` token → denied;
  - realtime: the subscriber token grants only `/nowo-chat/guests/<uuid>`; after removal no event of that conversation
    reaches the guest topic; payloads to guests contain no member public id, avatar URL, receipt or presence key.
- **Concurrency** (two processes × three databases): the races listed in
  [Worker mode and concurrency](#worker-mode-and-concurrency).
- **Worker mode**: one kernel serving interleaved guest and member requests (no principal, memo or limiter state leaks),
  Igor clean, memory flat over 1000 requests.
- **Rendering**: Twig and Vitest for the guest dock (list, timeline marker, composer, mentions, thread, own edit /
  delete, revoked state) and for members (badge, header note, members panel guests section, guest mention); Playwright
  at 390 px and desktop; axe; seven locales; CSP test page with `script-src 'nonce-…'` and no `unsafe-inline` reports no
  violation.
- **Client API**: OpenAPI parity for `author.kind: guest`, `author.guest`, `badges[guest]`, `channel.guests`,
  `members.guests`; old fields unchanged.
- **No regression**: with `guests.enabled: false` the 2.21 suite passes unchanged and the exclusion listener makes no
  port call.

## Delivery plan

ETAs from 2026-12-15, assuming the Q-G answers by 2026-12-19, 2.21.0 on ~2026-12-30 and 2.21.1 on ~2027-01-08.

| Phase | Version | Content | ETA |
|-------|---------|---------|-----|
| 0 | — | This spec, owner answers, the host application review of the names | 2026-12-19 |
| 1 | 2.22.0 (core) | Tables, `upsertInvited` / `rename`, participants facade, principal port, `ChatGuestAccess` intersection, exclusion listener, voter guards, `ChatGuestVoter`, floor queries, guest messages facade (post / edit / delete / read / leave / threads / mentions / handles), moderation, events, purge / GDPR, concurrency + worker tests, security matrix | 2027-01-15 |
| 2 | 2.22.0 (surface, payloads) | Guest routes and dock (Twig + `guest-dock.ts`), realtime topic and token, `ChatGuestUnreadInterface`, members' side (badge, header, members panel, mention autocomplete), client API fields + OpenAPI, docs (USAGE "Guest participants", CONFIGURATION, SECURITY, CONCURRENCY, API, UPGRADING "To 2.22.0" with the DDL), house audit | 2027-01-22 |
| — | The host application | Spec 286 blocks B–I on 2.22 | from 2027-01-22 |

Spec 010's part C (named threads) moves from 2.22 to 2.23, part D to 2.24 and part B to 2.25 (Q-G-1).

## Success criteria

- **SC-001**: with a guest principal, every non-guest ChatKit route answers 404 (security matrix green, route snapshot
  complete), and every guest route answers 404 for anything outside the guest's active, in-scope, unarchived channels or
  before the floor.
- **SC-002**: a removed, erased or archived-out guest is refused on the very next request and receives no realtime
  event of that conversation after the removal commits (two-process test).
- **SC-003**: no guest payload carries a member public id, avatar URL, presence, receipt, reference card, file link or
  message text older than the floor; no guest-posted message triggers an unfurl, attachment, push to the guest or
  `ChatMessageSentEvent`.
- **SC-004**: join / remove / post races leave exactly one participation row and a consistent state on MySQL, MariaDB
  and PostgreSQL; worker-mode test clean.
- **SC-005**: hosts with `guests.enabled: false` pass the 2.21 suite unchanged; coverage at the gate, PHPStan max, CS,
  Igor clean, 100% of `BUNDLES_FULL_SPECS_DETAILS.md` REQs, seven locales, axe clean, CSP test clean.

## Out of scope

Files from or to guests, reactions by guests, DMs and groups with guests, search for guests, `from:` search on guests,
cross-organisation channels, guests in host-owned channels, guest → account linking (Q-I-16 covers imported guests),
guest-to-guest linking, the desktop client / client API / MCP for guests, push or Web Push for guests, the invitation, code,
session, e-mails, plan limit and admin screens (the host application).

## Owner questions

Each with the recommended answer (**R**).

- **Q-G-1 — Release slot.** **R:** 2.22.0 (~2027-01-22), right after 2.21.1; spec 010's part C moves to 2.23, D to
  2.24 and B to 2.25. Why: the host application blocks B–I wait on it; it builds directly on the 2.21 guest-author table, `author.kind`
  and the read-floor queries, so doing it while that code is fresh is cheaper and safer; it changes no existing table;
  and shipping it before part B (groups) lets B's tests pin "no guests in groups" from day one instead of retrofitting.
  Alternative: after B (2.25), if the host application can wait about six weeks more.
- **Q-G-2 — Guest edit and delete window.** **R:** the members' window (`EDIT_WINDOW_SECONDS` = 900 s), own messages
  only, edit history kept like members'; no separate setting.
- **Q-G-3 — Read receipts.** **R:** guests never see members' read receipts, "seen by" or message info, and members
  never see guests' read state (guests are left out of receipts both ways).
- **Q-G-4 — Presence and typing.** **R:** none in either direction: members do not see a guest's presence or typing,
  guests do not see members' presence, status or typing.
- **Q-G-5 — Guest posting rate limits.** **R:** per guest 20 posts / minute and 500 / day (the host application's owner numbers), 60
  other actions / minute, 120 reads / minute, 30 mention lookups / minute; all configurable per profile; 429 with
  `Retry-After`.
- **Q-G-6 — Max guests per channel.** **R:** 50 active guests per conversation by default (configurable up to 500), and
  50 active channels per guest; the host's plan limit (the host application: active guests per organisation) is checked separately by
  the host.
- **Q-G-7 — Channel archived, or made private / public.** **R:** while archived for everyone, guests lose access (404,
  the channel leaves their list); their rows stay and unarchiving restores access with the same floor. Public ↔ private
  changes nothing for guests (they were invited explicitly). The host application may still end a session whose last channel was
  archived.
- **Q-G-8 — What a removed guest sees.** **R:** the channel leaves their list at once (realtime hint) with the neutral
  notice "You no longer have access to this channel"; any request there answers 404; their past messages stay in the
  channel with their name and the *Guest* badge until a moderator deletes them or the guest is erased.
- **Q-G-9 — Rejoining after a removal.** **R:** a new invitation rejoins with a new floor (now): the guest does not see
  anything posted before the new join, including what was said while they were out.
- **Q-G-10 — Members mentioning a guest.** **R:** allowed only in a conversation where the guest is an active
  participant (autocomplete offers them only there; a pasted token elsewhere stays plain text); no mention row and no
  push; it counts as a mention in the guest's unread view (the host digest may say "mentioned you").
- **Q-G-11 — Guests mentioning members.** **R:** allowed for the members of that channel through opaque
  per-conversation handles (the guest never learns public ids); the mentioned member gets the normal mention (inbox,
  push, `ChatMentionEvent`); `@channel` / `@here` are never granted to a guest.
- **Q-G-12 — What a guest sees of members.** **R:** display name and initials only — no avatar image, no public id, no
  badges other than *Bot* / *Guest*, no profile; the mention autocomplete lists the channel's members (person and group
  rules, reachable) by name, at most 10 per lookup.
- **Q-G-13 — Digest content.** **R:** `ChatGuestUnreadInterface` gives per channel the name, unread count, mention count,
  up to 5 author names and the newest time — never message text (the host application's owner answer); no ChatKit e-mail, the host
  sends the digest.
- **Q-G-14 — Members' content a guest cannot use.** **R:** attachments show "File not available" (no link), reference
  cards / bot cards / secret and card slots show neutral placeholders, reactions show emoji counts without names, pins
  panel absent, link previews already stored on members' messages are shown as stored (no fetch for the guest).
- **Q-G-15 — Who moderates guests.** **R:** channel admins of that channel (spec 010 role) and scope moderators may
  delete a guest's message and remove a guest; support agents keep today's `MODERATE` on everything they can view.
  Channel admins gain nothing over members' messages.
- **Q-G-16 — System lines for guests.** **R:** "Luis (Acme) joined as a guest" on join and "Luis (Acme) is no longer in
  the channel" on removal, leave or erasure, never naming who removed them (as spec 010 Q-A-6); no line on rejoin after
  a removal other than the join line.
- **Q-G-17 — Realtime topic shape.** **R:** one private topic per guest (`/nowo-chat/guests/<guestUuid>`), recipients
  decided by the server on every publish, token minted through the host's transport and capped at 10 minutes and the
  session expiry — instead of the host application's per-conversation topics, because a hub JWT cannot be revoked before it expires,
  and per-guest delivery makes removal immediate.
- **Q-G-18 — Turning guests on.** **R:** `guests.enabled` per profile, default false, env only (not a runtime setting);
  it needs `channels.enabled: true` and a `guests.principal` service, or the container build fails. The host's
  per-organisation switch lives in the host (principal + `join()`).
