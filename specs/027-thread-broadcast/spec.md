# Feature specification: "Also send to #channel" and files in the thread composer (2.42.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Accepted and built on `feat/thread-broadcast` (2.42.0, unreleased). The host application and CLIENTS accepted Q-027-1 …
Q-027-17 (2026-12-24) and their review points C1–C3, B1–B6 are folded in; the owner accepted every recommendation
(2026-12-24, "Si, a todo"), Q-027-18 and Q-027-19 included. [Implementation notes](#implementation-notes-242) list
where the build differs from the first draft.
**Request**: owner, 2026-12-23: the two follow-ups of the thread pane, Q-026-1 ("Also send to #channel": a broadcast
flag on the reply itself, one message, not a copy) and Q-026-2 (attachments in the thread composer through the existing
upload pipeline). **Builds on**: 1.36 threads, 2.7 / 2.14.1 attachments ([spec 006](../006-attachments/spec.md)), 2.25
import ([spec 011](../011-import-api/spec.md)), 2.40 trash ([spec 025](../025-channel-delete/spec.md)), 2.41 thread
pane ([spec 026](../026-thread-pane/spec.md)). **Tasks**: [`tasks.md`](tasks.md)

## Table of contents

- [Summary](#summary)
- [Today's model (2.41.0)](#todays-model-2410)
- [Design decisions](#design-decisions)
- [User scenarios](#user-scenarios)
- [Data model and migration](#data-model-and-migration)
- [Who may broadcast](#who-may-broadcast)
- [Timeline queries and indexes](#timeline-queries-and-indexes)
- [Unread, mentions and notifications](#unread-mentions-and-notifications)
- [Edit, delete, undo-send and toggling](#edit-delete-undo-send-and-toggling)
- [Search, export and personal data](#search-export-and-personal-data)
- [Import mapping](#import-mapping)
- [Contract](#contract)
- [Web UI](#web-ui)
- [Files in the thread composer](#files-in-the-thread-composer)
- [Functional requirements](#functional-requirements)
- [Concurrency](#concurrency)
- [Worker mode (FrankenPHP)](#worker-mode-frankenphp)
- [Security](#security)
- [Out of scope](#out-of-scope)
- [Questions and decisions](#questions-and-decisions)
- [Tests plan](#tests-plan)
- [Implementation notes (2.42)](#implementation-notes-242)

## Summary

A thread reply may carry a **broadcast flag**, set once when it is sent. A broadcast reply is **one message** — one
row, one id, one set of reactions, files, mentions and edits. It stays in its thread, and it **also shows in the channel
timeline** at its own position, with a "replied to a thread" context line that opens the root's thread. In the channel it
counts as one channel message: it moves the conversation's activity, the unread count, the list preview and the
notifications exactly once.

The thread pane's composer (2.41) gets the channel composer's files button, tray, drop and paste, through the same
StorageKit upload, mandatory scan, quarantine, limits and attach policy. The server half already exists:
`ChatThreads::reply()` attaches files since 2.14.1 and the client API accepts `attachments` on a thread reply since
2.15.2 (`me.features.threadAttachments`). Only the web route `POST /chat/api/…/thread` (`{body}` only) and the pane are
missing.

Everything is additive: one new column with a default, one new index, new optional request and response fields. A client
that sends no `broadcast` field gets 2.41's behaviour.

## Today's model (2.41.0)

Read from the code at `v2.41.0`:

- **A reply** is a `ChatMessage` of the same conversation with `thread_root_id` set (`ChatMessage::replyIn()`, one level).
  The root counts it (`thread_reply_count`, `thread_last_reply_at`, one atomic `UPDATE` in `countReply()`).
- **The main timeline** is `thread_root_id IS NULL` everywhere: `ChatMessageRepository::findPage()`, `findIdBefore()`
  ("Mark unread from here"), `findLatest()`, `findLatestByConversationIds()` (list previews), `countUnreadByConversation()`
  (raw SQL, every unread badge: web, client API, `ChatQuery`, support desk and inbox, digest) and the card-holder window
  (`findCardHolders()`). Index `idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, author_id, deleted_at)`.
- **Send pipeline** (`ChatService::postAll()`): a draft with a root locks its conversation **without** moving its
  activity (`lockActivity()`), re-reads the root under the lock (`not_threadable` when deleted meanwhile) and calls
  `storeReply()` (count, followers, the author's thread cursor). A main-timeline draft calls `bump()` and `store()`
  (author's read cursor `markReadUpTo()`, read times, `reopenArchived()`).
- **After the commit** (`announce()`): a reply publishes `message` to every reader of the conversation (clients route it
  by `threadRootUuid` to the open thread, never to the timeline), `message_updated` for the root, `thread` to the
  followers; Web Push and the digest only to the **followers** (`messageCreated($m, [], $followers)`).
  `ChatMessageSentEvent` and `ChatThreadReplyEvent` both fire.
- **Rights**: `ChatVoter::THREAD` = threads on, the root can start a thread, and `canSend()` on the conversation
  (direct: the peer may be written; channel: `canWriteChannel()`, so a read-only, archived or host-announcement channel
  refuses; support: not read-only). A trashed channel refuses in the unit (`assertNotTrashed()`, 404).
- **Clients**: the dock's `ThreadView.merge()` and `dock.ts` drop every message with `threadRootUuid` from the timeline,
  the list preview, the badge and the sound. the desktop client shows what the server lists and opens the thread for a
  search hit or a link with `threadRootUuid`; its outbox keeps a pending reply (`root`) with its `Idempotency-Key` and
  offers *Undo* of a discard (client-side undo-send).
- **Files**: `ChatThreads::reply(…, attachments: […])` → `ChatAttachments::postWith()`; the web route ignores
  `attachments`; the pane has no files button (Q-026-2). Latent bug: `postWith()` rebuilds the `ChatDraft` without its
  `origin` (no caller passes both today; it must be carried, with `broadcast`, from now on).
- **Import**: `ChatImportMessage` has `threadParentExternalId` and no broadcast flag; the source's "also sent to the
  channel" replies (`subtype: thread_broadcast`) land as plain replies.

## Design decisions

| # | Decision |
| --- | --- |
| D1 | One message, a flag on the reply (`thread_broadcast`), never a second copied row (owner, Q-026-1). |
| D2 | The flag is set at send and never changed afterwards in v1 (Q-027-4). Single exception: an idempotent re-import may mark an already-imported reply `false → true`, through the import only (B2, Q-027-17). |
| D3 | A broadcast reply is a full member of both lists: the thread (as every reply) and the timeline (as a top-level message, minus pin). |
| D4 | Counted once: one unread, one push per person, one digest entry, one `ChatMessageSentEvent`, one mention row per person. |
| D5 | Files in the pane reuse the channel's pipeline unchanged: same endpoints, scan, quarantine, limits and attach policy. |
| D6 | Additive and backward compatible: new optional fields, `features.threadBroadcast`, no field changes type or meaning. |

## User scenarios

- **US-01 (P1)**: Ana answers a question in a thread of `#ops`, ticks "Also send to #ops" and presses Enter. The reply
  appears in the pane and, at the bottom of `#ops`, as "Ana · replied to a thread: *Deploy failed on…*" with her text.
  Members of `#ops` get one unread and (when not muted) one notification; Luis, who follows the thread, gets one
  notification too, not two.
- **US-02 (P1)**: Luis clicks "replied to a thread" in `#ops`: the pane opens on the thread, at Ana's reply.
- **US-03 (P1)**: Ana fixes a typo within 15 minutes: the line changes in the pane and in `#ops`. She deletes it: it
  leaves `#ops` and becomes "This message was deleted" in the thread; the root's count drops by one.
- **US-04 (P2)**: In a direct conversation with Bea, Ana's checkbox reads "Also send to Bea"; it works the same way.
- **US-05 (P2)**: In an archived channel, an announcement channel where Ana may not post, or a closed ticket, Ana sees no
  reply box (as today) and so no checkbox.
- **US-06 (P1)**: Ana drags a PDF onto the pane: it uploads into the pane's tray, shows "Scanning…", then "Ready"; she
  sends the reply with the file. A file the scanner blocks is shown blocked and the reply is not sent with it.
- **US-07 (P2)**: the host application imports a source channel: a reply the source had "also sent to the channel" shows in the thread
  and in the timeline after the seal, already read.
- **US-08 (P2)**: the desktop client sends a reply with `broadcast: true` while offline; the outbox keeps the flag; Ana
  discards and undoes the discard; the retry sends the same key and the same flag (one message).

## Data model and migration

**Column**: `nowo_chat_message.thread_broadcast BOOLEAN NOT NULL DEFAULT FALSE` (`ChatMessage::$threadBroadcast`,
`isThreadBroadcast()`), set only by `ChatMessage::replyIn($root, broadcast: true)` on a new reply.

Invariant (entity-enforced, no portable `CHECK`): `thread_broadcast = true ⇒ thread_root_id IS NOT NULL`. Every query
that uses the flag also states `thread_root_id IS NOT NULL`, so a row that broke the invariant would never be counted
twice.

Why a boolean and not the alternatives (Q-027-1):

- **A nullable `broadcast_at`**: the time is the message's `created_at` (the flag is never set later), so a timestamp
  adds nothing and invites a later "set it now" toggle.
- **A denormalised `in_timeline` column** replacing `thread_root_id IS NULL`: one predicate everywhere, but it needs a
  backfill of every existing row, and old code that is still running during a rolling deploy would insert replies with
  the wrong default. Unsafe.
- **A boolean with a constant default**: no backfill (every existing row is correctly `false`), old code that keeps
  running during the deploy inserts `false` (correct), and adding it is metadata only on PostgreSQL 11+ and, without
  on MySQL 8 / MariaDB tables that never had the search FULLTEXT index (`ALGORITHM=INSTANT`; otherwise see the measured
  table below).

**Index**: `idx_nowo_chat_message_broadcast (conversation_id, thread_broadcast, id)` (see
[Timeline queries](#timeline-queries-and-indexes)).

Migration (as in UPGRADING; with `doctrine.table_name_prefix` the names change like every other ChatKit name; Doctrine's
schema tool and `doctrine:migrations:diff` produce the same DDL without the algorithm clauses).

**Measured on 2026-12-24** (`mysql:8.0.46`, `mysql:8.4`, `mariadb:11.4.14`, an InnoDB table shaped like
`nowo_chat_message`, with and without the 1.37 search `FULLTEXT` index on `search_text`):

| Statement | MySQL 8.0 / 8.4 | MariaDB 11.4 |
| --- | --- | --- |
| `ADD thread_broadcast … , ALGORITHM=INSTANT`, **no** FULLTEXT index | OK (metadata only) | OK (metadata only) |
| `ADD thread_broadcast … , ALGORITHM=INSTANT`, **with** the FULLTEXT index | refused (`ERROR 1846`, "one FULLTEXT index creation at a time") | refused (`ERROR 1845`) |
| `ADD … , ALGORITHM=INPLACE, LOCK=NONE`, with the FULLTEXT index | refused (only `COPY`) | refused (`LOCK=SHARED` needed) |
| `ADD … , ALGORITHM=INPLACE, LOCK=SHARED`, with the FULLTEXT index | refused (only `COPY`) | OK (rebuild, writes wait) |
| `ADD … , ALGORITHM=INSTANT` after `DROP INDEX` of the FULLTEXT index (ZPN-1) | refused (`ERROR 1845`: hidden `FTS_DOC_ID` stays) | refused (`ERROR 1845`) |
| `ADD … , ALGORITHM=INPLACE, LOCK=NONE` after `DROP INDEX` of the FULLTEXT index (ZPN-1) | OK (online rebuild) | OK (online rebuild) |
| `CREATE FULLTEXT INDEX …` (search rebuild) (ZPN-1) | writes wait (`LOCK=SHARED`) | writes wait (`LOCK=SHARED`) |
| `ADD …` with no clause, with the FULLTEXT index | OK (`COPY`: rebuild, writes wait) | OK (rebuild, writes wait) |
| `CREATE INDEX … ALGORITHM=INPLACE LOCK=NONE` (FULLTEXT present or not) | OK (online) | OK (online) |

So the column is instant only where the search index never existed; where it exists (every MySQL / MariaDB host that uses message
search, since search there needs it), adding any column rebuilds the table and blocks writes for the rebuild, because
InnoDB rebuilds the FULLTEXT index with it. The index itself is always online.

```sql
-- MySQL / MariaDB, table that never had the search FULLTEXT index: instant column, online index
-- (INSTANT fails, ERROR 1845, if it ever had it: use ALGORITHM=INPLACE, LOCK=NONE)
ALTER TABLE nowo_chat_message ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INSTANT;
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id) ALGORITHM=INPLACE LOCK=NONE;

-- MySQL / MariaDB, with the search FULLTEXT index (choose one; Q-027-19):
-- (a) a maintenance window: the rebuild blocks writes while it copies the table
ALTER TABLE nowo_chat_message ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL;            -- MySQL: COPY
--     MariaDB may state it: ALTER TABLE … ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INPLACE, LOCK=SHARED;
-- (b) short write block, search off meanwhile: DROP INDEX <search index> ON nowo_chat_message;
--     ALTER … ADD thread_broadcast …, ALGORITHM=INPLACE, LOCK=NONE; the index below; bin/console nowo:chat:search-index --force
--     (writes wait while the FULLTEXT index rebuilds)
-- (c) an online schema tool (gh-ost, pt-online-schema-change): the only zero-block path; column + index in one
--     shadow-table migration, FULLTEXT copied, search keeps working. Choose by timing step (b)'s search rebuild on a
--     restored copy (rough guide: < ~1M messages (b), > ~5M (c), measure in between)
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id) ALGORITHM=INPLACE LOCK=NONE;

-- PostgreSQL: the column is metadata only (11+); build the index outside a transaction on a large table
ALTER TABLE nowo_chat_message ADD thread_broadcast BOOLEAN DEFAULT false NOT NULL;
CREATE INDEX CONCURRENTLY idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id);

-- SQLite
ALTER TABLE nowo_chat_message ADD COLUMN thread_broadcast BOOLEAN DEFAULT 0 NOT NULL;
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id);
```

**Backfill: none.** Existing replies stay plain replies. The column must exist before the 2.42 code is deployed; the
index should exist before the first broadcast (without it the broadcast branch scans by `conversation_id` only).

## Who may broadcast

New voter attribute `ChatVoter::THREAD_BROADCAST` on the **root** (a reply's uuid resolves to its root, as THREAD does),
also exposed as `ChatMessagingInterface::can(…, 'thread_broadcast')`:

```
THREAD_BROADCAST = THREAD (threads on, root can start a thread, the person may reply)
                 AND canSend on the conversation (B1: the channel's own posting policy, asked again here,
                     never inferred from THREAD)
                 AND message_menu.threads.broadcast is on
                 AND the conversation is a channel or a direct conversation (not support)
```

**Reply-only channels (B1).** the host application has system-only alert channels where people may answer an alert in its thread but
may not post in the channel. In 2.41 that mode does not exist: THREAD requires `canSend()`, so whoever may not post may
not reply either. 2.42 adds it as an optional host port (Q-027-18):
`ChatChannelThreadReplyPolicyInterface::canReplyInThread(ChatUserInterface $user, ChatChannel $channel): bool`, a
companion of `ChatChannelWritePolicyInterface`, asked only when `canWrite()` refuses and the channel is not archived or
in the trash. When it grants, THREAD is granted (reply box in the pane, reply routes accept) but THREAD_BROADCAST is not:
`canBroadcast` is false, the checkbox is hidden and `broadcast: true` answers `422 broadcast_not_allowed`. Without the
port, 2.41's rule stands (no reply, no broadcast). ChatKit-owned channels never use it (every member writes; archived:
nobody).

| Conversation | Broadcast |
| --- | --- |
| Channel the person may write (owned or host channel) | Yes — the default: anyone who can reply can broadcast (owner). |
| Read-only channel, archived owned channel, host announcement channel where the person may not post (`ChatChannelWritePolicyInterface` refuses) | No: THREAD already refuses (no reply box). A reply there is `403 read_only`. |
| Host reply-only channel (`canWrite()` refuses, `canReplyInThread()` grants; B1) | No: replies allowed, `canBroadcast: false`, `broadcast: true` is `422 broadcast_not_allowed`. |
| Channel in the trash (2.40) | No: `404 not_found` (in the unit, as every write). |
| Channel archived while the reply waited | `403 read_only` before the unit; a race is closed by the unit's trash lock and the voter run before it (as replies today). |
| Direct conversation the person may write | Yes; label "Also send to {name}" (Q-027-3). |
| Direct conversation whose peer may no longer be written | No (THREAD refuses). |
| Support conversation (ticket, intake, legacy support thread) | **No** in v1 (`422 broadcast_not_allowed`): a timeline message there drives the support status machine, which a reply must not do implicitly (Q-027-2). |
| Guest participants (spec 012) | Same rule as their replies. |
| Bot cards (`postBotCard()` with a root), automatic replies, system lines | Never broadcast (server-only paths take no flag). |
| Import (spec 011) | The import's own mapping ([below](#import-mapping)); no voter. |

`broadcast: true` from a caller without THREAD_BROADCAST is refused, never silently downgraded to a plain reply
(`422 broadcast_not_allowed`; client API: `403 feature_unavailable` when the feature policy denies `threadBroadcast`).

`canBroadcast` is a hint read when the thread was loaded. Rights can change before the send (a role removed, the channel
archived or turned reply-only, the option switched off), so `422 broadcast_not_allowed` can answer a send whose
`canBroadcast` was true (C3). Nothing is written (the whole reply is refused, not sent without the flag); the client
shows a calm notice ("Not sent to the channel"), keeps the text and files in the composer, unticks the box and lets the
person send it as a plain reply. The voter runs before the unit, as for every send and reply today; inside the unit the
trash lock and the root re-read catch a delete committed during the wait, as for every reply (no new under-lock right
check in v1).

## Timeline queries and indexes

"The timeline" becomes: `thread_root_id IS NULL` **or** (`thread_root_id IS NOT NULL AND thread_broadcast = true AND
deleted_at IS NULL`). A deleted broadcast reply leaves the timeline entirely (no tombstone there; the thread keeps its
tombstone, Q-027-5).

An `OR` across `thread_root_id` and `thread_broadcast` defeats the `(conversation_id, thread_root_id, id, …)` prefix on
MySQL / MariaDB (the plan falls back to every row of the conversation). Each query therefore runs as **two
index-friendly branches** merged in PHP (or `UNION ALL` in one statement), never as one `OR`:

| Query | Branch A (unchanged) | Branch B (new) | Merge |
| --- | --- | --- | --- |
| `findPage()` (newest / `before` / `after`) | `thread_root_id IS NULL`, `ORDER BY id`, `LIMIT n` | `thread_broadcast = true AND thread_root_id IS NOT NULL AND deleted_at IS NULL`, same bound and order, `LIMIT n` | merge by id, keep `n` (the `n+1` "has more" probe works on the merged list) |
| `findIdBefore()` | `MAX(id)` | `MAX(id)` | the larger |
| `findLatest()` | newest row | newest row | the larger id |
| `findLatestByConversationIds()` | `MAX(id) GROUP BY conversation_id` | same | the larger per conversation |
| `countUnreadByConversation()` | current SQL | same SQL with branch B's predicate | `SELECT cid, SUM(n) FROM (A UNION ALL B) GROUP BY cid` (one round trip) |
| `findCardHolders()` floor | unchanged (`thread_root_id IS NULL`): the window already includes replies | — | — |

Branch B uses `idx_nowo_chat_message_broadcast (conversation_id, thread_broadcast, id)`: equality on the first two
columns, range and order on `id`. Branch A keeps `idx_nowo_chat_message_unread`. Broadcast rows are few, so the row
lookups for `deleted_at` / `author_id` in branch B are cheap. `findPage()` also fetches the roots of branch B's rows in the
same query (`LEFT JOIN m.threadRoot r` + `addSelect`), so the presenter's context line never lazy-loads one root per row.

`findReplies()` (the thread), `latestReplyIds()`, `recentRepliers()` and `countReply()` are unchanged: a broadcast reply
is a reply. A placeholder root (import) and the retention purge are unchanged: a purged root takes its replies with it
(`ON DELETE CASCADE`), broadcast ones included (as today for every reply).

## Unread, mentions and notifications

A broadcast reply is **one channel message** and **one thread reply**, and every side effect runs once:

- **Activity and lists**: the unit `bump()`s the conversation (moves `last_message_at`), moves the author's channel read
  cursor onto it (`markReadUpTo()` + read times, as `store()`), and brings the conversation back to the lists of those
  who closed it (`reopenArchived()`). It also runs `storeReply()` (count, followers, the author's thread cursor).
- **Unread count**: +1 for every member except the author (branch B). Import read floor applies as for any row.
- **Thread badge**: the followers' "new replies" state on the root changes as for any reply (it is a different indicator,
  not a second notification). Reading the line in the channel does **not** move the reader's thread cursor in v1
  (Q-027-7); opening the thread does.
- **Mentions**: one `ChatMessageMention` row per person (one message), one `ChatMentionEvent`; reading the channel up to
  it marks the mention read (`markReadUpTo()` already covers every id of the conversation). Mentioned people follow the
  thread, as today. `@channel` / `@here` in a broadcast reply follow the channel's mention policy, as in a top-level message.
- **Realtime**: the same single `message` event to every reader (now with `threadBroadcast: true`); the client puts it in
  the timeline **and** in an open thread. `message_updated` for the root and `thread` for the followers, as for a reply.
  No new event type.
- **Web Push and digest**: `ChatNotifier::messageCreated($message, [], null)` — every reader of the conversation (minus
  the author) instead of the followers only. One `DeliverChatPushMessage` per message holds each recipient once, so a
  follower who is also a member gets one push. `isSilenced()` (muted, already read past it) applies as today. The push
  title stays the channel's ("#ops · Ana"); the click URL opens the conversation.
- **Events**: one `ChatMessageSentEvent` and one `ChatThreadReplyEvent` (as for a reply; no extra event).
  `ChatMessage::isThreadBroadcast()` and `ChatMessageView::$threadBroadcast` let listeners and webhooks tell it apart.
- **No automatic reply** answers a broadcast reply (a reply is never auto-answered).

## Edit, delete, undo-send and toggling

- **Edit**: unchanged rules (author, 15-minute window, `ChatVoter::EDIT`). One row, so one edit updates both places;
  `message_updated` carries `threadBroadcast` and clients repaint the timeline line and the thread line.
- **Delete**: unchanged rules. The tombstone leaves the timeline (branch B filters `deleted_at`), stays in the thread as
  a reply tombstone, and the root's count drops (`countReply(-1)`). `message_updated` (deleted) tells clients to remove
  the timeline line. The unread counts and the list preview follow from the queries. Moderator deletes and GDPR erasure
  behave the same way.
- **Undo-send**: ChatKit's web UI has no undo-send. the desktop client's outbox (client-side, before the server has the
  message) keeps `broadcast` on the pending reply; *Undo* of a discard restores it; a retry sends the same
  `Idempotency-Key` with the same flag. Once sent, "undo" is a delete (above).
- **Idempotency**: the request hash gains `'broadcast'` only when the flag is true (`['thread', root, body, (files),
  'broadcast', (origin)]`), so a 2.41 key replayed across the upgrade still matches, and the same key with a different
  flag is `422 idempotency_mismatch`.
- **Toggling after send: not in v1** (Q-027-4). No edit changes the flag. The client API `PATCH …/messages/{m}`
  **refuses** a `broadcast` field (`422 unsupported_field`, the 2.5 unknown-field rule; corrected after audit ZPN-6);
  the web `PATCH` and `ChatMessaging::edit()` do not read it (the edit happens, the flag stays).
  Reason: a later toggle would change unread counts, notifications and the timeline order retroactively.

## Search, export and personal data

- **Search**: one row, one hit (no duplicate). `ChatMessageSearchHit` gains `threadBroadcast` (true only on those rows;
  the API's hit shape gains the field only when true). Opening a hit opens the thread at the reply, as for every reply
  (`threadRootUuid` set) (Q-027-12). The retention cutoff by root date is unchanged.
- **Personal data export** (`ChatPersonalData`): an authored broadcast reply gains `"thread_broadcast": "true"` (only on
  those rows, so other rows keep their shape). Erasure: unchanged (tombstone, the flag stays and the line leaves the timeline).
- **Host read model** (`ChatQuery::page()` / `ChatMessageView`, B5): the timeline page follows the new queries;
  `ChatMessageView` gains, as its last constructor parameters, `public bool $threadBroadcast = false` and
  `public ?ChatThreadContextView $threadContext = null` (`rootUuid`, `authorPublicId|null`, `excerpt|null`, `deleted`;
  public ids only, like the rest of the view; set only on broadcast replies). `ChatMessageView::of()` fills both, so
  events (`ChatMessageSentEvent` listeners), `ChatQuery` and the host ports see what the client API sees.
- **Trash and purge (B4)**: a channel moved to the trash (2.40) hides its broadcast replies with the rest of the
  conversation; its purge deletes each broadcast reply once (one row: its files, mentions, reactions and links once).
  The GDPR export lists an authored broadcast reply once (one `messages` entry, with `thread_broadcast: "true"`), never as
  a timeline message plus a reply.
- **Files panel, links panel, saved, message info**: unchanged (they already include replies). Message info of a
  broadcast reply reads the channel's read cursors like a timeline message.

## Import mapping

`ChatImportMessage` gains `public bool $broadcast = false` as its **last** constructor parameter (named-argument safe).
The host maps the source's "also sent to the channel" reply (`subtype: thread_broadcast`, with a parent) to
`threadParentExternalId: <parent>, broadcast: true`.

- Honoured only on a reply; on a top-level message it is ignored (that message is in the timeline anyway).
- A reply whose parent is not imported yet gets the placeholder root as today; the flag is set on the reply. In the
  timeline its context line reads "Original message not imported" until the parent fills the placeholder.
- **Re-import marks existing rows (B2)**: an idempotent re-run (or a later delta) that sends `broadcast: true` for a reply
  already imported finds it by its import key (the `(scope, source, external id)` mapping) and **sets** the flag on that
  row; it never creates a second row. Only `false → true`, only through the import facade, only on a live imported reply
  (a tombstone, an erased row or a top-level row is left as it is). `broadcast: false` never clears a flag. This is the
  single exception to "never changed after send" (D2). Under the house rules the chunk locks the existing message rows
  (by id, ascending, after the channel, the conversation and the guests: the chunk's existing order), reads the flag,
  `thread_root_id` and `deleted_at` again under the lock, then writes
  `UPDATE … SET thread_broadcast = true WHERE id = ? AND thread_broadcast = false`.
  The marked row enters the timeline at its own id position; it is at or below the import read floor, so it is read for
  everyone; no event, push or realtime publish (import rule); clients see it on their next load.
- No side effect: the import's rule holds (no event, push, unread, realtime); rows up to the import read floor are read,
  branch B included.
- The seal recomputes thread counters as today (a broadcast reply is a reply); the run report counts
  `broadcastReplies` as two numbers: `created` (new rows written with the flag) and `marked` (existing rows set
  `false → true`); rows already flagged count in neither.
- Edits and deletes after import: as for any imported reply (no edit; the mapped author may delete it, so it leaves both places).

## Contract

### Server-side PHP

- `ChatMessage`: `$threadBroadcast` column, `isThreadBroadcast(): bool`, `replyIn(ChatMessage $root, bool $broadcast = false)`.
- `ChatDraft`: `public bool $broadcast = false` (last). `ChatAttachments::postWith()` passes the draft's `origin` **and**
  `broadcast` through (fixes the latent `origin` drop).
- `ChatThreads::reply(…, ?string $origin = null, bool $broadcast = false)` (new last parameter). Throws
  `InvalidArgumentException('broadcast_not_allowed')` for a support conversation or while the option is off.
- `ChatVoter::THREAD_BROADCAST`; `ChatMessagingInterface::THREAD_BROADCAST = 'thread_broadcast'` for `can()`.
- New companion port `ChatMessageActionsWithBroadcastInterface extends ChatMessageActionsWithOriginInterface`:
  `replyInThread(…, ?string $origin = null, bool $broadcast = false)`; `ChatMessageMenu` implements it (Q-027-15).
- `ChatMessageView::$threadBroadcast` and `ChatMessageView::$threadContext` (new `ChatThreadContextView`: `rootUuid`,
  `authorPublicId`, `excerpt`, `deleted`), `ChatMessageSearchHit::$threadBroadcast`, `ChatImportMessage::$broadcast`.
- New optional host port `ChatChannelThreadReplyPolicyInterface::canReplyInThread(ChatUserInterface, ChatChannel): bool`
  (B1, Q-027-18), a companion of the channel source / write policy found with `Ports::companion()`.
- Import chunk counts (flat keys, as every other count): `broadcastCreated`, `broadcastMarked` (B2).
- Configuration: `nowo_chat_kit.message_menu.threads.broadcast` (bool, default `true`: offered whenever threads are
  on; Q-027-9). Runtime-settings aware like the other `message_menu` switches.

### Web API (`/chat/api`, dock and full page)

- `POST /conversations/{uuid}/messages/{m}/thread` body: `{body, attachments?: [uuid…], broadcast?: bool}` (both new,
  optional). `attachments` as on send (≤ 20 clean drafts of the caller in this conversation). `broadcast` must be a
  boolean (`422 invalid_broadcast` otherwise); `true` needs THREAD_BROADCAST (`422 broadcast_not_allowed`). Errors of
  files as on send: `409 attachment_not_ready`, `422 attachment_invalid`, `422 too_many_attachments`,
  `403 attachments_not_allowed`.
- `GET …/thread` gains `canBroadcast: bool` (the viewer's THREAD_BROADCAST on the root); the checkbox label uses the
  window's own title.
- Window config gains `threads.broadcast: bool` (offered by the server), so the pane knows before the first GET.

### Client API v1 (`/chat/v1`, the desktop client and other clients)

- `GET /me` → `features.threadBroadcast: bool` (`writes && threads && message_menu.threads.broadcast`, narrowed by
  `ChatClientFeaturePolicyInterface` like every feature). `features.threadAttachments` already exists (2.15.2).
- `POST /conversations/{uuid}/messages/{m}/thread` body: `{text, cards?, attachments?, broadcast?: bool}`.
  - absent or `false`: 2.41 behaviour;
  - `true`: `403 feature_unavailable` when a host feature policy withholds `threadBroadcast`; THREAD_BROADCAST
    (`422 broadcast_not_allowed`, also with the option off); `422 invalid_broadcast` for a non-boolean.
  - Response unchanged in shape: `{message, root, replayed}`; `message.threadBroadcast: true`.
- Message object (every list: messages page, thread, message, search, mentions, saved, pins, realtime `full` payload):
  - `threadBroadcast: true` — **only** on broadcast replies (absent otherwise, so other messages keep 2.41's shape);
  - `threadContext: {rootUuid, author: {name, publicId|null}|null, excerpt: string|null, deleted: bool, placeholder?: true}` — **only** on
    broadcast replies. `excerpt` is the root's viewer-neutral plain text (`search_text`), cut at 80 characters on a word
    boundary; `null` when the root is deleted, an import placeholder, a bot card, or holds any `#reference` token
    (typed cards included, Q-027-6). `placeholder: true` marks an import placeholder root.
    Computed **per reader, per request** (C2): a deleted root gives `deleted: true`, `author: null`, `excerpt: null`;
    a root whose author account is gone gives `author: null`; a guest author gives its guest name and `publicId: null`.
    The root is always in the same conversation as the reply, so a reader who may see the reply may see the root; a
    reader who may not see the conversation never gets the message at all. The author is never shown beyond what the
    root itself would show that reader.
  - `threadRootUuid` stays as today (set on every reply, broadcast or not).
- `GET /conversations/{uuid}/messages` (timeline page) **includes broadcast replies** at their own position and with the
  same cursor and paging as every message (C2): `before` / `after` ids, `limit`, `hasMore`. ChatKit orders the timeline by
  id, which is the reply's own `createdAt` order for live messages (imported rows keep spec 011's "ordering stays by id"
  rule). A client
  must place a message with `threadBroadcast: true` in the timeline **and** in the thread; a message with
  `threadRootUuid` and no `threadBroadcast` stays thread-only (2.41 rule).
- `GET …/thread` gains `canBroadcast: bool`; its replies carry `threadBroadcast` where set.
- Conversation objects: `unreadCount`, `lastMessage` (preview) and `lastMessageAt` now count/show broadcast replies.
- Realtime (`ids` mode, C1): the `message` / `message_updated` payload gains **only** `threadBroadcast: true` next to
  `threadRootUuid` and `deleted` on those messages (no excerpt, no author: the client fetches the message). The
  `message_updated` of a **deleted** broadcast reply still carries `threadBroadcast: true` (the flag stays on the
  tombstone), so a live client drops the timeline line without a refetch. `full` mode: the message object above
  (for a deleted one, `threadContext` is omitted). `thread` event unchanged.
- Notification preview (`GET notifications/preview/{m}`) of a broadcast reply carries the flag; no new route.
- All of the above is additive. OpenAPI (`docs/openapi/chat-client-v1.yaml`) gains the fields with `since: 2.42.0`.

**Old clients** (Desktop ≤ 1.1, a cached 2.41 dock): a timeline page now contains broadcast replies; they render as plain
lines (no context). Live, they route the `message` event by `threadRootUuid` to the thread only until reload. No data is
lost and nothing is counted twice (Q-027-10).

## Web UI

**Pane composer** (`thread-panel.ts`):

- A native checkbox under the reply box, before the send hint: `data-part="thread-broadcast"`, label "Also send to
  #ops" (channel) or "Also send to Bea" (direct). Shown only when `threads.broadcast` is offered and the thread's
  `canBroadcast` is true; unchecked on open and after every send; not remembered (Q-027-13). The send key and the
  counter are unchanged. `aria-describedby` names the effect ("Also posts this reply in #ops").
- The pending reply shows in the pane at once (as today); the timeline line appears from the server's answer or the
  realtime event (no optimistic timeline line).
- `422 broadcast_not_allowed` (C3): the pane drops the pending line, shows a calm inline notice "Not sent to the channel"
  (`chat.thread_broadcast_refused`, polite live region, no error styling), keeps the text and the files in the composer,
  unticks the box and hides it when a fresh `GET …/thread` says `canBroadcast: false`.
- In the pane a broadcast reply shows a small marker "Also sent to #ops" (`data-part="thread-broadcast-marker"`).

**Channel line** (`thread.ts` `renderMessage`):

- Above the body, a context row `data-part="thread-broadcast-context"`: the thread icon, "replied to a thread:" and the
  excerpt (or "Original message deleted" / "Original message not imported") as one button that opens the pane on the
  root's thread at this reply (as a `?message=<reply uuid>` link does since 2.41). Keyboard: a normal button in the
  line's tab order.
- The rest is a normal line: avatar, name, time, reactions, files, mentions, actions. A broadcast line always starts a
  new author group (Q-027-14). Menu: as a timeline message, with **Reply in thread** (opens the root's thread) and
  **Mark unread**, without **Pin**.
- `ThreadView.merge()` / `update()` and `dock.ts`: a message with `threadBroadcast` goes to the timeline (badge, list
  preview, sound — once) **and** to an open pane (`threadPanel.receive()`); a deleted one is removed from the timeline
  and tombstoned in the pane. The pane's `receive()` never plays a sound or counts.
- Translations: the six keys in **all seven** languages of the bundle (B6): `chat.thread_broadcast` ("Also send to
  %name%"), `thread_broadcast_hint`, `thread_broadcast_sent` ("Also sent to %name%"), `thread_broadcast_context`
  ("replied to a thread:"), `thread_broadcast_root_deleted`, `thread_broadcast_root_missing`; plus
  `thread_broadcast_refused` ("Not sent to the channel", C3) — seven keys in total.
- Light, dark and more-contrast themes through tokens; forced colours keep the context row's border.

## Files in the thread composer

- The pane's composer gets the channel composer's `AttachmentTray` (files button, hidden input, tray, drop on the pane,
  paste into the reply box). A drop on the pane goes to the pane's tray, a drop on the conversation to the channel's.
- Same endpoints: upload `POST …/conversations/{uuid}/attachments` (the draft belongs to the person and the
  conversation, as a channel draft), state polling `GET …/attachments/drafts`, remove `DELETE …/attachments/{a}`.
  The realtime `attachment` event (scan verdict) is routed to both trays; each tray only knows its own chips.
- Same limits: `maxBytes`, `maxPerMessage`, the allowed extensions, the person's draft quota (one pool per person and
  conversation, shared by both composers: Q-027-11), `pending_ttl_hours`.
- Same scan and quarantine: a reply is sent only when every file is `clean` (the tray waits, as the channel's does);
  `blocked` or `failed` files are shown and never sent; the server re-checks under the lock (`attachment_not_ready`,
  `attachment_invalid`).
- Same permissions: `ChatAttachmentPolicyInterface::mayAttach(ChatComposerScope)` with the conversation's scope (no
  thread field in v1: Q-027-16); the files button is hidden when it refuses, and the server refuses
  (`attachments_not_allowed`). The secret hand-off check runs before send, as in the channel composer.
- A reply may be files only (empty text), as a send.
- A broadcast reply with files shows them in both places (one message, one set of files). Forward stays refused for a
  message with files (v1 rule).

## Functional requirements

- **FR-001** `thread_broadcast` column and index as [specified](#data-model-and-migration); no backfill; UPGRADING
  "To 2.42.0" with the four dialects.
- **FR-002** `broadcast: true` on the web and client API thread reply routes, refused as [specified](#who-may-broadcast);
  absent / false is 2.41.
- **FR-003** A broadcast reply is in the thread and in the timeline; deleted, only in the thread (tombstone).
- **FR-004** Every timeline query of the [table](#timeline-queries-and-indexes) uses the two-branch form; no `OR`
  across the two columns.
- **FR-005** Unit of work: bump + author cursor + reopen lists (as a send) **and** count + followers (as a reply); one
  `announce()` with all readers for push; one `ChatMessageSentEvent`, one `ChatThreadReplyEvent`.
- **FR-006** No double count anywhere: unread, push, digest, sound, mention rows, events (tests per item).
- **FR-007** Edit updates both places; delete removes from the timeline and tombstones in the thread; the flag is never
  changed after send.
- **FR-008** `threadBroadcast` / `threadContext` in every presented message (web, client API, realtime `full`),
  `threadBroadcast` in `ids` payloads, search hits, personal data export, `ChatMessageView`.
- **FR-009** `features.threadBroadcast`, `canBroadcast`, window config `threads.broadcast`; config switch
  `message_menu.threads.broadcast`.
- **FR-010** Pane checkbox, marker, channel context row, menus and routing as in [Web UI](#web-ui).
- **FR-011** Files in the pane as in [Files in the thread composer](#files-in-the-thread-composer); the web thread route
  accepts `attachments`.
- **FR-012** `ChatImportMessage::$broadcast` mapped as in [Import mapping](#import-mapping), including the `false → true`
  re-mark of an existing imported reply (B2).
- **FR-015** Reply-only channels through `ChatChannelThreadReplyPolicyInterface` (B1): reply yes, broadcast no.
- **FR-016** `threadContext` per reader, never in push, digest, e-mail, preview or forward (B3, C2); `ids` realtime
  carries only the flag, also on a deleted broadcast reply (C1).
- **FR-017** `422 broadcast_not_allowed` after a stale `canBroadcast` keeps the composer's text and files (C3).
- **FR-013** `ChatAttachments::postWith()` carries `origin` and `broadcast`.
- **FR-014** Idempotency hash gains `broadcast` only when true.

## Concurrency

The broadcast path adds **no new lock and no new order**; it is the reply unit with the send's activity bump. House rules
(REQ-RUNTIME-003): no shared or locking read before an insert in the same unit except the documented channel-row share;
existing rows are locked by primary key and read again under the lock.

Order of the unit (unchanged positions, one new step marked *):

1. `Idempotency-Key` claim (savepoint insert on the unique `(user, key)`), first statement.
2. Channel rows, shared (`lockSharedTrashed()`, found before the unit): a trashed channel refuses (404). These rows are
   never upgraded later in the unit (no shared-then-exclusive on one row).
3. The conversation row `FOR UPDATE` through `bump()` (*: a broadcast draft takes the main-timeline branch of the lock
   loop, so `locks[id] = true`; the lock itself is the same `lockActivity()` row lock a reply already takes, now also
   moving `last_message_at` forward only). This is the first lock on that row in the unit, before any insert whose
   foreign key would take a shared lock on it.
4. The root re-read under the conversation lock (`refresh()`): deleted meanwhile → `not_threadable`, nothing written.
5. Files (when any): ids by uuid without a lock, then `SELECT … WHERE id IN (…) ORDER BY id FOR UPDATE`, each re-checked
   (clean draft of the author here) — as 2.14.1.
6. Insert the message (flag set), mentions, links; `countReply(+1)` (one atomic `UPDATE` on the root);
   `storeReply()` (thread-read claims by savepoint insert); `store()` effects (participant claim, `markReadUpTo`, read
   times, `reopenArchived()`).

Races:

- **Broadcast vs root delete**: the delete locks the conversation first; whichever commits first wins: a delete first →
  `not_threadable`; the reply first → the delete then sees `thread_reply_count` including it (2.38.1 rule).
- **Broadcast vs reply delete / edit**: both take the conversation lock and re-read the message; nothing new.
- **Broadcast vs channel delete / archive**: as every write (spec 025): trashed → 404; archived meanwhile → the voter
  refused before the unit or the next request is `read_only`.
- **Broadcast vs mark read / mark unread**: the read cursor only moves forward (`markReadUpTo`), the author's own
  cursor and another reader's never cross; unread counts are exact (`testClientApiUnreadCountersOfTwoSenders` extended).
- **Same key twice** (two tabs, Desktop retry): the claim serialises them; the second replays; a different flag is
  `idempotency_mismatch`.
- **Import**: the chunk unit's lock order is unchanged (channel, conversation, guests); the flag is one more column of
  the insert. Marking an existing imported reply (B2) locks its row after those (`FOR UPDATE` by id, ascending), reads it
  again under the lock and updates it with a guarded statement; a native delete of that reply racing the chunk takes the
  conversation lock first, so the chunk either sees the tombstone (and leaves it) or the delete sees the flag (and the
  line leaves the timeline). Two runs of one channel are already serialised (`run_busy` / `channel_busy`).

`ConcurrentWritersTest` (two workers, MySQL 8.4, MariaDB 11.4, PostgreSQL 16) gains: broadcast replies against root
deletes; broadcast replies and plain sends of one channel at once (activity, unread counters of two senders, no
deadlock); the same key with two flags; broadcast reply with files against a file remove.

## Worker mode (FrankenPHP)

- No new service state: the flag lives on the entity, the option is plain configuration (not a runtime setting), the voter and
  `ChatThreads` stay stateless.
- The roots fetched for context lines come with the page's query (`addSelect`), never from a memo; the presenter's
  existing primes (avatars, badges) are per call and reset as today.
- Bulk DQL paths that touch the column (none new) follow `ChatKitManagedRows`; after a delete the managed entity is
  refreshed under the lock, so a worker never answers a stale flag or a stale deleted state.
- The 2.41 front end keeps no global state for the checkbox (per pane instance).
- `FRANKENPHP-WORKER-AUDIT.md` gets a row; `ChatThreadsWorkerTest`-style test: two requests in one kernel, a broadcast
  then a plain reply, no flag leaks.

## Security

- **Authorization**: THREAD_BROADCAST on the server for every write path (web, client API, host port); the UI hint is
  never trusted. The client API's ZCG-I4 check (the root's conversation is the authorised one) stays before the voter.
- **No privilege gain**: broadcasting needs the same right as posting in the conversation; a person who may reply but
  not post (a host reply-only channel, B1) is refused, never downgraded.
- **Context line leaks**: `threadContext` is built from the root of the **same** conversation the reader is presented
  (same visibility); the excerpt is the viewer-neutral `search_text` (no #reference titles resolved for someone else, no
  card bodies: cards give `null`), so it never shows more than the root itself would. A root the reader cannot see does
  not exist (same conversation). Deleted / placeholder roots expose nothing.
- **Context stays inside the conversation (B3)**: `threadContext` and its excerpt are computed only when a reply is
  presented in its own conversation to someone who may read it. They are never part of a Web Push payload, a digest, an
  e-mail or a notification preview (those keep their 2.41 text: the reply's own body under `push_preview`, or the
  generic line). A forward copies the reply's text only: the copy is a new top-level message without `threadContext`
  (excerpt never travels). A quote is the reply's text put into a composer by the client; no context is added. So a
  private channel's root text never reaches a non-member through a broadcast.
- **Notification fan-out abuse**: broadcasting reaches every member, like a top-level message; it spends the same send
  budget (`nowo_chat_send_*` limiter, client `BUDGET_SEND`) once. `@channel` / `@here` follow the mention policy.
- **Files**: unchanged trust boundary: mandatory scan, quarantine, ownership and conversation checks under the lock;
  no new download path. Drafts from one composer cannot be sent by another person (author check).
- **Idempotency**: the flag is part of the hash; a replay cannot turn a plain reply into a broadcast.
- **Input**: `broadcast` strictly boolean; unknown values refused; no new free-text field.
- **Import**: the flag is host-supplied through the host-only facade; no HTTP surface.
- **Audit**: no new audit event. (The first draft added `broadcast` to `ChatClientApiWriteEvent`'s context; not built in
  2.42: the event's shape is unchanged.)
- REQ-SEC-006 (look-alike users): no new user-column comparison; branch B reuses the exact comparisons of the unread SQL.

## Out of scope

- Toggling the flag after send (Q-027-4), pinning a broadcast reply (Q-027-8).
- Broadcast in support conversations (Q-027-2), from bot cards or automatic replies.
- Cards and composer actions in the pane (Q-026-5 stays).
- A draft for the pane's reply box (2.41 rule).
- A thread-specific attach policy field (Q-027-16).

## Questions and decisions

| # | Question | Recommendation |
| --- | --- | --- |
| Q-027-1 | Column shape? | `thread_broadcast BOOLEAN NOT NULL DEFAULT FALSE` + index `(conversation_id, thread_broadcast, id)`. No backfill; safe during a rolling deploy. Not a nullable `broadcast_at` (no information), not an `in_timeline` column (backfill, unsafe default). |
| Q-027-2 | Support conversations? | Not in v1 (`422 broadcast_not_allowed`): a timeline message drives the support status machine. |
| Q-027-3 | Direct conversations? | Yes, "Also send to {name}". |
| Q-027-4 | Toggle after send? | No in v1. No edit changes the flag; the client API edit refuses a `broadcast` field (`422 unsupported_field`), the web edit does not read it (ZPN-6). |
| Q-027-5 | A deleted broadcast reply in the timeline? | Removed from the timeline (no tombstone there); tombstone in the thread as any reply. |
| Q-027-6 | What does the context line show? | "replied to a thread:" + an 80-character plain-text excerpt of the root (`search_text`); null for a deleted, placeholder, bot-card or card-holding root. |
| Q-027-7 | Does reading the line in the channel move the thread cursor? | No in v1; the channel read marks its mentions read; opening the thread moves the thread cursor. |
| Q-027-8 | Pin a broadcast reply? | No in v1 (replies are never pinned). |
| Q-027-9 | Configuration? | `message_menu.threads.broadcast`, default `true` (on whenever threads are on); `features.threadBroadcast` in the client API, deniable by the feature policy. |
| Q-027-10 | Old clients? | Always include broadcast replies in timeline pages (additive field, no opt-in parameter); old clients show them as plain lines; the desktop client adopts `threadBroadcast` / `threadContext` in its next minor. |
| Q-027-11 | One draft pool for both composers? | Yes: drafts are per person and conversation; each tray sends only its own chips; the quota is shared. |
| Q-027-12 | Search hit of a broadcast reply? | One hit with `threadBroadcast: true`; it opens the thread at the reply, as every reply. |
| Q-027-13 | Checkbox state? | Unchecked on open and after every send; not remembered. |
| Q-027-14 | Grouping in the timeline? | A broadcast line always starts a new author group (it carries a context row). |
| Q-027-15 | Host port? | Yes: companion `ChatMessageActionsWithBroadcastInterface` (`replyInThread(…, broadcast: true)`), so the host application's agent tools can broadcast; no change to existing interfaces. |
| Q-027-16 | Thread field in the attach policy scope? | No in v1: the pane asks the same `mayAttach()` as the channel composer. |
| Q-027-17 | Import: flag on a top-level message, or a re-run with a changed flag? | Ignored on a top-level message. **Revised after the host application's review (B2)**: a re-import finds the imported reply by its import key and marks it `false → true` (never a duplicate, never `true → false`, import only, row locked and re-read); `broadcastReplies` counts `created` and `marked` separately. |
| Q-027-18 | Reply-only channels (the host application's system alert channels: reply in threads, no posting)? | Add the optional host port `ChatChannelThreadReplyPolicyInterface::canReplyInThread()` in 2.42: it grants THREAD when `canWrite()` refuses; THREAD_BROADCAST still needs `canWrite()`, so `canBroadcast` is false and `broadcast: true` is `422 broadcast_not_allowed`. Without the port, 2.41's rule (no reply). |
| Q-027-19 | MySQL / MariaDB hosts with the search FULLTEXT index (the column cannot be added online there: measured)? | Document the three ways in UPGRADING (maintenance window; drop the FULLTEXT index, `ALGORITHM=INPLACE, LOCK=NONE`, online index, `nowo:chat:search-index --force` with writes waiting during the FULLTEXT rebuild (corrected after ZPN-1: INSTANT stays refused); or an online schema tool, the only zero-block path) and choose by measuring the search rebuild; the new index always `ALGORITHM=INPLACE LOCK=NONE`. |

## Tests plan

- **PHPUnit unit**: `ChatMessage::replyIn()` flag and invariant; `ChatVoter::THREAD_BROADCAST` matrix (channel writable,
  read-only, archived, host announcement refused, trashed, direct writable / not, support, option off, threads off);
  `ChatThreads::reply()` hash with and without the flag; `ChatAttachments::postWith()` keeps origin and flag;
  presenter `threadBroadcast` / `threadContext` (deleted root → `deleted: true`, `author: null`, `excerpt: null`; gone
  author; guest author; placeholder, bot card, cards → null excerpt); client API row optional fields;
  `ChatMessageView::of()` fills `threadBroadcast` and `threadContext` (B5); push payload, digest and notification
  preview of a broadcast reply hold no excerpt or root author (B3); a forward of a broadcast reply has no
  `threadContext` (B3).
- **Reply-only channel (B1)**: a host channel whose `canWrite()` refuses and `canReplyInThread()` grants: the person's
  thread reply is accepted (201), `canBroadcast` is false, `broadcast: true` is `422 broadcast_not_allowed` with nothing
  written, `can(…, 'thread_broadcast')` is false, the pane hides the checkbox; without the port the reply is
  `403 read_only` (2.41).
- **Rights changed after load (C3)**: `canBroadcast` true, then the role is removed (or the option switched off, or the
  channel archived) before the send: `422 broadcast_not_allowed` (archived: `403 read_only`), nothing written; Vitest:
  the pane shows "Not sent to the channel", keeps text and files, unticks the box.
- **PHPUnit integration (MySQL 8.4, MariaDB 11.4, PostgreSQL 16, SQLite)**: the five timeline queries with mixed rows
  (top-level, plain replies, broadcast, deleted broadcast, import floor); `EXPLAIN` checks that branch B uses
  `idx_nowo_chat_message_broadcast`; unread counts (author excluded, look-alike exact comparisons); list previews; mark
  unread from a broadcast line; mentions marked read by a channel read; push recipients (one per person, muted,
  already read); digest once; events once; delete / edit updates; erasure; export field; import chunk with broadcast
  replies, placeholders and a resumed run; schema tool diff equals the UPGRADING SQL.
- **Import re-mark (B2)**: a re-run sending `broadcast: true` for an already-imported plain reply marks it (one row, no
  duplicate, report `marked: 1`, `created: 0`); a second identical run counts nothing; `broadcast: false` on a flagged
  row leaves it flagged; a tombstoned or erased imported reply is not marked; a top-level row is ignored; the marked
  row is in the timeline page and read for everyone; the guarded `UPDATE` touches only `false` rows; a concurrent native
  delete of that reply against the chunk (two workers, three databases) ends with the tombstone out of the timeline.
- **Trash, purge and export (B4)**: a channel with broadcast replies moved to the trash: they leave every list, count
  and search; restored: back once; purged: each reply row, file, mention and reaction deleted once (counts in
  `ChatChannelChangedEvent` / the purge report count the message once); the author's GDPR export lists each broadcast
  reply once.
- **Paging and realtime (C1, C2)**: timeline pages across a broadcast reply with `before` / `after` give every message
  once, in id order, `hasMore` correct; the `ids` payload carries only `threadBroadcast` (no excerpt, no author); the
  `message_updated` of a deleted broadcast reply carries `threadBroadcast: true`; `full` payload of a deleted one has no
  `threadContext`.
- **Migration (B6)**: a CI job applies the UPGRADING statements on MySQL 8.4 and MariaDB 11.4 to a table with and
  without the search FULLTEXT index (instant without it; the documented fallback with it; the index online), and on
  PostgreSQL 16 with `CREATE INDEX CONCURRENTLY`.
- **Controllers**: web `POST …/thread` with `broadcast` and `attachments` (codes: `invalid_broadcast`,
  `broadcast_not_allowed`, `read_only`, `not_found` trashed, file errors, `idempotency_mismatch`); client API same plus
  `feature_unavailable`, `features.threadBroadcast`, `canBroadcast`.
- **Concurrency**: `ConcurrentWritersTest` additions listed in [Concurrency](#concurrency).
- **Worker**: two requests in one kernel (no leaked flag or root).
- **Vitest**: `thread-broadcast.test.ts` (checkbox visibility and reset, request body, marker, context row and its button,
  routing of realtime events to timeline + pane, deleted broadcast removed from timeline, one sound / one badge);
  `thread-pane-attachments.test.ts` (tray, drop on pane vs conversation, paste, waiting for clean, blocked, the
  `attachment` event to both trays, files-only reply).
- **Playwright** (`demo/symfony8/e2e`): `thread-broadcast-242.spec.ts` (send with the box ticked, the line in the
  channel, click the context, edit and delete in both places, a second member's unread badge) and
  `thread-pane-files-242.spec.ts` (upload, scan, send, blocked file).

## Implementation notes (2.42)

Where the build (feat/thread-broadcast) settles what the draft left open or differs from it:

- **Mapping**: the bundle maps with PHP attributes (there is no XML mapping): `ChatMessage::$threadBroadcast`
  (`thread_broadcast`, default false) and the index attribute `idx_nowo_chat_message_broadcast`.
- **Export**: the personal-data export writes `thread_broadcast: "true"` (a string, like the export's other markers).
- **Context**: `threadContext.placeholder: true` on an import placeholder root; the excerpt is null as soon as the root
  holds a `#reference` token of any type (its title would depend on the reader).
- **Configuration**: `message_menu.threads.broadcast` is plain bundle configuration, not runtime-settings aware.
- **Reply-only members (B1)**: text replies only in 2.42 — files (uploads need SEND), reactions and edits still need
  the right to post.
- **Client API with the option off**: `broadcast: true` answers `422 broadcast_not_allowed` (as the web route);
  `403 feature_unavailable` is for a host feature policy that withholds `threadBroadcast`.
- **Audit event**: `ChatClientApiWriteEvent` is unchanged (no `broadcast` context).
- **Pane files**: the files button and tray (upload, scan, "send when ready", the realtime `attachment` states). Drop
  and paste are not built: the conversation's composer has neither (it never had); both composers would get them
  together in a later minor.
- **Files with a broadcast**: a reply with files may be broadcast like any other (one message, its files in both places).
- **Import counts**: flat `broadcastCreated` / `broadcastMarked`.
- **Online DDL (Q-027-19)**: on MySQL / MariaDB with the search FULLTEXT index the column cannot be added online
  (measured); UPGRADING documents the three ways. Corrected after the ZPN audit: INSTANT is refused even after the
  FULLTEXT index is dropped, so (b) is drop → `INPLACE, LOCK=NONE` → online index → search rebuild (which blocks writes
  while it builds); only (c) never blocks writes.
