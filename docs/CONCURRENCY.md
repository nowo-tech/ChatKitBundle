# Concurrency (REQ-RUNTIME-003)

How ChatKit stays correct when the same data is written at the same time: two users, two tabs, two workers, a retried
request.

## Table of contents

- [Write units](#write-units)
- [Write paths](#write-paths)
- [Conflict answers](#conflict-answers)
- [Side effects after the application's commit (2.20)](#side-effects-after-the-applications-commit-220)
- [Host options](#host-options)
- [Tests](#tests)
- [Accepted residual risk](#accepted-residual-risk)

## Write units

Every user action that writes runs as **one unit of work** through ChatKit's own runner:

- `ChatKitWrites::runRecovering()` wraps `ChatKitTransactionRunner`, which implements nowo-tech/transaction-contract's
  `TransactionRunnerInterface` on the chat manager.
- The chat manager is flushed inside the unit.
- Side effects run after the commit, never inside the unit: realtime publishes, events, Web Push and digests.
- After a failure the runner leaves no transaction open and repairs the nesting level (savepoint-aware), and the next
  request of the worker finds a healthy manager.
- ChatKit never resets, clears or flushes the host's entity manager: it writes only through its own private manager
  (2.0: the only mode).

## Write paths

| Path | Concurrency control (rule 4) | Retry |
|------|-------------------------------|-------|
| Send a message, buzz, system line | the conversation row is locked first (`lockActivity`, `SELECT … FOR UPDATE`), so lines of one conversation queue instead of deadlocking | the client resends a failed send |
| Edit, delete, pin | the conversation row lock, then the message; 2.38.1: a delete reads its time under the lock, so a reply committed first is never newer than its root's deletion; 2.32: a pin or unpin reads the message again under it (`FOR UPDATE`), so two pins at once post one line and keep the first pin time, and a message deleted meanwhile is not pinned (`not_pinnable`) | idempotent target state |
| React | conversation lock, then re-read under it; the insert goes through a savepoint on the unique `(message, user, emoji)` key | toggle re-read under the lock |
| Read cursor (`POST …/read`) | shared conversation lock, then the reader's participant row `FOR UPDATE` (1.35, audit TK-7); the cursor only moves forward | forward-only |
| 1.35 read times | inside the read / send unit, under the same locks; an advance within 60 s of the newest row's first time updates it | forward-only |
| 1.35 mark unread | shared conversation lock (exclusive when the participant row must be created), then the participant row `FOR UPDATE`; the read cursor moves back, the receipt cursor never | idempotent (same target cursor) |
| 1.35 save / unsave | savepoint insert on the unique `(user, message)` key; a save racing another keeps the first row; 2.38.1: the conversation row is locked first, so two saves of one message queue (no deadlock on MySQL / MariaDB), and the saved row is read again under it (a change another device committed meanwhile is seen) | idempotent `PUT` / `DELETE` |
| 2.25 import facade (`ChatImportInterface`) | every call takes the run's lease (one conditional `UPDATE`; a second call of the same run gets `run_busy` with `Retry-After` = `import.lease_seconds`); a chunk, a seal and a discard lock the channel row, then the conversation (`lockActivity`), and read the run's channel state again under them (a seal or discard committed meanwhile answers `channel_sealed`); mappings, rows and guests are read in one batch each under the locks; the unique keys `(scope, kind, container, external id)`, `(scope, source, run key)`, `(scope, source, external id)` and `(run, channel)` are the last line against a racing run; a channel another run is importing is refused (`channel_busy`); the chunk locks its guests' rows after the channel (ids ascending) and `eraseGuest()` locks the guest's row before reading its messages, so an erasure and a chunk never interleave (an erased guest is skipped as `unknown_guest`); reactions go in one savepoint each (a folding emoji collation drops the second one instead of failing the chunk) | a duplicate key rolls the unit back and runs it once more (it then finds the winner's rows), a second one or a transient storage failure is `conflict` (`CONFLICT_001`, `retryAfterSeconds`); the host resends the same chunk (idempotent by external id) |
| 2.39 import into an existing channel (`upsertChannel()` with a target, spec 024) | the rows are found before the transaction; the unit's first statements lock the channel rows (target and the key's previous channel, ids ascending, by id without reading them) and then the conversation, and only then reads them again (channels, conversation, the target's rules refreshed, the key's mapping `FOR UPDATE` by id, the run's row), so a racing run, a role, membership or archive change, or a message committed during the wait is seen under MySQL / MariaDB REPEATABLE READ; no locking read before an insert | a second run on the same target is `channel_busy`; a mapping moved meanwhile is `conflict` (the retry finds the rows again); a demotion is `target_forbidden`, a message `channel_has_native_messages` |
| 1.35 share read times off | the settings flush deletes the user's read times (`ChatReadTimesOptOutListener`, same transaction); a read racing it writes a row that stays hidden (it is older than the next re-enable) | idempotent |
| 2.19 ChatKit-owned channel: create | one unit; no lock: the unique `(scope_key, name_key)` key decides a race (the loser answers 409 `name_taken`); the conversation row, the rules, the line and the `Idempotency-Key` claim are written together | `Idempotency-Key`: a replay answers the first channel (2.19.1: 404 once the creator can no longer see it) |
| 2.19 channel settings, archive, leave, members, roles | the channel row `FOR UPDATE` first, then the conversation row (send locks only the conversation: no cycle); the actor's rights, the archived flag and the last-admin count are read again under the lock; a stale `version` is 409 `channel_conflict` | idempotent targets; add members with an `Idempotency-Key`: a replay writes nothing and reports the rules there now as `unchanged` (2.19.1); 2.19.1: settings of an archived channel are 409 `archived` |
| 2.21 channel join | the channel row `FOR UPDATE` first, then the conversation row; the `Idempotency-Key` claim, "already a member" and the `channel.join` decision (public, unarchived, in scope, reachable) are read again under the lock; an archived or private channel meanwhile is 404 | already a member: nothing written, the same answer; a retry with the same key waits on the lock, then replays |
| 2.19 channel import | one unit per channel; idempotent by key; a parallel run that wins the unique key makes the other skip the row (`concurrent_import`) | run the command again |
| 2.7 U1 upload | no lock and no transaction while the bytes travel to StorageKit (rule 9); then one unit: the conversation row lock, write access and the person's draft quota re-checked, a savepoint insert on the unique `(uploader, Idempotency-Key)`; a failed unit expires the stored copy | `Idempotency-Key` (optional on the dock, required on the API): a replay answers the first upload; a lost insert race answers the winner's row and expires its own copy |
| 2.7 C1 scan claim | `UPDATE … SET state='scanning', state_token=?, lease_until=?, scan_attempts+1 WHERE id=? AND attempts left AND (uploaded and due OR scanning with an expired lease)`: one worker per file | Messenger replay and the sweep are no-ops |
| 2.7 scan | outside any transaction and lock; StorageKit's bounded stream, closed in `finally` | |
| 2.7 C2 verdict | `UPDATE … WHERE id=? AND state='scanning' AND state_token=?`: a verdict whose lease was lost (file removed, lease taken over) is discarded; a retry goes back to `uploaded` with a backoff under the same guard | Messenger `DelayStamp`, then the sweep |
| 2.7 U2 send with files (2.14.1: and a thread reply with files) | the send unit's conversation lock first, then the files: their ids read by uuid (no lock), then `SELECT … WHERE id IN (…) ORDER BY id FOR UPDATE` by primary key, so InnoDB and PostgreSQL both lock them in id order like every other attachment writer (audit ZCO-I1; lock order conversation → attachments → message), each a clean draft of the author here, else the whole send is refused (`409 attachment_not_ready`, `422 attachment_invalid`) | the send's `Idempotency-Key` |
| 2.7 C3 remove / C4 block | the conversation lock, the row re-read `FOR UPDATE`, then a compare-and-set (`deleted`; `clean` → `blocked`); a draft a send attached meanwhile is left to its message; objects removed after the commit | idempotent |
| 2.7 files with their message | message delete, conversation purge and GDPR erasure mark the rows `deleted` in the same unit as the change; the retention purge marks them in its own statement just before the batch's message delete (audit ZCO-I3, fails toward deletion of data already due); objects removed after the commit (Messenger), the sweep removes what a lost message left | re-run safe |
| 2.7 sweep (`nowo:chat:attachments:sweep`) | each step its own statement or batch of 200 (fail exhausted scans, re-queue due ones, delete stale drafts, remove objects); a lock wait exits 75 (`CONFLICT_001`) | re-run safe |
| 2.12 upload to a host storage | as 2.7 U1: `put()` runs before the unit, outside any lock (rule 9); the attachment uuid is chosen first and handed to `put()`; a failed or lost unit calls `delete()` on the stored copy (a failing delete is logged, the copy is the host's) | as 2.7 U1 |
| 2.12 unfurl fetch (Messenger) | the host's fetch runs outside any transaction and lock; each card is a savepoint insert on the unique `(message_id, url_hash)`: a second worker, a replay or a racing *Remove preview* writes nothing (`false`). 2.13 (audit ZEU-v-I1): after its inserts the worker re-reads the message (`FOR SHARE` on PostgreSQL, so it waits for a delete or erasure that already tombstoned it) and drops its cards when it is gone; the erasure tombstones the messages before it deletes their cards | re-run safe |
| 1.24 mute / unmute (web, 2.13 client API) | one unit: the conversation row lock (`lockActivity`), then the caller's participant row claimed and changed; only the caller's row is written | idempotent target state (a retry mutes again from now) |
| 2.12 *Remove preview* | savepoint inserts of `removed` markers for the message's links first (a racing worker then loses the key), then one statement turns every card already written into `removed` (content dropped) | idempotent |
| 2.12 previews, shared files, link list, unfurl reads | read-only: no write unit, no lock (preview `render()` and storage `open()` outside any transaction) | — |
| 1.36 forward | every target checked first; one unit claims the `Idempotency-Key` (savepoint insert on the unique `(user, key)`), then (2.33) locks the ChatKit-owned target channel rows shared in id order and refuses one archived meanwhile, then locks the target conversations in id order, writes the comment and the copy of each, and (2.33) reads the source again under a **shared** row lock (`FOR SHARE`; MariaDB `LOCK IN SHARE MODE`) and refuses one deleted meanwhile (`not_found`). Shared, because each copy's foreign key to the source already holds a shared lock on its row: two forwards of one source asking for `FOR UPDATE` there would deadlock (audit ZOV-M1); shared locks do not wait for each other, and a delete (exclusive) waits for them or is seen | `Idempotency-Key` (required): a replay answers the first forward |
| 1.36 thread reply | the `Idempotency-Key` claim, the conversation row lock (as send, without moving its activity), then an atomic `thread_reply_count + 1` on the root. 2.14.1 (audit ZFP-I1): a reply with files then locks its drafts as 2.7 U2 does (by id, `FOR UPDATE`, the same `attachAll()` checks), so the order is conversation → root count → drafts, all under the conversation lock; every other writer of the conversation's attachment rows takes that lock first, so no cycle forms. One refused file refuses the whole reply | `Idempotency-Key` (required; covers the files) |
| 1.36 thread read | savepoint insert on the unique `(root, user)` key; the cursor moves forward in one statement | forward-only |
| 1.36 edit + revision | the conversation row lock, then the message is read again under it: the text another edit committed is the previous text; the revision insert and the prune happen in the same unit | the same text again is no edit |
| 1.36 send with `Idempotency-Key` | the key claim first in the send's unit | a replay answers the first message |
| Participant rows, direct conversations, channel conversations | unique keys and a savepoint insert; the loser re-reads the winner's row. 2.18.1: conversation lists create missing channel rows through the same path (`ChatService::channelConversation()`); a lost race whose row the caller's snapshot cannot read, a refusal or a transient failure leaves that channel out of that list only | — |
| Ticket numbers | a dedicated counter row with an atomic update | — |
| GDPR erasure | one unit for the whole erasure | — |
| `nowo:chat:purge` | small batches, each in its own statement or unit | re-run safe |
| 2.0 `deleteConversation()` / `purgeChannel()` | one unit on ChatKit's runner: the conversation row `FOR UPDATE` first, then children before parents; a concurrent purge of the same conversation waits on the lock and then finds no row (`false`, nothing written, no event). `ChatConversationDeletedEvent` follows ChatKit's unit; inside an outer host transaction it is a savepoint, so the deletion (and the event's facts) is durable only when the host commits | idempotent (`false` when gone) |
| 2.0 bulk DQL writes and the private manager | after each bulk DELETE / UPDATE, the managed instances of deleted rows are detached and those of updated rows read again (`ChatKitManagedRows`); the manager is never cleared, so a worker without kernel reset never answers a deleted row | — |
| 2.0 `markMentionRead()` / `markMentionsRead()` | one unit; `UPDATE … SET read_at WHERE id IN (…) AND read_at IS NULL` on the user's exact rows, so the first read time wins and a concurrent mark counts nothing twice | idempotent |
| 1.37 message search (page, API, palette) | read-only: no write unit, no lock | — |
| 1.37 `search_text` (audit VA2-1) | written by the entity with the text it derives from, in the same unit of work as send, edit, delete and GDPR erasure (no extra statement, no extra lock); the full-text index follows inside the database | — |
| 1.37 `nowo:chat:search-backfill` | batches by id, one short connection-level transaction each (DBAL only: no entity manager flushed, cleared or reset); `UPDATE … WHERE search_text IS NULL`, so a concurrent send or edit always wins; a lock wait timeout, deadlock or `lock_timeout` rolls the batch back and stops with `CONFLICT_001` (exit 75), the batches before it kept | `--after-id` resumes; re-run safe |
| 1.37 `nowo:chat:search-index --force` | one DDL statement outside any transaction (`CREATE INDEX CONCURRENTLY` cannot run in one; MySQL commits DDL itself); a lock wait timeout, deadlock or `lock_timeout` stops it with `CONFLICT_001` (exit 75): no usable index was built; on PostgreSQL an INVALID index may remain until `--force` runs again, which drops it before building (if that build fails too, no index is left); PostgreSQL search keeps working without it (slower), MySQL / MariaDB search needs it | re-run safe |
| 2.6 send with typed cards | `canShare()` of every card is asked **before** the unit (REQ-RUNTIME-003 rule 9: no host call under a lock); the send unit is then the plain send's (conversation row lock first). A refusal writes nothing. `ChatCardSharedEvent` after the commit | the client resends (with its `Idempotency-Key`: a replay) |
| 2.6 edit of a message with cards | as edit: the cards are the stored message's (read before the unit), never asked again; the text is compared under the conversation lock | the same text again is no edit |
| 2.6 card render | read-only, per request: no lock, no write; a card deleted, revoked or burnt between two requests is rendered as the host answers on the next one | — |
| 2.8 card update hint | read-only, no transaction or lock: the holders are read with `HINT_REFRESH` (a worker never sends a stale body), then `message_updated` per holder; a message deleted or edited meanwhile gets its own event. Called after the host's commit | the clients' next load (a failure is logged, never thrown) |

2.6 typed cards (spec 259): a message with cards is written by the same unit as any send, so a card send racing the
deletion of its conversation or of earlier messages queues on the conversation's row lock. `ConcurrentWritersTest`
races card sends against deletes (`testCardSendsAgainstDeletes`: every call answers, no deleted message keeps a card
token, every live card message is whole) and card reads against sends and deletes (`testCardReadsAgainstDeletes`: every
read answers, a deleted message never shows a card) with two worker processes. Revealing a one-time secret is a host
page (the host application) and never a ChatKit write: its race with a membership removal is the host's (the reveal checks live
membership), while ChatKit never memoises a card across requests (`ChatCardsWorkerTest`).

2.5 client API writes (send, thread reply, reactions, edit and delete of one's own message) are `ChatService`'s own units
of work, the dock's: the conversation's row is locked first (one lock order), the `Idempotency-Key` (scoped to the token
and the conversation) is claimed as the unit's first statement, so a retry racing its first attempt waits and replays
instead of writing twice (`ConcurrentWritersTest::testClientApiDuplicateSendsUnderRetry`). Reactions are set or removed
(not toggled) and read again under the lock, so two devices of one person never store two rows or flip each other
(`testClientApiConcurrentReactions`). The author's read cursor only moves forward (`markReadUpTo`), so two senders never
set each other's cursor back and unread counters stay exact (`testClientApiUnreadCountersOfTwoSenders`). All three run
with two worker processes on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 in CI. A lock conflict answers `409`
`CONFLICT_001`: nothing was written, retry with the same key.

2.30 client API markers: `POST …/messages/{messageUuid}/unread` runs `ChatMessageActions::markUnreadFrom()` (the
participant row read again under `PESSIMISTIC_WRITE`) and `POST …/thread/read` runs `ChatThreads::markRead()` (one guarded
`UPDATE … WHERE last_read_reply_id < :reply`), the dock's own writes. Two devices at once never lose an update and never move
a thread cursor back (`testClientApiMarkUnreadAgainstReadsOnTwoDevices`, `testClientApiThreadReadOnTwoDevices`, two worker
processes on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 in CI). A client card action claims its `Idempotency-Key` (scoped to
the token and the conversation) in ChatKit's unit of work before the host's handler runs, as the dock's: a retry racing its
first attempt waits on the key and answers `replayed: true` without a second run.

2.32 client message tools: `PUT|DELETE …/save` and `POST|DELETE …/pin` claim the `Idempotency-Key` (scoped to the token and
the conversation) as the first statement of the service's own unit (`ChatMessageActions::markSaved()`,
`ChatService::pinWith()`); with a key the unit always runs, so a retry after a lost answer replays and never undoes a later
change from another device. Save keeps the savepoint insert on the unique `(user, message)` key (never two rows) and,
since 2.38.1, locks the conversation's row first: two saves of one message queue there instead of deadlocking on the
shared locks their duplicate checks took on rows earlier unsaves left (MySQL / MariaDB, `409` before); pin
reads the message again under the conversation's row lock. `ConcurrentWritersTest::testClientApiPinsOfTheSameMessagesAtOnce`
and `testClientApiSavesOfTheSameMessageAtOnce` race two workers on MySQL, MariaDB and PostgreSQL. Info, history, the
Saved list, pins and links only read.

2.33 client forward: `POST …/forward` goes through `ChatForwarder` (the row above) with the `Idempotency-Key` scoped to the
token, the request's context and the source conversation; the send budget is spent once per target before the unit.
Lock order: idempotency claim, owned channel rows (shared), target conversations (id order), the copies' inserts (their
foreign keys take a shared lock on the source row), the source row (shared). Only shared locks are taken on the source,
so concurrent forwards of one source into different conversations never wait for each other (audit ZOV-M1: an exclusive
lock there deadlocked them on MySQL and PostgreSQL). Channel writers lock the channel row before the conversation, so a
forward and an archive never form a cycle; a delete of the source locks its conversation, then updates the message
(exclusive), which waits for the forwards' shared locks or is seen by them.
`ConcurrentWritersTest::testClientApiForwardsAgainstDeletesOfTheSource` (forwards against deletes of their sources) and
`testClientApiForwardsOfOneSourceIntoDifferentConversations` (two workers, one source, two targets) run on MySQL,
MariaDB and PostgreSQL: every call answers. `GET forward-targets` only reads.

2.34 the person: a person without a settings row gets one with the defaults first, in its own short unit **before** the
write's unit (a savepoint insert; when another request inserted it first, the unique key refuses this one quietly and
that row is used). Then status, automatic reply, settings and sidebar writes run in one unit: the `Idempotency-Key`
claim, then the person's existing settings row read with `FOR UPDATE` (`ChatUserSettingsRepository::locked()`, and
`mergeSidebarState()` for the sidebar, the dock's route included), then the change, flushed at the end. The unit never
locks a missing key: on MySQL/MariaDB a `FOR UPDATE` of a missing unique key takes a gap lock, and two first writes that
both inserted after it deadlocked (audit ZOW-M1; the dock's sidebar route had that path since 2.26). Only the changed
columns are written, and two devices queue on the row, so neither change is lost. A write that fails or is refused
leaves the defaults row, which reads as the defaults. Quick reply writes through the client API take the same row lock
first, then count (add: the cap of 50 holds between client API writers; the dock's own form does not take the lock) or
read the quick reply
again `FOR UPDATE` (edit, delete: gone meanwhile is `404`). Values are checked before the unit, so a refusal never
leaves a half-changed row. "Close all read" claims its key, then locks the conversations in id order (the dock's
`archive()`); the candidates are read before the unit, as the dock's (a message arriving in between brings the
conversation back as usual). Buzz claims its key in the dock's buzz unit. Typing writes nothing.
`ConcurrentWritersTest::testClientApiDoubleAddsOfAQuickReply`, `testClientApiQuickRepliesKeepTheCapUnderARace` and
`testClientApiSettingsFromTwoDevicesLoseNothing` race two workers on MySQL, MariaDB and PostgreSQL.

2.35 pinned links: every add, change and removal (dock and client API) runs in one unit — the `Idempotency-Key` claim
first when keyed, then the conversation row locked `FOR UPDATE` (as the dock's add since audit FZ-L2), then the add
counts the links again (the cap of `links.max_pinned` holds between every adding writer) or the change / removal reads
the link again with a write lock (removed meanwhile: `404`, nothing written, no event). That read is a locking read of an
existing row under the conversation's lock, in a unit that inserts nothing. The count is a plain read on purpose: a
locking count takes shared gap locks on MySQL/MariaDB, and two first adds in neighbouring empty ranges (different
conversations, or different people for the quick reply cap) then deadlock on their inserts (audit ZOX-v-M1). The same
key twice writes once.
**Known limit (cap only).** On MySQL/MariaDB (REPEATABLE READ) a plain count sees the snapshot of the unit's first plain
read. The units lock first, so the count is current, except when the host's user class is mapped with inheritance: the
key claim then reads the user before the lock, and the cap of `links.max_pinned` (or of the quick replies) may be passed
by at most the number of concurrent writers. Nothing else is affected; PostgreSQL (READ COMMITTED) is not.
`ConcurrentWritersTest::testClientApiPinnedLinksKeepTheCapUnderARace`, `testClientApiDoubleAddsOfAPinnedLink`,
`testClientApiPinnedLinkChangesAgainstRemovals`, `testDockAndClientApiRemovalsOfAPinnedLink`,
`testClientApiFirstPinnedLinksOfDifferentConversations` and `testClientApiFirstQuickRepliesOfDifferentPeople` race two
workers on MySQL, MariaDB and PostgreSQL.

2.37 the agents' inbox (`POST support/inbox/{uuid}/status`, `/assign`, `/topic`, and the web's agent routes and
`ChatSupportInboxInterface`, which share `ChatSupportTickets`; since 2.37 the dock's resolve and reopen buttons too: a
ticket's button is `ChatSupportTickets::changeStatus()`, other support threads and `ChatMessagingInterface` lock the
row and read it again in `ChatService` the same way, and a resolve only resolves an open or waiting row, a reopen only
reopens a resolved one): each keyed change claims its key as the unit's first
statement, then locks the ticket's row exclusively (`lockActivity()`, FOR UPDATE by primary key: a record lock, no gap
lock), reads it again under that lock and decides on the fresh row; the bot line is an insert after the lock and no
other locking read runs before it, and no lock is upgraded (the shared re-read follows the exclusive lock of the same
row). Two agents assigning one ticket assign it once (one line, one event); a close and a reopen queue and both apply
(the ticket ends in the status of its last line); a status change and an assignment queue and neither is lost.
Assignment now has the keyed variant too. `ConcurrentWritersTest::testClientApiTwoAgentsAssignOneTicket`,
`testClientApiAgentsAssignDifferentTickets`, `testClientApiCloseAgainstReopen`, `testClientApiStatusAgainstAssign`,
`testClientApiTopicAgainstStatus` and `testDockResolveAgainstClose` race two workers on MySQL, MariaDB and PostgreSQL. The inbox reads take no lock.

2.36 own support tickets (`POST support`, `POST support/{uuid}/topic`, `/resume`, `/status`, and the dock's support
routes, which share `ChatSupportTickets`): each keyed write claims its key as the unit's first statement. Opening support
then inserts the new draft and its participant row with no shared or locking read before them (two new people never
deadlock on neighbouring index ranges). Every ticket change locks the ticket's row (`lockActivity()`), reads it again with a
locking read (`refresh(PESSIMISTIC_READ)`: never an older snapshot) and decides on that row: a draft another request opened
meanwhile is not opened twice (the ticket counter row is only locked by the unit that opens it, always after the draft's
row), a ticket an agent closed meanwhile is not reopened or continued (`422 read_only`), a status or assignee already set
writes nothing. "Continue" then reads the draft again under a shared lock (ticket first, then draft; a topic choice
locks the draft and then the ticket counter, never a ticket, so there is no cycle) and moves its messages only while it
is still the owner's draft. Two opens racing with different keys may each create a draft (no unique draft per person;
the newest is used). `ConcurrentWritersTest::testClientApiFirstTicketsOfDifferentPeople`,
`testClientApiTicketsUnderOneKey`, `testClientApiAndDockTopicsOfOneDraft`, `testClientApiReopensAgainstAnAgentsClose`,
`testClientApiResumesAgainstATopicChoiceOfTheDraft` and `testClientApiResumesOfDifferentPeople` race two workers on
MySQL, MariaDB and PostgreSQL.

2.31 client search (`GET search/messages`, `GET conversations?q=`) only reads: no lock, no transaction, no write. A message
edited or deleted while a search runs is found by its new text or not at all on the next page (each read checks the row
again).

2.28 client API `POST direct`: the `Idempotency-Key` is claimed and the conversation found or created in one unit of work.
The unique `direct_key` lets one of two racing requests create the pair's conversation (`201`); the other's unit is rolled
back whole, its claim too, and runs again on the winner's row (`200`). A retry racing its first attempt waits on the key and
answers its status. `ConcurrentWritersTest::testClientApiConcurrentOpensOfOnePair` and
`testClientApiConcurrentOpensUnderOneKey` run both with two worker processes on the three databases.

2.42 broadcast thread replies (spec 027): one row, written in the reply's unit under the existing lock order (the
channel row shared, then the conversation row `FOR UPDATE`, the root read again under it, then the files by id). A
broadcast reply also bumps the conversation and the author's read cursor as a send does, inside the same lock. The flag
is set on insert only and never updated afterwards (an edit does not touch it), so there is no lost update. The Slack
re-import marks an existing imported reply false to true under its row lock (`PESSIMISTIC_WRITE`, ascending ids, after
the conversation), read again under the lock, never cleared. Timeline reads use two index branches (`thread_root_id IS
NULL` and the `(conversation_id, thread_broadcast, id)` index) merged in PHP or with `UNION ALL`, never an `OR`.
`ConcurrentWritersTest::testBroadcastRepliesOfTwoPeopleInOneThread` and
`testBroadcastRepliesOfDifferentPeopleInDifferentConversations` race two workers on MySQL, MariaDB and PostgreSQL.

2.51 legal hold (spec 028): with a host hold service, each unit of the retention purge locks its conversations first (by
id), reads the messages again under the locks, asks the host once and then deletes. The trash asks under the channel's
and the conversation's locks, before `startPurge()`; `deleteConversation()` under the conversation's lock; a delete, an
edit and the removal of a file under the locks they already took. Two purge runs share the work, and none deletes what
the host names: the second reads the rows again under the lock. A purge and a delete of the same message serialise on the
conversation: the tombstone with its kept text, or the purged message, never a text lost in between. A hold committed
before a unit starts is honoured; one committed while the unit runs applies from the next unit on (at most one page of
500 messages, or one chunk of the trash). A failed question keeps its batch. Replacing a bot card asks under the
conversation's lock it already took. With a hold service, dropping link previews (*Remove preview*, the unfurl worker
after an edit) is one unit under that lock: keep, then drop; without one it is the single statement of 2.50. A preview a
worker stores while its message is being deleted is dropped with it and may not be kept.

2.51 lock order, for every unit of work that locks more than one kind of row: **the channel, the conversations by id, the
messages by id, then what hangs on them (files by id), and an import's run last.** An edit, a delete, a bot card update
and the removal of a sent file lock the message (a delete: its thread root too) right after the conversation and read it
again under that lock, with and without a hold service. The purge locks its page's conversations, with the one each
belongs to and its hidden one, and then the messages with their replies. `ChatPersonalData::erase()` reads the ids it is
going to change before its unit and then takes the same locks: the person's tickets and the ones assigned to them or
resolved by them, then every message they wrote, pinned, deleted or are mentioned in. The host's questions are asked while
these locks are held, without a time limit of ChatKit's.

Locks by id (`ChatKitRowLock::ids()`) go in pages of 500, in id order, and name the primary key on MySQL and MariaDB: with
a long list the optimizer may read the whole table or index, and a locking read locks every row it reads. Kept texts are looked up
by a plain read and deleted by primary key, and only when there are any: on MySQL and MariaDB a delete that finds nothing
locks the gap where it looked, and makes the inserts of other units wait.

Without a hold service `nowo:chat:purge` looks once, before its first unit and without a lock, for anything a hold kept, and
refuses if there is any. `deleteConversation()`, `purgeChannel()`, the discard of an imported direct conversation and
`ChatChannelTrash::purge()` look under the locks of the conversation. A run that finds nothing goes on as without the
feature: what another container with the service hides after that look had expired, and the run would have deleted it a
moment earlier. Two runs with `--without-holds` share the work as two runs with a service do, and an ordinary run beside
them refuses or finds nothing left.

Two purge runs never make two hidden conversations for the same one: both lock the conversation first, and its key is
unique.

2.51 import: the unit of `upsertChannel()` and `finish()` locks the run's row last and reads its state and lease owner
there. A call whose lease was taken over, or whose run was finished meanwhile, rolls back with `run_busy` or
`run_finished`.

2.4 client API: its only write is the read mark (`POST <prefix>/chat/v1/conversations/{uuid}/read`). It goes through
`ChatService::markRead()`, the same unit as the web UI. The participant row is locked (`PESSIMISTIC_WRITE`) and the
cursor only moves forward, so two devices never lose an update or move it back. A lock conflict answers `409` with
`CONFLICT_001` and `Retry-After`.

## Conflict answers

A lock conflict, deadlock, lock-wait timeout or serialization failure on a ChatKit route answers **409** with
`Retry-After` (`nowo_transaction_doctrine.conflict_response.status: 503` keeps 503). A unique key that another request
took first answers 409 `conflict`. Since 1.35 every conflict answer carries its code:

| Code | Meaning | Body | Headers |
|------|---------|------|---------|
| `CONFLICT_001` | nothing was committed: retry the same request | `{"ok": false, "error": "unavailable" \| "conflict", "code": "CONFLICT_001"}` | `X-Conflict-Code`, `Retry-After` (transient failures) |
| `CONFLICT_002` | part of the request committed: read again, do not repeat | `{"ok": false, "error": "unavailable", "code": "CONFLICT_002", "message": "…reload…"}` | `X-Conflict-Code`, no `Retry-After` |

Chat pages throw an `HttpException` with the same status and headers. The host's error page renders it, with the
original failure as previous. The code comes from `ConcurrencyConflict::$committed` and transaction-doctrine's `ConflictCode::forRequest()`.

**Request-level detection.** Since transaction-doctrine 1.6 the code also counts commits made earlier in the same
request: the request's `CommitMark` (taken at `kernel.request` with `commit_detection` on) goes through
`ConflictCode::forRequest()`. A conflict after any commit of the request answers `CONFLICT_002`, and
`ConflictResponsePolicy::headersFor()` then leaves out `Retry-After`.

## Side effects after the application's commit (2.20)

ChatKit's own unit commits before its side effects run. When the **application** wraps a ChatKit write in its own
transaction on the same connection (an MCP tool writing an audit row and a message together), ChatKit's unit is a
savepoint and its commit is not the real one. `defer_side_effects_to_commit: true` (opt-in, DBAL 4) then holds the side
effects (`Nowo\ChatKitBundle\Event\*` report events, realtime publishes, push / notification dispatch) until the
outermost transaction ends:

Never held, whatever the transaction state: the two decision events (`ChatChannelOpeningEvent`,
`ChatMessageForwardingEvent`, whose answer ChatKit reads) and the refusals and security signals
(`ChatChannelDeniedEvent`, `ChatClientApiDeniedEvent`), the download audit (`ChatAttachmentDownloadedEvent`) and the scan
alert (`ChatAttachmentScanOverdueEvent`). Every one implements
`Nowo\ChatKitBundle\Event\ChatImmediateEventInterface`, so a probing caller is seen even when the host's transaction
rolls back after the refusal. Held effects that became ready run at the next safe point: a ChatKit side effect outside a
transaction, `kernel.response`, `kernel.terminate`, `console.terminate` and a handled or failed Messenger message.

| How the transaction ends | Held side effects |
|---|---|
| Outermost `COMMIT` succeeds | Ready; they run at the next safe point (never from inside DBAL's `commit()`) |
| Outermost `ROLLBACK`, or the `COMMIT` fails | Dropped |
| `ROLLBACK TO SAVEPOINT` of the savepoint around the write | Dropped (only those held at that depth or deeper) |
| `RELEASE SAVEPOINT` | Handed to the parent level |
| Unknown savepoint rolled back | All dropped |
| Ended unseen (the lost-savepoint repair closes the connection; a new transaction begins) | Dropped |

Safe points: the next ChatKit side effect outside a transaction (ready ones first, in order), the main request's
`kernel.response`, `console.terminate`, a handled or failed Messenger message. The main `kernel.request` and
`kernel.reset` forget anything left (FrankenPHP worker mode with the kernel reset off: nothing crosses requests). A
held effect that fails is logged (exception class only) and the others still run. `ChatChannelOpeningEvent` and
`ChatMessageForwardingEvent` are decisions (a listener may refuse) and still run at once. The bookkeeping reads ChatKit's
connection only (the DBAL middleware of its private manager); savepoints named `nowo_chat_kit_*` are ChatKit's own and
ignored.

## Host options

- `nowo_transaction_doctrine.conflict_response.status` (409 / 503) and `retry_after`.
- `ChatConflictResponseFormatter` shapes the library responder's answer on `nowo_chat_api_*` routes, with the same body,
  code and header.

## Tests

- `tests/Database` runs two connections against MySQL 8.4, MariaDB 11 and PostgreSQL 16 (CI job `database`): concurrent
  writers, publish locks and ticket numbers.
- `tests/Functional/ChatLoadReadinessWorkerTest` checks that a lock wait or a unique violation answers 409 with the code
  and leaves the next request healthy.
- `tests/Unit/Http/ChatApiExceptionListenerStorageTest` covers each failure kind and its code.
- `tests/Database/ConcurrentWritersTest` (two worker processes, one database) also races the message menu against a
  sender, two saves at the cap, mark unread against reads, and the opt-out against reads.
- `tests/Integration/Service/ChatMessageActionsTest` covers saving the same message twice and repeated mark unread.
- 1.36: `ConcurrentWritersTest` also sends one forward from two workers under one key (one copy), concurrent replies
  in one thread (the count matches the replies) and concurrent edits of one message (every previous text is kept once).
- 2.6: `ConcurrentWritersTest` also races card sends against deletes and card reads against sends and deletes;
  `ChatCardsWorkerTest` grants and revokes a card every request on one kernel.
- 2.0: `ConcurrentWritersTest` also purges the same channel conversations from two workers at once (every call
  answers, nothing of them is left).
- 2.19 owned channels: no two-connection test yet (spec 010 T027, open). `tests/Integration/Channel/ChatChannelRacesTest`
  stages each losing side in one process (a key claimed meanwhile, a lost unique-key race on create and rename, a right
  or a scope lost before the lock, a lost import key; 2.21: a join retried with the same key, joined meanwhile,
  archived before the lock); the database matrix runs it on MySQL, MariaDB and PostgreSQL.
- 1.37: `tests/Database/MessageSearchDatabaseTest` also runs the backfill while a second session holds a row of the
  batch: `CONFLICT_001` after the one-second wait, the first batch kept, the next run completes. It builds the search index while a second session holds a write lock on
  the message table (MySQL 8.4, MariaDB 11.4, PostgreSQL 16): the command answers `CONFLICT_001` after the one-second
  lock wait, no usable index is built (PostgreSQL may keep an INVALID one until the next `--force` drops it), and the connection builds
  the index on the next try.

- 2.13: `tests/Database/UnfurlErasureRaceTest` (two sessions, MySQL 8.4, MariaDB 11.4, PostgreSQL 16, DBAL 3 and 4): a
  tombstone committed while the host fetches a link card leaves no card row. `ChatClientApiConversationToolsTest`
  mutes and unmutes through the client API (the caller's row only, idempotent). `tests/Database/ClientApiMuteLockTest`
  holds the conversation lock from a second session: the client API mute answers `409 CONFLICT_001` and writes nothing
  (audit ZEY-I3).

- 2.51: `tests/Integration/Hold/ChatHoldProcessRaceTest` (two processes on the database matrix): two purges at once never
  delete a kept row, a purge racing a delete loses no kept text, and a hold placed between two units stops the rest. An
  erasure racing a delete or an edit leaves no text, an erasure racing a purge ends in no deadlock (the person's own
  ticket included), and two restores at once keep a text once.
  `ChatImporterSweepTest` covers a call that outlived its lease.

- 2.7: `tests/Database/AttachmentRacesTest` (two sessions, MySQL 8.4, MariaDB 11.4, PostgreSQL 16, DBAL 3 and 4): a
  verdict after the file was removed is discarded, a second worker never scans a file twice, a late verdict after a
  lease takeover is discarded, a send waits for the conversation and refuses a file removed or blocked meanwhile
  (nothing written), a draft-only remove after the send changes nothing, and the sweep exits 75 under a held row lock
  and completes on the next run. `ChatAttachmentsWorkerTest` runs uploads, scans, sends and downloads for 300 rounds on
  one kernel.

## Accepted residual risk

- **2.7: the draft quota (`max_pending_per_user`) is a soft cap across conversations.** It is re-checked under the
  conversation's lock, so two uploads of one person into two conversations at the same moment may both pass (one over
  the cap). No file is served unscanned either way.
- **2.7: a reader whose membership ends between the check and the end of a stream keeps the bytes already sent**; every
  new request is checked again. A file blocked after a download cannot be recalled.
- **2.7: a draft remove that loses the race to a send answers success** (audit ZCO-I2): the file was sent with the
  message and stays there; the composer shows it on its next refresh. Data stays consistent.
- **2.7: no content dedup.** The same file sent twice is stored twice (one row, one object keeps deletion simple).

- **1.37: a first MySQL / MariaDB FULLTEXT index blocks message writes while it builds** (InnoDB rebuilds the table).
  Hosts build it in a maintenance window or with an online schema tool; see UPGRADING.md. PostgreSQL builds it
  `CONCURRENTLY`.
- **`message_menu.save.max_per_user` is a soft cap.** Two saves that race at the limit may both pass. No data is lost
  or duplicated: the unique key still holds, and the user is at most a few rows over the cap.
- **Recipients are cached for 30 s.** Someone who just lost access may still receive realtime events of the
  conversation for up to 30 s. Every API read checks access again (see `ChatRecipients::forget()`).
