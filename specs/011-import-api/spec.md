# Feature specification: Import API (import of another chat's history) — 2.25

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented for 2.25.0 (unreleased; draft PR #186). The owner accepted Q-I-1..Q-I-20 as recommended
(2026-12-15); see [`tasks.md`](tasks.md) for what shipped and the audit follow-ups.
**Request**: a host request, 2026-12-15: "ChatKit import API for the OtherChat import" (the host's spec 263, block A).
**Owner priority (2026-12-15)**: top priority; the host's OtherChat import (spec 263 block A) waits for it. Planned as
**2.21.0, around 2026-12-30** (shipped as 2.25.0), ahead of part C (named threads) of spec 010's plan, which moves one release later.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md)
**Depends on**: [spec 010](../010-chatkit-owned-channels/spec.md) (ChatKit-owned channels, 2.19.0: `nowo_chat_channel`,
`nowo_chat_channel_rule`, `ChatChannelPolicyInterface`, `ChatGroupSourceInterface`, `ChatChannelChangedEvent`). Every
imported channel is a ChatKit-owned channel; host-owned channels (`ChatChannelSourceInterface`) are never import
targets.

## Table of contents

- [Summary](#summary)
- [Today's model (2.18 + spec 010)](#todays-model-218--spec-010)
- [User scenarios](#user-scenarios)
- [The facade: `ChatImportInterface`](#the-facade-chatimportinterface)
- [Channels](#channels)
- [Messages](#messages)
- [Guest authors](#guest-authors)
- [Threads whose parent arrives later](#threads-whose-parent-arrives-later)
- [Reactions](#reactions)
- [Files](#files)
- [Pins](#pins)
- [No side effects](#no-side-effects)
- [Ordering, timestamps and read state](#ordering-timestamps-and-read-state)
- [Edits and deletes after import](#edits-and-deletes-after-import)
- [Seal, system line and audit](#seal-system-line-and-audit)
- [Storage](#storage)
- [Security](#security)
- [Rendering, client API v1, search and MCP](#rendering-client-api-v1-search-and-mcp)
- [Privacy (GDPR)](#privacy-gdpr)
- [Worker mode and concurrency](#worker-mode-and-concurrency)
- [Limits and memory](#limits-and-memory)
- [Database migrations](#database-migrations)
- [Tests plan](#tests-plan)
- [Delivery plan](#delivery-plan)
- [Success criteria](#success-criteria)
- [Out of scope](#out-of-scope)
- [Owner questions](#owner-questions)

## Summary

ChatKit gains a host-side, framework-free import facade, `ChatImportInterface`. It has no HTTP route; the host calls it
from its own job (the host: a Messenger handler that streams an OtherChat export). The facade creates or reuses ChatKit-owned
channels by an external key (`other_chat:<team>:<channel>`) and appends history to them in chunks: messages with their
original author (a mapped host user, or a **guest author** that has no account), original timestamp, edit time, thread
parent, reactions, files and pins. Every upsert is idempotent by external id, so a crashed import resumes where it
stopped. Importing has no side effect: no notification, push, unread bump, realtime event or host webhook event, and
every member starts with the imported history already read. When a channel is done the host **seals** it: ChatKit posts
the line "Imported from Other chat on …", makes the channel visible and dispatches one audit event that carries counts only.

Everything is off until a profile sets `import.enabled: true` (which needs `channels.enabled: true` from spec 010).

## Today's model (2.18 + spec 010)

Read from the code at 2.18.0 and the merged spec 010:

- **Timeline order is the row id**, never the timestamp: `ChatMessageRepository` pages with `m.id < :before` /
  `m.id > :after` and orders by `m.id`. `created_at` is only displayed, filtered on (search `after` / `before`) and used
  for retention (`purgeOlderThan()` deletes `created_at < cutoff`; search hides messages older than the cutoff).
- **Unread** = messages of the conversation with `id > COALESCE(participant.last_read_message_id, 0)`, top level, not
  deleted, not written by the reader; `author_id IS NULL` (deleted users, system lines) counts as unread. **A person
  without a participant row counts every message as unread.** Threads keep their own cursor
  (`nowo_chat_thread_read.last_read_reply_id`).
- `nowo_chat_message.author_id` is the only author column (user reference, `SET NULL` on account deletion). Bot cards
  (2.16) have no author and keep their identity in `meta.bot`; the client API marks them `author.bot: true`.
- `nowo_chat_reaction` needs a user (`user_id NOT NULL`, unique `(message_id, user_id, emoji)`).
- Pins are `pinned_at` / `pinned_by` on the message, capped by `max_pins` (default 20); pinning posts a `pin` line.
- Edit and delete-own are allowed only inside `ChatMessage::EDIT_WINDOW_SECONDS` (900 s) from `created_at`.
- Attachments: bytes go through `ChatAttachmentStorageInterface::put()` (StorageKit adapter), the row is written after
  the bytes, then the scan pipeline (`state` pending → clean / blocked) runs; `attachments.max_per_message` = 10.
- Sending dispatches `ChatMessageSentEvent` / `ChatThreadReplyEvent` / `ChatMentionEvent` (the host's webhooks and audit
  listen to them), realtime `message` events, push, digest candidates and mention rows.
- Erasure (`ChatPersonalData::erase()`) turns a user's messages into author-less, text-less tombstones and rewrites
  their `@[name](publicId)` mentions everywhere (rows and bodies).

## User scenarios

- **US-01 (P1)**: an organisation admin in the host imports an OtherChat export with 40 public and 6 private channels; each
  becomes a ChatKit-owned channel in the organisation's scope with its name, topic, visibility and members.
- **US-02 (P1)**: OtherChat people who already have a the host account (mapped by e-mail, host side) appear as themselves; OtherChat
  people without one appear as **guest authors** ("María (Other chat)", an "Imported" mark, no profile, no DM).
- **US-03 (P1)**: the import worker is killed after 30 000 of 120 000 messages; the host re-runs the job and ChatKit
  skips what it already holds: no duplicate message, reaction, file or pin.
- **US-04 (P1)**: during and after the import nobody gets a notification, push, e-mail digest, unread badge or webhook
  call; after the seal the channels show up in the dock with everything read.
- **US-05 (P1)**: a thread reply whose parent is in a later chunk (or missing from the export) still lands in a thread.
- **US-06 (P1)**: a mapped person opens an imported channel, reacts, replies in an old thread and pins a message: it
  works like any channel; they cannot edit imported messages.
- **US-07 (P1)**: an OtherChat former colleague asks for erasure; the admin erases their guest author: name and texts go,
  thread structure stays.
- **US-08 (P2)**: a guest author later joins the host; the admin links the guest to the new account and the old messages
  show under the person's name (2.21.1, Q-I-16).

## The facade: `ChatImportInterface`

Framework-free (REQ-ARCH-001 rules 1 and 3), no HTTP, no MCP tool (Q-I-18). Every method takes plain values and
returns views; refusals throw `ChatImportException` with a stable `code` (list in [Errors](#errors)).

```php
interface ChatImportInterface
{
    /** Starts a run, or returns the open run with the same (scopeKey, source, runKey): the resume handle. */
    public function begin(ChatImportStart $start): ChatImportRunView;

    /** Creates or reuses the owned channel of an external key; updates name, topic, visibility and person rules. */
    public function upsertChannel(string $runUuid, ChatImportChannel $channel): ChatImportChannelView;

    /** Creates or updates guest authors (display name only) by external id; returns externalId => guest uuid. */
    public function upsertGuests(string $runUuid, array $guests): array;                  // list<ChatImportGuest>

    /** Appends one chunk of messages (replies, reactions, files, pins included) to a channel; idempotent. */
    public function importMessages(string $runUuid, string $channelKey, array $messages): ChatImportChunkView; // list<ChatImportMessage>

    /** Closes the channel's import: placeholders, thread counters, pins, read floor, system line, audit; visible. */
    public function sealChannel(string $runUuid, string $channelKey): ChatImportChannelView;

    /** Ends the run (every channel sealed or discarded) and dispatches the run audit event. */
    public function finish(string $runUuid): ChatImportReport;

    /** Resume point and counts: per channel the last external id stored and the state. */
    public function status(string $runUuid): ChatImportReport;

    /** Drops what an unsealed channel of the run imported (channel, messages, files, mappings). */
    public function discardChannel(string $runUuid, string $channelKey): void;
}
```

Value objects (all `final readonly`, validated in their constructors):

- `ChatImportStart {scopeKey, source, runKey, actor: ?ChatUserInterface, label?}` — `source` matches `[a-z][a-z0-9_]{1,31}`
  (`other_chat`); `runKey` is the host's resume key (the host: its import job uuid), `ChatChannelKey` format rule; `actor` is
  the host admin (null for a console job, audited as `system`).
- `ChatImportChannel {externalKey, name, topic?, visibility, members: list<ChatImportMember>, createdBy?: ChatUserInterface,
  createdAt?, archived: bool}` — `externalKey` follows the `ChatChannelKey` rule (`other_chat:T024BE7LD:C024BE91L`);
  `ChatImportMember {user: ChatUserInterface, role: admin|member}` (person rules only; Q-I-6).
- `ChatImportGuest {externalId, displayName}` (`other_chat:T024BE7LD:U0G9QF9C6`).
- `ChatImportMessage {externalId, author: ChatImportAuthor, body, createdAt, editedAt?, threadParentExternalId?,
  reactions: list<ChatImportReaction>, files: list<ChatImportFile>, pinned: bool, pinnedBy?: ChatUserInterface,
  mentionable: list<ChatUserInterface>}`.
- `ChatImportAuthor` = `ChatImportAuthor::user(ChatUserInterface)` or `ChatImportAuthor::guest(string $externalId)`
  (the guest must exist through `upsertGuests()` or be passed inline as `guest($externalId, $displayName)`).
- `ChatImportReaction {emoji, users: list<ChatUserInterface>, unmappedCount: int}`.
- `ChatImportFile {externalId, path, name, mediaType?, size}` — `path` is a local file the worker can read (the host
  downloads OtherChat's `url_private` itself; ChatKit makes no outbound HTTP call).

Authorisation: the new required port `ChatImportPolicyInterface::mayImport(?ChatUserInterface $actor, string
$scopeKey, string $source): bool` (asked on `begin()` and on every later call, never memoised). The host maps it to
"organisation admin of the scope or platform manager". The facade does **not** apply send budgets
(`limits.*`) or the channel `canCreate()` plan limit (Q-I-5).

### Errors

`ChatImportException::code`: `import_disabled`, `import_forbidden`, `run_not_found`, `run_finished`, `run_busy` (another
worker holds the lease), `channel_not_found` (key not upserted in this run), `channel_sealed`, `channel_has_native_messages`
(Q-I-4), `invalid_external_id`, `invalid_name` (spec 010 reasons), `name_taken` (after the suffix attempts),
`unknown_guest`, `invalid_body`, `chunk_too_large`, `conflict` (lock wait / deadlock after the retry). Per-item problems
never throw: they are counted and listed in the chunk view (`skipped: [{externalId, reason}]`, at most 100 listed,
reasons in [Limits and memory](#limits-and-memory)).

## Channels

- `upsertChannel()` resolves `externalKey` through the import mapping ([Storage](#storage)) **within the run's scope**.
  Unknown → a new spec 010 channel row + its conversation, `import_state = importing` (hidden, see below). Known → the
  same channel: name, topic, visibility and person rules are brought up to date (rules only added; an existing rule
  keeps its role unless the call says `admin`).
- **Name**: OtherChat names go through spec 010's `ChatChannelName` (normalisation, scripts, skeleton). A look-alike clash in
  the scope gets the numeric suffix of spec 010's import (`general-2`) and is reported (`renamed: true`); a name that
  is refused outright (`invalid_name`) falls back to `other_chat-<channel id>` and is reported.
- **Topic** → the channel description (cut to 250, plain text). OtherChat's `purpose` is ignored unless the host chooses it.
- **Visibility**: OtherChat public → `public`, private → `private`. OtherChat DMs and group DMs are out of scope (they are not
  channels; Q-I-19).
- **Members**: person rules only, every person checked like spec 010's create (`isReachable()`, in the scope); an
  unreachable person is skipped and counted (`membersSkipped`). The creator default of spec 010 does not apply: the run
  actor is **not** added. A channel with no admin gets the run actor as admin only if the host passes it (Q-I-6).
- **Archived**: an OtherChat archived channel is sealed as archived for everyone (spec 010 archive, `archived_by = null`,
  shown as "archived"), still readable by its members.
- **Hidden while importing**: a channel in `import_state = importing` is left out of every listing, search, realtime
  recipient set, explore and client API answer (404), and `SEND` / `REACT` / `PIN` are denied. Only the facade writes
  to it. Sealing sets `import_state = sealed` and it behaves as any owned channel.

## Messages

- One `ChatImportMessage` = one top-level message or thread reply (`threadParentExternalId`). `kind` is `text`.
- **Body**: Markdown (the host converts OtherChat mrkdwn: `*bold*` → `**bold**`, `<url|label>` → `[label](url)`, …). It
  goes through **the same pipeline as `send`**: `ChatMarkdownRenderer` (sanitiser), the reserved-token rules (card and
  secret-slot tokens are neutralised exactly as on send), `ChatMessage::MAX_LENGTH` (4000). Longer bodies are cut at a
  word boundary below 4000 with a trailing "… (shortened on import)" and counted (`truncated`) (Q-I-11).
- **Mentions**: the body may carry `@[name](publicId)` tokens. A token stays a mention only when its user is in the
  message's `mentionable` list (mapped people, checked reachable and in scope); every other token, and every `@channel`
  / `@here`, becomes plain text (`@name`, `@channel` rendered as text, never granted). No mention rows are written, so
  the mentions inbox is not filled with history (Q-I-9). Erasure still finds the tokens (it scans bodies).
- **Timestamps**: `createdAt` is the OtherChat `ts` (UTC, microseconds dropped to the column precision). `editedAt` sets the
  "edited" mark; no revision rows (the history menu shows nothing earlier). Both are refused when in the future (more
  than 5 minutes ahead of the server clock) or before 2000-01-01 (`invalid_timestamp`).
- **Retention**: a message whose `createdAt` is older than the current retention cutoff (`retention_days`, resolved as
  the purge resolves it) is skipped (`retention`) instead of being imported and purged by the next `nowo:chat:purge`
  (Q-I-10).
- **Links**: `ChatMessageLink` rows (the "Links" tab) are written; **no unfurl or link preview is fetched** on import.
- **Imported mark**: `meta.import = {source: "other_chat", at: <import time>}` on every imported row (messages, placeholders,
  the system line). It drives rendering and the API; it is not an index column.

## Guest authors

A **guest author** is a person of the source system who has no host account. It is a new author kind, stored in its own
table (`nowo_chat_guest_author`), never a user row:

- Identity: `uuid` (public id), `scope_key`, `source`, `external_id` (unique per scope and source), `display_name`
  (plain text, 1–80 characters, `ChatChannelKey` control / format / bidi classes refused → replaced by U+FFFD; the
  display adds the source, "María (Other chat)").
- A message has **either** `author_id` (a mapped user) **or** `guest_author_id` (a guest), or neither (system lines,
  bot cards, deleted users). Never both (checked in the entity and by a check in the import path).
- Guests are **inert**: they cannot sign in (no credentials, no `ChatUserInterface`), never appear in
  `ChatDirectoryInterface` lookups, the people picker, mentions, channel members, presence, reactions, read receipts or
  DMs; no voter ever receives a guest as subject. Client actions on a guest author (open profile, message, mention) are
  not offered; a forged call with a guest uuid answers 404 like an unknown user.
- Guests are per scope: the same OtherChat person imported into two organisations is two guests.
- Linking a guest to an account that appears later is Q-I-16 (2.21.1).

## Threads whose parent arrives later

OtherChat exports are chronological, so a parent normally comes before its replies; it can still come later (chunks sent
out of order, a parent in the previous day's file) or never (parent deleted in OtherChat before the export).

**Chosen: one pass with a placeholder root (deferred link), not a two-pass import** (Q-I-7):

- A reply whose parent external id is unknown creates a **placeholder root** in the same chunk: a top-level `text` row
  with an empty body, `meta.import.placeholder = true`, the reply's author and `createdAt` (one second earlier), mapped
  to the parent's external id. The reply is linked to it at once (`thread_root_id`).
- When the parent arrives, the upsert finds the mapping and **fills the placeholder in place** (body, author, timestamps,
  reactions, files, pin), clearing the flag. The row id does not change, so ordering, the thread and any reply cursor stay
  valid.
- At seal, a placeholder still empty renders as "Original message not imported" (thread kept, counted
  `placeholders`). It cannot be edited, reacted to or pinned.

Why not two passes: a two-pass import (all top-level messages first, then replies) needs the whole channel in hand or a
second walk of the export, keeps replies in a pending table until the end and does not survive a crash between the
passes without more state. The placeholder is idempotent, costs one row per missing parent, and never shows a reply at
top level.

Thread counters (`thread_reply_count`, `thread_last_reply_at`) are kept per chunk and recomputed for every root of the
channel at seal (one grouped `UPDATE`), so a resumed run cannot leave them wrong.

## Reactions

- `{emoji, users}`: one `nowo_chat_reaction` row per mapped user; the emoji goes through the same validation as
  `toggleReaction()` (Unicode emoji; OtherChat custom emoji names the host cannot map are dropped, `reactionsDropped`).
- OtherChat reactors who are not mapped (guests or unknown) are **dropped** and counted (`unmappedCount` summed into
  `reactorsDropped`) (Q-I-8): `nowo_chat_reaction` stays person-only, so a guest can never "react".
- Upsert: the unique `(message_id, user_id, emoji)` makes re-runs no-ops (`INSERT … ON CONFLICT DO NOTHING` /
  `INSERT IGNORE`-equivalent through DBAL).
- No `reaction` realtime event, no notification to the author.

## Files

- Each `ChatImportFile` is stored through `ChatAttachmentStorageInterface::put()` (the host's storage port: StorageKit in
  the host) as an attachment of the message, `uploader` = the mapped author or null for a guest.
- **Quota belongs to the host**: before each put ChatKit asks the new optional port
  `ChatImportFilePolicyInterface::admit(string $scopeKey, string $source, int $size, string $mediaType): ChatImportFileDecision`
  (`allowed`, `reason`: `quota` | `type` | `size`), and a storage refusal at put time is mapped to `quota` as well.
  Without the port only ChatKit's own limits apply (`attachments.max_size`, the type allow-list). A refused file is
  dropped, the message is kept, and the attachment list shows "File not imported" (Q-I-12).
- **Same rules as uploads**: same size cap, same type allow-list, same scan pipeline (`pending` until the scanner
  answers; a blocked file is hidden as today). `attachments.max_per_message` applies; extra files are dropped and
  counted.
- **Idempotent bytes**: the storage uuid is a UUIDv5 of `(run scope, source, file external id)`; a re-run checks
  `exists()` and does not upload twice. Bytes are stored **before** the chunk's transaction (as uploads do); a chunk
  that rolls back leaves at most the objects of that chunk, which the re-run reuses by the same uuid and the attachments
  sweep removes if the channel is discarded.
- The host owns the downloaded temporary files and deletes them; ChatKit only reads them.

## Pins

- `pinned: true` sets `pinned_at` (= the message `createdAt`; OtherChat exports carry no pin time) and `pinned_by` (the
  mapped `pinnedBy`, else null). **No `pin` line is posted.**
- `max_pins` applies per channel: at seal, if more are pinned, the newest `max_pins` stay and the rest are unpinned and
  counted (`pinsDropped`) (Q-I-13).

## No side effects

While importing and when sealing, ChatKit dispatches **none** of: `ChatMessageSentEvent`, `ChatThreadReplyEvent`,
`ChatMentionEvent`, `ChatMessageEditedEvent`, `ChatAttachmentUploadedEvent`, `ChatLinkAddedEvent`, realtime events
(`message`, `reaction`, `channel`, `unread`), push, digest candidates, auto-replies, link unfurls, `ChatChannelOpeningEvent`
side effects beyond the host veto, mention rows. Every write path the import shares with `send` takes an internal
`ChatWriteOrigin::Import` flag that switches those off (one place, unit-tested per side effect).

- The scan pipeline still runs on imported files (it is safety, not a notification); `ChatAttachmentScannedEvent` and
  `ChatAttachmentBlockedEvent` gain `origin: 'import' | 'upload'` so host listeners can stay quiet.
- The only events are the import audit events ([Seal, system line and audit](#seal-system-line-and-audit)) and spec 010's
  `ChatChannelChangedEvent(imported)` with `origin: import`.
- Read state starts at "all read" ([below](#ordering-timestamps-and-read-state)).
- At seal no realtime hint is sent; members see the channel on their next listing refresh (Q-I-14).

## Ordering, timestamps and read state

**Ordering stays by id.** Nothing in the timeline, thread panel, client cursors or search paging changes to
`created_at`, and no existing index changes. To keep id order equal to time order:

1. The channel is **hidden and write-locked while importing**, so no native message can take an id between imported
   ones.
2. The host sends each channel's messages in ascending `ts` (OtherChat's export order). ChatKit checks it per chunk: a
   top-level message older than the newest top-level message already imported in the channel is still stored (it is
   history) but counted `outOfOrder` and listed, so the host sees a broken feed. Replies are ordered inside their thread
   by id too, and the same check applies per thread.
3. A **delta import into a sealed channel** (a later OtherChat export) is accepted only while the channel has no native
   message; otherwise `channel_has_native_messages` (Q-I-4). The channel goes back to `importing` (hidden) for the
   delta and is sealed again.

**Read state: a per-conversation read floor.** New column `nowo_chat_conversation.import_floor_message_id`. At seal it
is set to the highest id the import wrote in the conversation (system line included). Every unread computation uses
`effective cursor = MAX(participant cursor, floor)`:

- conversation unread (`countUnreadByConversation()`, badges, dock, client API `unreadCount`, digest):
  `m.id > CASE WHEN COALESCE(p.last_read_message_id, 0) > COALESCE(c.import_floor_message_id, 0)
  THEN COALESCE(p.last_read_message_id, 0) ELSE COALESCE(c.import_floor_message_id, 0) END`, with the conversation
  joined by primary key (portable `CASE` instead of `GREATEST`, so SQLite works too);
- thread unread (`nowo_chat_thread_read`): replies with `id <= floor` are read;
- "mark unread" on an imported message would move the participant cursor below the floor, where the floor hides it.
  Rather than a per-person floor override, `MARK_UNREAD` is denied on imported messages and the menu item is hidden
  (Q-I-15).

This keeps the existing `idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, author_id, deleted_at)`
fully usable (the floor is one more lower bound on `id`), and a person who joins a group rule a year later sees the
history read, with or without a participant row. No participant rows are created by the import.

**`last_message_at`** of the conversation is the newest imported message's `createdAt`, not the seal time: the dock and
the client API list sort an imported channel by its real last activity, and the system line does not move it to the top
(Q-I-14).

**Client cursors**: the conversation-list cursor (`v1.<last_message_at>.<id>`) is stable because `last_message_at` is set
once at seal (and again only by native activity). Message paging is by id and unchanged.

**Search**: `after` / `before` filters and the retention cutoff use `created_at` = the original time, which is what a
person expects ("before 2024"). Hits are ordered by id like today, which equals time order inside an imported channel.

## Edits and deletes after import

Recommended (Q-I-3):

- **No one edits an imported message.** It is a historical record; the edit window (900 s from `createdAt`) already
  excludes it, and the voter makes it explicit (`EDIT` denied when `meta.import` is set) so a clock skew or a fresh
  OtherChat message cannot open the window.
- **A mapped author may delete their own imported message at any time** (tombstone, "Message deleted"): people asked to
  re-home their history should be able to remove what they no longer want shown. `DELETE` on an imported message = own
  (mapped author) regardless of the window, or moderator as today.
- **Guest-authored messages** can only be removed by a moderator (or by guest erasure).
- Reactions, replies, pins, saves and forwards on imported messages work as on any message (once sealed). A forward
  keeps the "Imported" mark in the forwarded snippet's origin line.

## Seal, system line and audit

`sealChannel()` runs in one unit under the channel lock:

1. Fill-or-flag placeholders, recompute thread counters, apply `max_pins`.
2. Post the system line `chat.import.line` ("Imported from Other chat on 30 Dec 2026"), rendered per reader in their locale
   and timezone from params `{source, date}` — no actor name (Q-I-17). It carries `meta.import` and is below the floor.
3. Set `import_floor_message_id`, `last_message_at` (newest imported message), `import_state = sealed`, archive the
   channel for everyone when the source said `archived`.
4. After commit: `ChatImportedEvent` (per channel) and spec 010's `ChatChannelChangedEvent(change: imported, origin:
   import)`.

`finish()` dispatches `ChatImportFinishedEvent` for the run.

**Audit events carry counts only** (no names, no texts, no external ids):
`ChatImportedEvent {runUuid, scopeKey, source, channelUuid, conversationUuid, actorRef|null, counts}` and
`ChatImportFinishedEvent {runUuid, scopeKey, source, actorRef|null, channels, counts}` where `counts` =
`{messages, replies, placeholders, guests, reactions, reactionsDropped, reactorsDropped, files, filesRefused, pins,
pinsDropped, mentions, mentionsPlain, truncated, outOfOrder, skippedRetention, skippedInvalid, membersSkipped}`.
The host maps them to its `chat.import` audit rows.

## Storage

### External ids: a mapping table (recommended, Q-I-1)

New table `nowo_chat_import_ref`, one row per imported object:

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint, PK | |
| `import_id` | FK → `nowo_chat_import.id`, `SET NULL` | The run that wrote it (null after a run row is purged). |
| `scope_key` | varchar(120), binary | The run's scope. |
| `kind` | varchar(16) enum `channel` \| `message` \| `file` | |
| `container_id` | int, not null, default 0 | `0` for channels; the conversation id for messages and files (OtherChat `ts` is unique per channel only). |
| `external_id` | varchar(191), binary | `other_chat:T…:C…` for channels, `other_chat:<ts>` for messages, `other_chat:F…` for files. `ChatChannelKey` character rule. |
| `target_id` | bigint | The channel id, message id or attachment id. |
| `created_at` | datetime | |

Unique `uniq_nowo_chat_import_ref (scope_key, kind, container_id, external_id)` decides idempotency; index
`idx_nowo_chat_import_ref_target (kind, target_id)` for reverse lookups (erasure, conversation purge, discard).

Why a table rather than columns on `nowo_chat_message`, `nowo_chat_channel` and `nowo_chat_attachment`:

- no new unique index on the largest table (`nowo_chat_message`), whose writes are the hot path of every send;
- one idempotency rule for channels, messages and files;
- the external ids (OtherChat ids are pseudonymous personal data) can be dropped in one statement after the host no
  longer needs resumes (`nowo:chat:import:forget <run>` — idempotency ends with it, the history stays);
- native rows stay free of source-specific columns.

Cost: one extra indexed row per imported object and one `SELECT … WHERE (kind, container_id, external_id) IN …` per
chunk (batched, ≤ chunk size).

### Runs and channel state

- `nowo_chat_import`: the run (`uuid`, `scope_key`, `source`, `run_key` unique per scope and source, `state`
  `running|finished`, `started_by_*` user reference `SET NULL`, `started_at`, `finished_at`, `lease_owner`,
  `lease_until`, `counts` JSON, `version`).
- `nowo_chat_import_channel`: per run and channel (`import_id` FK CASCADE, `channel_id` FK CASCADE, `state`
  `importing|sealed|discarded`, `counts` JSON, `last_external_id`, `newest_created_at`, `sealed_at`), unique
  `(import_id, channel_id)`. Counts are updated here under the channel lock (no hot run row).
- `nowo_chat_channel.import_state` varchar(16) nullable (`importing` | `sealed`; null = never imported) — the listing
  filter, so hidden channels cost no join.
- `nowo_chat_conversation.import_floor_message_id` int nullable (no FK; a plain bound).

### Guest authors

- `nowo_chat_guest_author` (`id`, `uuid` unique, `scope_key` binary, `source`, `external_id` binary, `display_name`
  varchar(80), `erased_at` nullable, `created_at`, `updated_at`), unique `(scope_key, source, external_id)`.
- `nowo_chat_message.guest_author_id` int nullable, FK → `nowo_chat_guest_author.id` `ON DELETE SET NULL`, index
  `idx_nowo_chat_message_guest (guest_author_id)` (export / erasure / link-to-account walks).
- No change to `nowo_chat_reaction`, `nowo_chat_participant`, `nowo_chat_message_mention`, `nowo_chat_attachment`.

## Security

- **Same sanitiser and caps as send**: the import calls the send body pipeline with `ChatWriteOrigin::Import`; the
  only differences are the side effects above and mention resolution against `mentionable`. Bodies, names, topics and
  display names are never trusted HTML.
- **Mentions only for mapped people**: a token whose user is not in `mentionable`, not reachable or out of the scope
  becomes plain text; `@channel` / `@here` are never granted.
- **Guests are inert** ([Guest authors](#guest-authors)); a guest display name can look like a real person's, so the UI
  always shows the source suffix, the "Imported" mark and no avatar from the directory (initials on a neutral colour).
- **Authorisation**: `ChatImportPolicyInterface::mayImport()` on every call; members must be in the scope
  (`scopesOf()`); a channel key of another scope is invisible (`channel_not_found`), never merged.
- **Isolation**: all mappings and guests are keyed by `scope_key`: an import in organisation A can never reuse a channel,
  message or guest of organisation B, even with the same OtherChat ids.
- **Files**: no outbound HTTP; type, size and scan as uploads; the path given by the host must be a regular, readable
  file (`is_file`, no symlink outside `sys_get_temp_dir()` unless the host configures `import.file_roots`).
- **Resource limits**: chunk, body and per-message caps ([Limits and memory](#limits-and-memory)) bound one call.
- Threat notes go to `docs/SECURITY.md` (guest impersonation, cross-scope reuse, mention injection, file path abuse).

## Rendering, client API v1, search and MCP

### Web (dock and page mode)

- An **"Imported"** mark next to the time of every imported message (tooltip "Imported from Other chat on 30 Dec 2026"),
  translated ×7; the date shown is the original `createdAt`.
- **Author**: a mapped user is shown as today (name, avatar, badges); a guest shows its display name with the source
  suffix ("María (Other chat)"), initials avatar, no profile popover, no "Message" action.
- Placeholder roots: "Original message not imported" (muted, no actions).
- Refused files: "File not imported" chip without a link.
- No new interaction; UiKit tokens, strict CSP, WCAG 2.1 AA, Modern Web Guidance unchanged.

### Client API v1 (additive)

Message rows gain:

- `author.kind`: `"user" | "guest" | "bot" | "system"` (Q-I-2). For a guest: `author.uuid: null` (so clients that open
  a profile or DM from `author.uuid` do nothing, as for a deleted user), `author.name` = display name with suffix,
  `author.initials`, `author.avatarUrl: null`, `author.guest: {id: <guest uuid>, source: "other_chat"}`. `author.bot` stays.
- `imported: {source: "other_chat", importedAt}` or `null`; `importPlaceholder: true` on placeholder roots.
- `permissions` / actions follow the voter: no `edit` on imported rows; `delete` for the mapped author.
- Conversation rows of an imported channel: `channel.imported: {source, importedAt} | null` (spec 010 `channel` block).
- OpenAPI and API.md updated with the parity test. `me.features` gains nothing (reading needs no feature flag).

### Search

- Imported messages are indexed like others (`search_text`). `from:<person>` finds a mapped author's imported messages;
  guests are not searchable by author in 2.21 (their name is shown in hits). Hidden (importing) channels are excluded.

### MCP

ChatKit ships no MCP server. The host's `chat_*` read tools return imported messages with `author.kind` and `imported`
as in the client API; no tool can target a guest (DM, mention, member). The import facade is not exposed to agents
(Q-I-18).

## Privacy (GDPR)

- **Mapped people**: their imported messages are their messages: `ChatPersonalData::export()` lists them (with
  `imported`), `erase()` tombstones them and rewrites their mentions, exactly as native messages.
- **Guests** are data subjects too (former OtherChat colleagues):
  - `ChatPersonalData::exportGuest(string $guestUuid)`: display name, source, external id, messages (text, time,
    channel name), files (names, sizes).
  - `ChatPersonalData::eraseGuest(string $guestUuid)`: messages become text-less tombstones (`author` shown as "Deleted
    user"), their files are marked for removal (as erasure does for users' files), `display_name` → the erased label,
    `external_id` → `erased:<uuid>` (the mapping to the OtherChat id is gone), `erased_at` set. The row stays so thread
    structure and counts do not change. One transaction, house erasure pattern, `ChatGuestErasedEvent` (ids only).
  - Host lookup: `ChatImportInterface` does not expose search by name; the host finds the guest by its own OtherChat id
    mapping or through `ChatGuestAuthorsInterface::find(scopeKey, source, externalId)`.
- `nowo:chat:import:forget <run|--older-than=90d>` deletes the mapping rows (OtherChat ids) once resumes are no longer
  needed (recommended after the host's import is closed; Q-I-1).
- Retention: imported messages follow `retention_days` on their original time (skipped at import if already older).
- `nowo:chat:purge` and conversation deletion also delete the conversation's `nowo_chat_import_ref` rows; guest rows
  left without messages are deleted by the purge (no personal data kept without content).

## Worker mode and concurrency

REQ-RUNTIME-003 and [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md):

- **Worker mode** (kernel reset false): the facade and its collaborators keep no run, channel, mapping or guest state
  between calls; every call re-reads the run row and the policy. The entity manager is cleared after each chunk
  (`ChatKitManagedRows` release of the rows the chunk loaded), so a long Messenger worker does not grow. Igor runs on the
  new services.
- **Run lease**: `begin()` / every call claims `nowo_chat_import.lease_owner` (a random token per worker process) with
  `lease_until = now + import.lease_seconds` (default 120) in a short unit (`UPDATE … WHERE lease_until < now OR
  lease_owner = :me`); a second worker on the same run gets `run_busy`. Different runs (different channels) can work in
  parallel.
- **Chunk unit**: one `ChatKitWrites::runRecovering()` unit per `importMessages()` call: `ChatKitRowLock` exclusive on the
  `nowo_chat_channel` row, then `lockActivity()` on the conversation (spec 010 order; no deadlock with send, which is
  denied on importing channels anyway); then one batched read of the chunk's mappings, inserts of new rows, fills of
  placeholders, reaction inserts, mapping inserts, counter updates on `nowo_chat_import_channel`. Files' bytes are put
  before the unit ([Files](#files)).
- **Idempotency race**: the unique key on `nowo_chat_import_ref` is the last line. A duplicate-key error rolls the whole
  chunk back; the facade retries the chunk once (re-reading mappings under the lock, so the retry only inserts what is
  missing); a second failure throws `conflict`. Lost savepoint: roll back to the entry level, close the connection if
  that rollback fails, rethrow the original exception.
- **Seal / discard**: same lock order; seal refuses a channel whose last chunk is still running (it waits on the lock).
- **Reading while importing**: the channel is hidden, so no reader query races with the import's partial state.
- **Native writes after seal vs a delta import**: the delta checks "no native message" under the channel lock; a send
  takes the conversation lock after the voter read the sealed state, so either the send commits first (the delta is
  refused) or the delta flips the channel back to `importing` first (the send is refused by the voter re-check under the
  conversation lock). Covered by a two-process test.
- **Conflicts**: lock waits / deadlocks surface as `ChatImportException(conflict)` with a retry hint; the host job
  retries the same chunk.

## Limits and memory

| Limit | Default | Max | Over the limit |
|-------|---------|-----|----------------|
| `import.chunk_size` (messages per `importMessages()` call) | 200 | 1000 | `chunk_too_large` (whole call refused) |
| Bytes of bodies per chunk | 2 MiB | — | `chunk_too_large` |
| Guests per `upsertGuests()` call | 500 | 2000 | `chunk_too_large` |
| Body | 4000 characters (`MAX_LENGTH`) | — | cut, `truncated` |
| Distinct emoji per message | 50 | — | extra dropped, `reactionsDropped` |
| Mapped users per reaction | 500 | — | extra dropped |
| Files per message | `attachments.max_per_message` (10) | 20 | extra dropped, `filesRefused` |
| File size | `attachments.max_size` | — | dropped, `filesRefused` (`size`) |
| Members per channel upsert | 5000 | — | `chunk_too_large` (send them in several upserts) |
| Pins per channel | `max_pins` (20) | — | oldest unpinned at seal, `pinsDropped` |

Memory: a 200-message chunk with reactions stays under ~16 MB above the worker's baseline (measured in the worker-mode
test with `memory_get_peak_usage()`; the house BypassFinals note applies to the test run). ChatKit never holds more than
one chunk; the host must stream the export (the host reads one channel-day file at a time). Throughput target: ≥ 2000
messages / s on MySQL 8 without files on the CI machine (informative, not a gate).

## Database migrations

2.21.0 adds four tables and four nullable columns; no existing column or index changes. ChatKit ships no Doctrine
migration class (house rule): UPGRADING "To 2.21.0" will give the `doctrine:migrations:diff` path and this expected DDL,
and `ChannelKeyCollationListener` extends the binary collation to `scope_key`, `external_id` and `run_key` of the new
tables. `StringReferenceSchemaGuard` / `UserReferenceListener` cover `started_by_*` in both user-reference modes.

MySQL 8 / MariaDB 11 (table prefix omitted; user reference shown in `relation` mode):

```sql
CREATE TABLE nowo_chat_import (
  id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL,
  scope_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  source VARCHAR(32) NOT NULL,
  run_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  state VARCHAR(16) NOT NULL, started_by_id INT DEFAULT NULL,
  started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL,
  lease_owner VARCHAR(64) DEFAULT NULL, lease_until DATETIME DEFAULT NULL,
  counts JSON DEFAULT NULL, version INT DEFAULT 1 NOT NULL,
  UNIQUE INDEX uniq_nowo_chat_import_uuid (uuid),
  UNIQUE INDEX uniq_nowo_chat_import_run (scope_key, source, run_key),
  PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_import ADD CONSTRAINT fk_nowo_chat_import_started_by
  FOREIGN KEY (started_by_id) REFERENCES user (id) ON DELETE SET NULL;

CREATE TABLE nowo_chat_import_channel (
  id INT AUTO_INCREMENT NOT NULL, import_id INT NOT NULL, channel_id INT NOT NULL,
  state VARCHAR(16) NOT NULL, counts JSON DEFAULT NULL,
  last_external_id VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  newest_created_at DATETIME DEFAULT NULL, sealed_at DATETIME DEFAULT NULL,
  UNIQUE INDEX uniq_nowo_chat_import_channel (import_id, channel_id),
  INDEX idx_nowo_chat_import_channel_channel (channel_id),
  PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_import_channel
  ADD CONSTRAINT fk_nowo_chat_import_channel_run FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_nowo_chat_import_channel_channel FOREIGN KEY (channel_id) REFERENCES nowo_chat_channel (id) ON DELETE CASCADE;

CREATE TABLE nowo_chat_import_ref (
  id BIGINT AUTO_INCREMENT NOT NULL, import_id INT DEFAULT NULL,
  scope_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  kind VARCHAR(16) NOT NULL, container_id INT DEFAULT 0 NOT NULL,
  external_id VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  target_id BIGINT NOT NULL, created_at DATETIME NOT NULL,
  UNIQUE INDEX uniq_nowo_chat_import_ref (scope_key, kind, container_id, external_id),
  INDEX idx_nowo_chat_import_ref_target (kind, target_id),
  PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_import_ref ADD CONSTRAINT fk_nowo_chat_import_ref_run
  FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE SET NULL;

CREATE TABLE nowo_chat_guest_author (
  id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL,
  scope_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  source VARCHAR(32) NOT NULL,
  external_id VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  display_name VARCHAR(80) NOT NULL, erased_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  UNIQUE INDEX uniq_nowo_chat_guest_author_uuid (uuid),
  UNIQUE INDEX uniq_nowo_chat_guest_author_ext (scope_key, source, external_id),
  PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;

ALTER TABLE nowo_chat_message ADD guest_author_id INT DEFAULT NULL,
  ALGORITHM=INSTANT;                                            -- MySQL 8.0.29+; MariaDB 10.3+ adds it instantly too
ALTER TABLE nowo_chat_message ADD INDEX idx_nowo_chat_message_guest (guest_author_id),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE nowo_chat_message ADD CONSTRAINT fk_nowo_chat_message_guest
  FOREIGN KEY (guest_author_id) REFERENCES nowo_chat_guest_author (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_conversation ADD import_floor_message_id INT DEFAULT NULL;
ALTER TABLE nowo_chat_channel ADD import_state VARCHAR(16) DEFAULT NULL;
```

PostgreSQL 16: the same with `SERIAL`/`BIGSERIAL`, `TIMESTAMP(0) WITHOUT TIME ZONE` (`DATETIME_IMMUTABLE` comments as
Doctrine emits them), `JSON`, `COLLATE "C"` instead of `utf8mb4_bin`, and `CREATE INDEX CONCURRENTLY
idx_nowo_chat_message_guest ON nowo_chat_message (guest_author_id)` run outside a transaction on large tables
(UPGRADING will show both forms). The FK on `nowo_chat_message.guest_author_id` can be added `NOT VALID` and validated
later on large tables (every existing value is null).

Notes:

- On MySQL the FK constraint on `nowo_chat_message` needs a table copy on some versions; UPGRADING will say to run the
  three `nowo_chat_message` statements in a quiet window, or to skip the FK (ChatKit does not rely on it: guest rows are
  never deleted while referenced).
- Hosts that never enable `import` still get the empty tables and null columns (one schema for every profile);
  `doctrine:schema:validate` stays clean.

## Tests plan

- **Unit**: value-object validation (external id rule, display name classes, timestamps), mention downgrade (mapped,
  unmapped, unreachable, out of scope, `@channel`), body pipeline parity with `send` (same sanitiser output for a corpus
  of OtherChat-converted bodies, reserved tokens neutralised), truncation at word boundary, `ChatWriteOrigin::Import`
  switches off each side effect (one test per event / realtime / push / digest / mention row / unfurl).
- **Integration (MySQL 8, MariaDB 11, PostgreSQL 16, SQLite; both user-reference modes)**: channel upsert (new, reuse,
  look-alike suffix, invalid name fallback, scope isolation), messages with user and guest authors, replies before and
  after their parent (placeholder filled in place, id kept), still-empty placeholders at seal, reactions (mapped,
  dropped, re-run no-op), pins and `max_pins`, files (put, `exists()` skip on re-run, quota refusal, type / size refusal,
  scan pending → clean / blocked), retention skip, out-of-order count, delta import allowed / refused.
- **Idempotency and resume**: every chunk imported twice gives identical counts and rows; a process killed mid-chunk
  (transaction rolled back) and mid-run (between chunks) resumes from `status()` with zero duplicates; discard removes
  everything of an unsealed channel.
- **Read state**: after seal, `countUnreadByConversation()`, thread unread, dock badge, client API `unreadCount`, digest
  candidates and mention inbox are zero for: a member with a participant row, a member without one, a person added by a
  group rule later; a native message after seal is unread as usual; `MARK_UNREAD` denied on imported rows.
- **No side effects**: an event-recording dispatcher, a spy realtime transport and a spy push sender see nothing during
  `importMessages()` and seal except `ChatImportedEvent` / `ChatChannelChangedEvent(imported)`.
- **Concurrency (two worker processes × MySQL / MariaDB / PostgreSQL)**: same run from two workers (`run_busy`), the same
  chunk raced by two runs of the same scope (one inserts, the other no-ops), seal vs a late chunk, delta import vs a
  native send, guest erasure vs an import chunk.
- **Worker mode**: one kernel serving 50 chunks without reset: no growth beyond the chunk bound, no leaked mapping or
  policy answer between runs of two scopes; Igor clean.
- **Security**: guest uuid refused as a DM target, mention target, member and reaction user (web, client API, facade);
  cross-scope external key never reused; file path outside the allowed roots refused; 404 on importing channels for
  members, moderators and the client API.
- **Rendering**: Twig and Vitest for the "Imported" mark, guest author, placeholder, refused file; Playwright (390 px and
  desktop) on a sealed channel; axe; seven locales.
- **Client API**: OpenAPI parity for `author.kind`, `author.guest`, `imported`, `importPlaceholder`,
  `channel.imported`; old fields unchanged.
- **GDPR**: export and erasure for mapped users (imported rows included) and for guests; `import:forget` removes the
  mapping and keeps the history; purge removes mapping rows and orphan guests.
- **Volume** (nightly, not a gate): 100 000 messages, 20 000 replies, 50 000 reactions, 2000 files on MySQL; memory and
  time recorded in `docs/CONCURRENCY.md`.

## Delivery plan

ETAs from 2026-12-15, assuming the Q-I answers by 2026-12-17 and 2.19.0 (spec 010 phase 1a/1b, the schema this builds
on) landed as planned on 2026-12-22.

| Phase | Version | Content | ETA |
|-------|---------|---------|-----|
| 0 | — | This spec, owner answers, the host review of the facade shapes | 2026-12-17 |
| 1 | 2.21.0 (core) | Tables and columns, facade (`begin`, `upsertChannel`, `upsertGuests`, `importMessages`, `sealChannel`, `finish`, `status`, `discardChannel`), guests, placeholders, reactions, pins, read floor, no-side-effect origin, audit events, policy port, concurrency + worker tests | 2026-12-27 |
| 2 | 2.21.0 (files, UI, API) | Files through the storage port + quota port, rendering (web), client API fields + OpenAPI, GDPR (`exportGuest`, `eraseGuest`, `import:forget`), docs (USAGE import chapter, CONFIGURATION, SECURITY, CONCURRENCY, UPGRADING "To 2.21.0" with the DDL), house audit | 2026-12-30 |
| — | The host | Spec 263 block A on 2.21: OtherChat export reader, user mapping, guest upsert, Messenger job per channel, admin screen | from 2026-12-30 |
| 3 | 2.21.1 | Link a guest to an account (Q-I-16), guest `from:` search | 2027-01-08 |

Part C of spec 010 (named threads) moves from 2.21 to 2.22, part D to 2.23 and part B to 2.24 (Q-I-20).

## Success criteria

- **SC-001**: an OtherChat export imported twice (or killed and resumed at any chunk) produces the same rows and counts as
  one clean run, on MySQL, MariaDB and PostgreSQL.
- **SC-002**: during the import and the seal no notification, push, digest, realtime event, mention row or
  host-visible message event is produced, and every member's unread count for the channel is zero after the seal.
- **SC-003**: imported text renders through the same sanitiser output as a sent message (corpus test), no unmapped
  mention is clickable, and no guest can be reached as a user anywhere (web, client API, facades).
- **SC-004**: hosts with `import.enabled: false` pass the 2.20 suite unchanged; coverage at the gate, PHPStan max, CS,
  Igor clean, 100% of `BUNDLES_FULL_SPECS_DETAILS.md` REQs, seven locales, axe clean.

## Out of scope

OtherChat DMs and group DMs (Q-I-19), OtherChat canvases, lists, workflows, huddles and bookmarks, OtherChat user groups as group
rules, custom emoji images, import from sources other than OtherChat (the facade is source-neutral; only `other_chat` is
tested), an HTTP or MCP import route, re-ordering a channel after the fact, edit history of OtherChat messages.

## Owner questions

Each with the recommended answer (**R**).

- **Q-I-1 — Where external ids live.** **R:** one mapping table `nowo_chat_import_ref` (unique `(scope_key, kind,
  container_id, external_id)`), not columns on message / channel / attachment: no new unique index on the hot message
  table, one rule for every kind, and the OtherChat ids can be forgotten (`nowo:chat:import:forget`) once the host closes its
  import, keeping the history.
- **Q-I-2 — Guest author model and payload.** **R:** a new author kind stored in `nowo_chat_guest_author` (no user
  row), referenced by `nowo_chat_message.guest_author_id`; client API `author.kind: "guest"`, `author.uuid: null`,
  `author.guest: {id, source}`; display "Name (Other chat)" with an initials avatar.
- **Q-I-3 — Edits and deletes of imported messages.** **R:** nobody edits them; a mapped author may delete their own at
  any time (outside the 900 s window); guest messages only by a moderator or guest erasure; reactions, replies and pins
  are normal after the seal.
- **Q-I-4 — Delta import into a channel that already has native messages.** **R:** refuse
  (`channel_has_native_messages`); a delta is allowed only while the channel has no native message, because order is by
  id and appending older history after native messages would misorder the timeline.
- **Q-I-5 — Plan limits and budgets during import.** **R:** the import ignores `canCreate()` plan limits and send
  budgets (`limits.*`); the host decides how many channels an import may create before calling (the host: warn in its
  admin screen).
- **Q-I-6 — Channel admins after import.** OtherChat has no channel admin notion in exports. **R:** members come in as
  `member`; the host may pass the OtherChat channel creator (if mapped) as `admin`; a channel with no admin stays admin-less
  for moderators (spec 010 Q-A-8). The run actor is never added implicitly.
- **Q-I-7 — Replies whose parent comes later.** **R:** one pass with a placeholder root filled in place when the parent
  arrives (id kept); empty placeholders at seal show "Original message not imported". Not a two-pass import.
- **Q-I-8 — Reactions by unmapped people.** **R:** dropped and counted; reactions stay person-only (no guest reactions).
- **Q-I-9 — Mentions inbox for imported mentions.** **R:** mapped mentions render as mentions but write no mention row,
  so nobody's "Mentions" feed fills with years of history.
- **Q-I-10 — Retention.** **R:** retention applies to the original OtherChat time; messages already older than the cutoff
  are skipped at import (counted), instead of being imported and purged at the next purge.
- **Q-I-11 — Bodies over 4000 characters** (OtherChat allows 40 000). **R:** cut at a word boundary with "… (shortened on
  import)" and counted; no splitting into several messages (it would break reactions, pins and threads).
- **Q-I-12 — Refused files (quota, type, size, scan).** **R:** the message is kept, the file shows as "File not
  imported"; quota decided by the host port `ChatImportFilePolicyInterface::admit()` and by the storage refusal; same
  type allow-list, size cap and mandatory scan as uploads.
- **Q-I-13 — More pins than `max_pins`.** **R:** keep the newest `max_pins` (20), unpin the rest at seal, count them.
- **Q-I-14 — Visibility at seal and dock order.** **R:** no realtime hint at seal (channels appear on the next listing
  refresh); `last_message_at` = the newest OtherChat message, so imported channels sort by real activity and do not jump to
  the top.
- **Q-I-15 — "Mark unread" on imported messages.** **R:** denied (menu item hidden); the read floor makes imported
  history read for everyone and a per-person override is not worth the complexity.
- **Q-I-16 — Linking a guest to an account later.** **R:** yes, in 2.21.1: `ChatGuestAuthorsInterface::link(guestUuid,
  user)` moves the guest's messages to the user (batched, one unit per 500 rows, audit event), only when the host
  confirms the identity; mentions are not rewritten (they were never mentions).
- **Q-I-17 — System line wording.** **R:** "Imported from Other chat on 30 Dec 2026", rendered per reader (locale,
  timezone), without the admin's name (the audit event holds the actor).
- **Q-I-18 — Import over MCP or HTTP.** **R:** no; the facade is host-side only (the host's admin screen + Messenger
  job). Agents read imported history through the normal `chat_*` tools.
- **Q-I-19 — OtherChat DMs and group DMs.** **R:** out of 2.21 (privacy: they need each participant's consent and map to
  ChatKit direct conversations, not channels); revisit after part B (group conversations).
- **Q-I-20 — Release slot.** **R:** the import is 2.21.0 (~2026-12-30); spec 010's part C moves to 2.22, D to 2.23, B
  to 2.24; 2.21 does not wait for anything but 2.19.
