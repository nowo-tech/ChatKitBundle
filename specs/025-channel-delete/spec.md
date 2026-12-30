# Feature specification: delete a channel into a restorable trash (2.40.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.40.0, unreleased)
**Request**: channel delete with a restorable trash (design D1–D10 accepted on 2026-12-23). **Builds on**:
[spec 010](../010-chatkit-owned-channels/spec.md) (owned channels), [spec 011](../011-import-api/spec.md) and
[spec 024](../024-import-into-channel/spec.md) (import mappings, hidden channels). **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#channel-delete-and-trash-240)

## Table of contents

- [Summary](#summary)
- [Design decisions](#design-decisions)
- [User scenarios](#user-scenarios)
- [Contract](#contract)
- [Functional requirements](#functional-requirements)
- [Concurrency](#concurrency)
- [Out of scope](#out-of-scope)
- [Questions and decisions](#questions-and-decisions)
- [Tests plan](#tests-plan)

## Summary

A ChatKit-owned channel could be archived for everyone, but never deleted: a channel created by mistake, or one that
is no longer needed, stayed in Explore and in search forever. 2.40.0 adds **Delete channel** to *Channel settings*.
The channel goes to a trash, where its admins and the scope's moderators can restore it for `channels.trash_days`
(30 by default). After that the daily `nowo:chat:purge` deletes it for good, with its messages and their files.

A deleted channel disappears at once for everyone: the sidebar, the lists, Explore, search, mentions, saved messages,
unread counts, every client API read and every write. Nobody is notified. Open docks close its window. Its name and
its import keys are freed, so a new channel or a new import can use them. A restore takes the name back, or the first
free `name-2`, `name-3` …, and binds the import keys again only where nobody took them meanwhile.

## Design decisions

| # | Decision |
| --- | --- |
| D1 | Only the channel's admins and the moderators of its scope may delete it; deny by default, through the channel voter. For a private channel, a moderator must be a member of it (2026-12-23, Q-025-14). |
| D2 | The house modal confirms it; the person types the channel's name to enable **Delete**. |
| D3 | The channel and its messages go to a trash for 30 days, then they are purged. The same people may restore it. |
| D4 | The name and the import keys are freed at delete. A restore takes a new free name when the old one is taken and binds the keys again only where they are still free. |
| D5 | The GDPR export still includes the person's own messages of a channel in the trash until the purge; the erasure works on them too. |
| D6 | The files of the messages are purged with them, StorageKit objects included. |
| D7 | Members see the channel vanish from the sidebar, lists, search, mentions, saved and unread counts. No notification. |
| D8 | Web first: no client API delete route yet, but a deleted channel is gone from every client API read. |
| D9 | Default or general channels and the host's alert channels cannot be deleted: a configuration list and a host port mark them; a clear code refuses. |
| D10 | The audit entry holds counts only (messages, members, files), no content. |

## User scenarios

- **US-01 (P1)**: Ana, admin of the private channel `ops`, opens *Channel settings* and chooses **Delete channel**. The
  modal says that everyone loses the channel at once and that it can be restored for 30 days; **Delete channel** stays
  disabled until she types `ops`. She confirms: the settings close, the window closes, and `ops` leaves every list.
  Luis, a member, has the channel open in another tab: its window closes and its row leaves his list; he gets no
  notification. Searching for one of its messages finds nothing.
- **US-02 (P1)**: Two days later Ana opens **Explore channels** → **Deleted channels**, sees `ops` ("can be restored
  until …") and chooses **Restore**. The channel comes back with its messages, members and settings; a channel line says
  that Ana restored it.
- **US-03 (P1)**: Meanwhile Bea created a new channel `ops`. Ana's restore brings the old one back as `ops-2` and says
  so.
- **US-04 (P1)**: Luis (member, not admin) sees no **Delete channel**; the route answers `403 manage_forbidden`. Bea,
  outside the private channel, gets `404 not_found`. A moderator of the scope may delete and restore it; the channel
  line does not name the moderator.
- **US-05 (P1)**: The host's `general` channel and a project's alert channel show no **Delete channel**; the route
  answers `409 channel_undeletable`. Archiving them still works.
- **US-06 (P2)**: After 30 days the daily purge deletes the channel, its messages, their files and every row that
  hangs on them, in bounded units. The audit log keeps one entry with counts only.
- **US-07 (P2)**: Luis asks for his data while the channel is in the trash: his own messages of it are in the export;
  an erasure erases them as any other message.

## Contract

**Web routes** (the dock; same session, CSRF and access rules as the other channel routes; a channel the caller cannot
see answers `404 not_found` before the body is read):

| Route | Body / query | Answer | Errors |
| --- | --- | --- | --- |
| `DELETE /chat/api/channels/{uuid}` | `{name}` (the name typed again) | `{deleted: {uuid, deletedAt, purgeAt}}` | `403 manage_forbidden`, `404 not_found`, `409 channel_undeletable` / `channel_busy` (an import is writing it), `422 name_mismatch` |
| `GET /chat/api/channels/trash` | `?scope=&limit=` (1–100, default 50) | `{channels: [{uuid, name, visibility, scope, deletedAt, purgeAt}]}` (newest deletion first; only the channels the caller may restore) | — |
| `POST /chat/api/channels/{uuid}/restore` | — | `{channel, renamed}` | `404 not_found` (unknown, not in the trash, past its purge time, or not the caller's to restore), `409 channel_conflict` (a name or an import key kept being taken during the restore) |

The channel view gains `permissions.delete` (web and client API payloads; `false` for an undeletable channel). The
dock configuration gains `channels.trashDays` and the endpoints `trash` and `restore`.

**PHP** (`ChatChannelsInterface`, host code and MCP tools): `deleteChannel($actor, $uuid, $confirmName, $origin)`,
`restoreChannel($actor, $uuid, $origin)`, `trashedChannels($actor, $scope, $limit)`, with the same rules and codes.
`ChatChannelDeletePolicyInterface::isUndeletable($scopeKey, $channelKey, $channelUuid)`: an optional companion of
`channels.policy` (detected with `instanceof`; an exception answers "undeletable").

**Configuration**: `channels.trash_days` (int 1–365, default 30), `channels.undeletable_names` (list, default `[]`,
compared as look-alikes).

**Events**: `ChatChannelChangedEvent` with the new changes `deleted` (`details`: `messages`, `members`,
`attachments`), `restored` (`renamed`, `importKeysRebound`, `importKeysDropped`) and `purged` (`messages`; actor
`null`, capacity `system`, the new origin `ChatChannelOrigin::System`); the purge also dispatches
`ChatConversationDeletedEvent`. Realtime: `channel_deleted` `{conversationUuid, channelUuid}` and `list` to everyone
the channel reached; a restore sends `list` and `conversation`.

**Schema**: `nowo_chat_channel.deleted_at` and `purge_started_at` (nullable datetimes) and the index
`idx_nowo_chat_channel_deleted`. A
channel in the trash keeps its name; its `name_key` becomes `-deleted-<uuid>` (no skeleton starts with `-`), which
frees the name in the unique key. Import mappings of a channel in the trash are parked under the kinds `trash_channel`
and `trash_was` (no schema change).

## Functional requirements

- **FR-CD-001 Who**: `ChatChannelVoter::DELETE` grants the channel's admins (a person rule with the admin role) and
  the scope's moderators (of a private channel: only those who are members of it; anyone else gets `404`), never for an importing or an undeletable channel; `ChatChannelVoter::RESTORE` grants the same
  people for a channel in the trash. A channel in the trash grants nothing else (no `SEE`, no `MANAGE`).
- **FR-CD-002 Confirmation**: the server compares the typed name, normalised like a channel name (trimmed, a leading
  `#` dropped), with the channel's name (case-sensitive); a mismatch is `422 name_mismatch`.
- **FR-CD-003 Undeletable**: a name of `channels.undeletable_names` (as a look-alike) or the host port marks a channel;
  a failing port answers "undeletable" (logged, class only).
- **FR-CD-004 Gone everywhere**: a channel in the trash is hidden like an importing one (`ChatChannel::isHidden()`):
  the channel port, the resolver, access checks, Explore, `channelsFor()`, `channelsOf()`, the client API (lists,
  unread totals, conversation, messages, members, search, mentions, saved), and every write route answer as for an
  unknown channel.
- **FR-CD-005 Name**: freed at delete. A restore takes the stored name when no other channel of the scope holds it as a
  look-alike, else the first free `name-N`.
- **FR-CD-006 Import mappings**: at delete, the channel's `channel` and `channel_was` rows are parked
  (`trash_channel`, `trash_was`; message mappings stay, under the conversation). A restore binds each parked key again
  when no `channel` row holds it, and drops it otherwise. The purge deletes them. A run targeting a channel in the
  trash is `channel_not_found`; a mapped channel deleted while a run waits is `conflict` (the retry finds the key free).
- **FR-CD-007 Restore**: until `deletedAt + trash_days`. The rules, the description, the visibility and the archive
  state come back as they were; a channel line ("restored the channel", the actor named unless a moderator) is added.
- **FR-CD-008 Purge**: `nowo:chat:purge` runs the trash first (its own window, not the retention window), bounded by
  `--max-batches` (one unit per 500 messages, thread replies first, then one unit for the channel and the rows that
  hang on it). Each unit locks the channel row again and stops when the channel was restored. Files are marked deleted
  in the unit; their StorageKit objects are removed after the commit (`nowo:chat:attachments:sweep` is the backstop).
  Idempotent: a run cut short continues where it stopped. The first unit marks the channel (`purge_started_at`):
  from then on it is never restorable and never listed, and the purge finishes it even if `channels.trash_days` was
  raised since.
- **FR-CD-009 Personal data**: the export reads messages by author regardless of the channel's state, so a channel in
  the trash is included until the purge; the erasure works on its rows. No new personal data is stored (who deleted
  the channel travels only in the event).
- **FR-CD-010 Audit**: `deleted`, `restored` and `purged` carry ids, enum values, counts and flags only.
- **FR-CD-011 UI**: *Channel settings* shows **Delete channel** (`permissions.delete`) in its footer; the house modal
  (native modal `<dialog>`, the action first, a labelled field with the focus, the action disabled until the typed
  name matches). *Explore channels* has **Deleted channels**: a list with the date each channel can be restored until
  and a **Restore** button per row. The dock closes the window of a deleted channel and refreshes its list on
  `channel_deleted`. Seven languages.

## Concurrency

Every unit locks existing rows only, by primary key, in the house order: **the channel row first, then the conversation
row**; after the locks it reads again (rights, the import state, the undeletable mark). MySQL / MariaDB REPEATABLE READ
take their snapshot at the first plain read; every check that decides depends on a locking read or runs after the locks.

- **Delete vs send**: a message, a thread reply, a buzz or a bot card takes a shared lock on its channel row
  (`lockSharedTrashed()`, like a forward since 2.33) before the conversation's lock; the channel row is found before
  the unit, so the unit's first reads are its locks and its snapshot starts after them, and the lock reads `deleted_at` as committed now. A delete that committed
  first refuses the message (`404 not_found`, nothing written); a delete that comes later waits for the message and
  counts it. Senders of one channel share the lock.
- **Delete vs settings, membership, archive, join, leave**: the manager locks the channel row, then finds it deleted:
  `404 not_found`.
- **Delete vs delete**: the second waits and gets `404 not_found`.
- **Rights under the lock**: delete, restore and every manager action read the channel's rules again under the lock
  (`freshRulesOf()`), so a demotion committed during the wait is `403 manage_forbidden` (restore: `404`); a mark set meanwhile is
  `409 channel_undeletable`.
- **Delete vs import**: before the lock an importing channel is hidden (`404`); an import that began during the wait is
  `409 channel_busy`. An import that waits for a delete finds the target deleted under its own lock
  (`channel_not_found`) or its mapped channel deleted (`conflict`).
- **Restore vs name or key taken**: the free name is found under the channel's lock; a create, rename or import that
  commits the same name or key in between makes the unique key refuse the unit; the restore reads again and retries
  (three attempts, then `409 channel_conflict`).
- **Restore vs restore**: the second finds the channel restored and answers the same, writing nothing.
- **Purge vs restore**: the purge locks the channel row and stops when it is no longer in the trash.

Worker mode (FrankenPHP, no kernel reset): the trash service is stateless; the request memo, the row map and the
recipient cache are dropped under the locks and after every commit.

## Out of scope

- A delete route in the client API (D8).
- A notification to the members (D7).
- Deleting host channels, direct conversations or support tickets.
- Changing the trash window of channels already in the trash (the window is read when the purge runs).

## Questions and decisions

| # | Question | Recommendation (built) |
| --- | --- | --- |
| Q-025-1 | Which routes? | Web only: `DELETE channels/{uuid}` with `{name}`, `GET channels/trash`, `POST channels/{uuid}/restore`; PHP and MCP through `ChatChannelsInterface`; no client API route (D8). |
| Q-025-2 | Which codes? | `404 not_found`, `403 manage_forbidden`, `409 channel_undeletable`, `409 channel_busy`, `422 name_mismatch`; restore `404 not_found` for every reason, `409 channel_conflict` after three lost races. |
| Q-025-3 | Is the typed name checked on the server too? | Yes, normalised like a channel name and case-sensitive, so an MCP tool or a script must name the channel as well. |
| Q-025-4 | How are channels marked undeletable? | `channels.undeletable_names` (look-alikes, every scope) and the optional `ChatChannelDeletePolicyInterface` on `channels.policy` (the host application marks its general and alert channels); a failing port fails closed. |
| Q-025-5 | Is the trash window configurable? | `channels.trash_days`, 30 by default, 1–365. Past `purgeAt` a channel is no longer restorable even before the purge ran. |
| Q-025-6 | Where does the purge run? | Inside `nowo:chat:purge` (daily), before the retention step and with its own window, bounded by `--max-batches`; no new command or job. |
| Q-025-7 | Is "deleted by" stored on the row? | No: no new personal data and no GDPR change; the actor is in the `deleted` event for the host's audit log. |
| Q-025-8 | How is the name freed? | `name_key` = `-deleted-<uuid>` while in the trash (the unique key no longer holds the name); the stored name stays for the list and the restore. |
| Q-025-9 | What happens to the import mappings? | Parked as `trash_channel` / `trash_was` at delete; bound again on restore when still free (else dropped); deleted by the purge. Message mappings stay with the conversation until the purge. |
| Q-025-10 | Are the rules kept in the trash? | Yes, so the restore can check the admins and the channel comes back as it was. |
| Q-025-11 | Which realtime hints? | `channel_deleted` (ids only) and `list` to everyone the channel reached; `list` and `conversation` after a restore; never a notification. |
| Q-025-12 | Which audit events? | `ChatChannelChangedEvent` `deleted` / `restored` / `purged` with counts and flags only; the purge also sends `ChatConversationDeletedEvent`; new `ChatChannelOrigin::System` for the purge. |
| Q-025-13 | How does a message that races a delete behave? | A shared lock on the channel row before the conversation lock (the forward's order since 2.33); refused with `404` when the delete committed first, counted when it came later. |
| Q-025-14 | What may a moderator see in *Deleted channels*? | Changed by the owner on 2026-12-23: the public channels of the scopes they moderate and the private ones they are a member of (the import target rule), plus the channels they administer. The same condition decides delete and restore; anything else answers `404 not_found`. A moderator outside a private channel may still archive or manage it. |
| Q-025-15 | Can a channel be deleted while an import writes it? | No: `409 channel_busy` (it is hidden before the lock, so usually `404`). |
| Q-025-16 | Who may restore an archived channel that was deleted? | The same people; it comes back archived. |
| Q-025-17 | Does a restore notify? | No; a channel line in the channel says who restored it (a moderator is not named). |

## Tests plan

- `tests/Integration/Channel/ChatChannelTrashTest.php`: delete with the typed name, every read that leaves the channel
  out, the freed name, who may delete, undeletable channels (name, port, failing port), restore with a new name, the
  restore window, import keys parked and bound again, the personal data export and erasure, the purge in bounded units
  with its files and events, the daily command.
- `tests/Integration/Channel/ChatChannelTrashRacesTest.php` (database matrix, filter `ChatChannelTrash`): a message
  or buzz that waited for a delete, a delete that waited for a message, settings and a second delete that waited, a
  demotion, a mark and an import that began during the wait, a restore whose name was taken, a lost unique race (retry
  and give up), restore vs restore, purge vs restore, an import into a channel deleted during the wait, a mapped
  channel deleted during the wait. Different people on each side.
- `tests/Functional/ChatChannelTrashApiTest.php`: the web routes (CSRF, codes, the dock configuration) and a deleted
  channel gone from the client API (lists, unread total, search, mentions, conversation, messages, members, send).
- `src/Resources/assets/tests/confirm-dialog.test.ts`, `channels.test.ts`, `sidebar-dock.test.ts`: the typed-name
  modal, **Delete channel**, **Deleted channels** and the realtime hint.
