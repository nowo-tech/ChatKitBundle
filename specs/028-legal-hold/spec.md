# Feature specification: legal hold hooks (Unreleased)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Built on `feat/legal-hold`, unreleased.
**Request**: a host application has to preserve some conversations, or everything some people wrote, while ChatKit goes on
purging and people go on deleting their messages. **Builds on**: 1.36 edit history, 2.7 attachments
([spec 006](../006-attachments/spec.md)), 2.40 trash ([spec 025](../025-channel-delete/spec.md)), 2.45 history snapshots,
2.47 imported direct conversations. **Tasks**: [`tasks.md`](tasks.md)

## Table of contents

- [Summary](#summary)
- [Design decisions](#design-decisions)
- [What deletes, and what the hold does there](#what-deletes-and-what-the-hold-does-there)
- [What reads, and why it shows nothing](#what-reads-and-why-it-shows-nothing)
- [Contract](#contract)
- [Data model and migration](#data-model-and-migration)
- [User scenarios](#user-scenarios)
- [Functional requirements](#functional-requirements)
- [Concurrency](#concurrency)
- [Worker mode](#worker-mode)
- [Out of scope](#out-of-scope)
- [Tests plan](#tests-plan)

## Summary

One optional port, `ChatPurgeHoldInterface`, tells ChatKit what the host keeps. ChatKit asks it inside every unit of work
that would delete. A purge leaves held rows alone. A message that a person deletes is a tombstone for everybody, and its
text, previous texts and files are put aside for the host. When the hold ends, the next `nowo:chat:purge` run clears them.
Without the port nothing changes.

## Design decisions

| Id | Decision | Reason |
| --- | --- | --- |
| D1 | Kept texts live in their own table, `nowo_chat_message_held`, not next to `body` or as a flag on the message | The tombstone row is as empty as without a hold, so a reader has to be written on purpose to show a kept text. A flag would have to be checked by every query, present and future |
| D2 | Kept files keep their row with a new state, `held` | Every reader requires `clean`; the sweeps look for `deleted`, `blocked` and rows without a message. The bytes stay referenced in the storage |
| D3 | Blocked files are not kept | They are malware by the host's own scanner; their bytes go as always |
| D4 | The host asks for "keep" once per unit; the hook-aware purge is a second code path | The path without a hook keeps its 2.50 statements |
| D5 | Cursors with a total order instead of "first N expired" | A kept row is passed over once per run and never hides the next |
| D6 | The trash asks before `startPurge()` | A held channel is never half purged by a run that starts under the hold |
| D7 | `deleteConversation()` and `purgeChannel()` also refuse for a held author or a kept text | The safest reading of "held": the deletion would destroy content the host named |
| D8 | A kept text counts as held for the retention | Otherwise the message row would go and take the text with it |
| D9 | The discard of a held imported direct conversation answers `discarding`, with `reason: Held`, and changes nothing | No new state for hosts that ignore the reason; one that reads it does not retry in a loop. A refusal in a `bool` (`deleteConversation()`, `purgeChannel()`) cannot carry it: a new return type would break implementers and callers |
| D10 | The discard of an unsealed import does not ask | Nobody ever saw that content in ChatKit, and the source still has it |
| D11 | The host gets the kept previous texts and files too (`ChatHeldContentInterface`) | An export with only the last text would lose what the hold is for. A separate interface keeps the messaging facade small |
| D12 | An erasure deletes the kept content of the person | The host decides before it calls (it may refuse while a hold lasts); ChatKit must not hide personal data it was told to erase |
| D13 | A replaced bot card and a dropped link preview are kept like a replaced text | A card may quote what people wrote, and ChatKit cannot tell. The card is a token (type and id), so its rendered text stays the host's to preserve |
| D14 | What is kept of a person is told by a method of its own (`countsForAuthor()`), never inside the export | A host may forward the whole export. It counts stored rows and does not ask the hook, so a failing hook gives no false zero |
| D15 | A hold service that is not wired to the port fails the build, one implementation alone included | The port is optional, so the hold would be off in silence |
| D16 | The purge moves the expired rows it keeps to a hidden conversation (`chat-kit.held:<uuid>`, one per conversation, made on first need, deleted once empty) | Every reader reads by conversation, so parity with a purged conversation needs no condition in some forty queries, present and future, and no index. It does not depend on the retention: raising it brings nothing back. A cutoff condition would need the current retention in every query, would reveal rows when it is raised and hide rows no purge has seen; a mark would have to be in every query and index. Without a hold service it costs one indexed read in a whole deletion |
| D17 | A held reply keeps its expired root, and the replies nobody holds go | An expired root takes its thread with it, held or not |
| D18 | A file the scanner did not clear is deleted with its message under a hold too | Otherwise the uploader's export would tell the hold (see D3) |
| D19 | A kept text keeps the author of the row it comes from | A restore may give the message another author; holds, counts and erasures go by the person who wrote the text |
| D20 | A channel stays in the trash while one of its history snapshots has a held author or a kept text | Without the channel the host could not recognise the snapshot |
| D21 | A deadlock, a lock wait timeout or a lost connection during a question ends the unit | The server may have rolled back and dropped the locks: a "keep" would be written without them |
| D22 | The host's reads are in `ChatHeldContentInterface` only | Hosts implement `ChatMessagingInterface`; it does not grow in 2.x |
| D23 | A hidden conversation is one whose key is the exact prefix and a uuid; the whole prefix is refused, in any case, for new channels only | A host may have a channel `Chat-Kit.Held:ops`: it keeps working and is never purged as hidden, also where LIKE or an old column ignores case |
| D24 | Erasures rewrite hidden texts but name them in no event and no result; one that cannot be scanned is a warning without its id | A host refreshes its own index by those ids and would show the message again |
| D25 | A missing hold service counts as a failing one while a trace of a hold is stored (a hidden conversation, a kept text, a `held` file): `nowo:chat:purge` deletes nothing and exits with 1, whole deletions of a conversation with a trace are refused | A service can go missing by mistake, and what a hold kept cannot be brought back. A hold that kept nothing yet leaves no trace: the log says `"holds": false` |
| D26 | `nowo:chat:purge --without-holds` ends the holds: what they kept is deleted, whatever the retention is by then. Refused while there is a service | The host has to be able to give the feature up, and only the host knows |
| D27 | Without a service a person's delete or edit keeps nothing, also in a conversation with a trace; what was kept before stays. An erasure never asked (D12) | It would need a read per edit on every host, and only the host knows whom a hold covers |

## What deletes, and what the hold does there

| Place | Under a hold |
| --- | --- |
| `ChatPurgeCommand` → `ChatMessageRepository::purgeOlderThan()` (retention) | `ChatHoldAwarePurge::messages()` instead: held rows are hidden (D16) |
| `ChatConversationLinkRepository::purgeOlderThan()`, `ChatReadMarkRepository` (retention) | `ChatHoldAwarePurge::links()` / `readMarks()`: those of a held conversation are hidden |
| `ChatChannelTrash::purge()` and `purgeStarted()` | The channel stays, hidden; a purge under way stops |
| `ChatConversationPurger` (`deleteConversation()`, `purgeChannel()`) | `false`, one log line |
| `ChatImportedDirectChannels::discard()` | `discarding` with the reason `Held`, nothing (more) deleted |
| `ChatService::deleteWith()` (web, client API, facade, moderators, agent tools) | Tombstone; text, previous texts and files put aside |
| `ChatService::editWith()` | The replaced text is put aside when the edit history is off or drops it |
| `ChatAttachments::remove()` on a sent message | The file is `held` |
| `ChatImportHistory::restore()` (duplicates of a newer import) | Previous texts, a differing text, link previews and files move to the row that stays |
| `ChatImportHistory` (merge and replace) | Messages move to the snapshot; nothing is deleted. The snapshot follows the hold of its channel, and a held snapshot keeps the channel (D20) |
| `ChatImporter` discard, `ChatImportSweeper` | Not asked (D10) |
| `ChatPersonalData::erase()`, `eraseGuest()`, `eraseFormerAccount()` | Not asked; kept content goes too (D12) |
| `ChatPersonalData::eraseMentions()` | Kept texts are scrubbed of the mention as well |
| `nowo:chat:attachments:sweep`, StorageKit clean-up | `held` files are neither stale, nor deleted, nor orphans |
| `ChatConversationPurger::purgeDiscarded()` | Internal, after a discarded import (D10) |
| `ChatService::replaceBotCard()` | The card tokens it had are put aside (asked with an empty author key); the same card again keeps nothing |
| `ChatLinkUnfurls::remove()` (*Remove preview*) and `unfurl()` (links an edit removed) | The previews are put aside in the unit that drops them |
| Link previews of a deleted message | Put aside with its text, in the delete's unit |
| Card actions | ChatKit stores none: they come from the host's card provider on every read |

## What reads, and why it shows nothing

Expired messages that are kept (D16) are in no conversation a reader can reach:

| Reader | Why |
| --- | --- |
| Timeline: pages, cursors, "load older", first and last message; broadcast replies | By conversation id |
| Conversation list, its last message and unread counts; sidebar; digests; notification previews | By conversation id; a hidden conversation is in no list and `findOneByUuid()` / `findByUuids()` never give one |
| Threads and their reply counts | A root is hidden with its thread; the count of a root that stays covers its own conversation only |
| Pins, links, pinned links, Files tab, link previews | By conversation id; the files are `held` |
| Search (web, client API, SearchKit) | The candidates are the reader's conversations, and nobody may view a hidden one |
| Mentions (inbox, badge, mark as read), saved messages, followed threads | A hidden conversation is of no kind a person reads; saved and thread rows are deleted |
| Message info, read times, edit history, permalinks, link resolution, quotes, forwards, reactions, edits and deletes | `findOneByUuid()` and `findOneInConversation()` do not find it: the answer is "not found", as for a deleted row; forwards lose the pointer |
| Realtime and push | Nothing is sent when a message is hidden (nor when the retention deletes one) |
| Personal data export (person and guest) | Hidden messages, pins, links, forwards, previous texts and read times are left out |
| Import: replies to a hidden root, a second export | The row counts as gone: a placeholder root, a duplicate |
| Host query ports, sizes and counts | By conversation id or channel key; the key of a hidden conversation is not a valid channel key |

Texts and files a person removed under a hold:

| Reader | Why |
| --- | --- |
| Timelines, threads, list previews, notifications, digests, Web Push, realtime (`ChatPresenter`, `ChatMessageRepository`) | They read `body` and `body_html` of a tombstone: empty |
| Message search, the search backfill, the SearchKit provider | `search_text` is empty and deleted messages are left out |
| Links panel, unfurls | The link and unfurl rows are deleted with the message, held or not; the kept copy of a preview is in the kept texts' table |
| Forwards | A deleted message is not forwardable; earlier copies are messages of their own |
| Edit history (web and client API) | It reads `nowo_chat_message_revision`, emptied by the delete |
| Files tab, downloads, previews, the client API | They require the state `clean`; `visible()` answers 404 for `held` as for `deleted` |
| Support tickets, the agent inbox, exports of a conversation, agent tools | They go through the readers above |
| Personal data export | It lists neither kept texts nor `held` files, and does not say that there are any (the host asks `countsForAuthor()`) |
| Counters and sizes (trash, imported direct conversations) | `held` files are not counted |
| Templates | They receive the presenter's output |

## Contract

- `ChatPurgeHoldInterface::heldConversations(list<array{conversation, scope, channel}>): list<string>`
- `ChatPurgeHoldInterface::heldAuthors(list<string>): list<string>`
- `ChatPurgeHoldInterface::keepsDeletedBody(string $conversationUuid, string $authorKey): bool`
- `ChatHeldContentInterface::expiredMessages(string $conversationUuid, int $limit = 100, ?string $after = null): array`
- `ChatHeldContentInterface::expiredLinks(string $conversationUuid): array`
- `ChatHeldContentInterface::heldBody(string $messageUuid): ?string`
- `ChatHeldContentInterface::previousTexts(string $messageUuid)`, `files(string $messageUuid)` and
  `linkPreviews(string $messageUuid)`
- `ChatHeldContentInterface::countsForAuthor(string $authorKey): ChatHeldCounts` and
  `countsForGuest(string $guestUuid): ?ChatHeldCounts` (`int $messages`, `int $files`)
- `ChatImportedDirectDiscardResult::$reason`: `?ChatRefusalReason` (`Held = 'held'`)

The reads are for host code only.

## Data model and migration

`nowo_chat_message_held`: `message_id` (`ON DELETE CASCADE`), `kind` (`body`, `previous`, or
`preview` with a JSON object), `body`, `edited_at`,
`author_key` (compared byte for byte), `held_at`; indexes on `(message_id, id)` and `(author_key)`. A new, empty table: no
existing table is altered or rewritten. A hidden conversation is a row of `nowo_chat_conversation` with the kind of a
channel, no channel row and the key `chat-kit.held:<uuid>`. DDL in [UPGRADING](../../docs/UPGRADING.md#schema-kept-texts).

## User scenarios

1. A conversation is held. Its messages pass the retention window: they disappear for everybody, and the host still reads
   them with their reactions and files.
2. A person is held. Their expired messages are kept, hidden, in every conversation; other people's messages there are purged.
3. A person under a hold deletes a message. They and everybody else see "message deleted", as always. The host reads the
   text with `heldBody()`.
4. A held channel is in the trash for longer than `channels.trash_days`. It stays there, hidden.
5. The hold ends. The next purge run deletes what it had passed over and clears the kept texts and files.

## Functional requirements

- **FR-001** The port is optional. Without it nothing is held, and the retention purge, a delete and an edit run the
  statements of 2.50.
- **FR-002** The retention purge keeps the messages of held conversations and authors with everything that hangs on them,
  the root of a kept reply, and the pinned links and read times of held conversations. Kept rows use up no batch and hide
  no row behind them.
- **FR-003** A channel in the trash stays whole and hidden while its conversation, one of its authors or a kept text is
  held. Authors are asked in pages of distinct keys. A hold that arrives after the purge began stops it.
- **FR-004** `deleteConversation()`, `purgeChannel()` and the discard of an imported direct conversation delete nothing
  under a hold.
- **FR-005** A message deleted under a hold is the usual tombstone; its text and previous texts are kept apart.
- **FR-006** An edit under a hold keeps the replaced text when the edit history does not.
- **FR-007** Files of a message deleted under a hold, and files removed from one, are `held`: stored, never served, never
  swept.
- **FR-008** The host reads kept content through PHP only.
- **FR-009** The purge clears what is kept once its hold ends, in batches.
- **FR-010** A question that fails keeps what it was about, logs one warning with ids only, and the run goes on.
- **FR-011** An erasure deletes the person's kept content.
- **FR-012** Nothing a chat user can observe differs under a hold. The command output and the log count what was kept.
- **FR-013** A bot card replaced under a hold and a link preview dropped under one are kept, released and erased like the
  rest.
- **FR-014** A discard that a hold stops says so (`reason`), and no other answer has a reason.
- **FR-015** The host can ask how much is kept of a person; the export does not tell.
- **FR-016** The container does not build with a hold service that is not wired to the port.
- **FR-017** Expired rows that are kept are hidden from every reader, for good; the host reads them in pages.
- **FR-018** A unit of work that locks conversations and messages locks them in that order, each by id.

## Concurrency

Lock order: channel row, conversation rows by id, message rows by id, attachments by id, an import's run. The questions are asked after the locks. A hold committed
before a unit starts is honoured by it; one committed while it runs applies from the next unit on. See
[CONCURRENCY](../../docs/CONCURRENCY.md).

## Worker mode

Every class is readonly. No answer of the host is kept, neither between units nor between requests.

## Out of scope

- A screen, route or command to place or list holds: the host's.
- Encryption of the kept texts (they are stored as the messages were).
- Holds on settings, reactions a person takes back, or typing and presence.

## Tests plan

- `tests/Integration/Hold/ChatHoldPurgeTest.php`: FR-001 to FR-004, FR-010 and the counts.
- `tests/Integration/Hold/ChatHeldMessagesTest.php`, `ChatHeldRevisionsTest.php`: FR-005 to FR-009, FR-011, FR-012.
- `tests/Integration/Hold/ChatHoldCardsTest.php`: FR-013, FR-015.
- `tests/Unit/DependencyInjection/PurgeHoldPassTest.php`: FR-016.
- `tests/Integration/Hold/ChatHoldImportTest.php`: FR-014, imported direct conversations, snapshots,
  restores, discarded imports, guests.
- `tests/Integration/Hold/ChatHoldReadersTest.php`: FR-012 and FR-017, every reader, deleted against held.
- `tests/Integration/Hold/ChatHeldShelfTest.php`: FR-017, FR-018, the host's reads, whole deletions and erasures.
- `tests/Integration/Hold/ChatHoldRulesTest.php`: D18, D19, D21, D22 and the checks made again under the locks.
- `tests/Integration/Hold/ChatHoldWithoutServiceTest.php`: D25 to D27, every kind of trace alone, the indexes of the
  existence reads, and a key that the sort order of its column hides from the range.
- `tests/Integration/Hold/ChatHoldOriginsTest.php`: edits and deletes of an author and of a moderator from the web, the
  client API and an agent (`mcp`).
- `demo/symfony8/e2e/tests/legal-hold.spec.ts` (`make test-e2e-hold`, CI): what is kept shows nowhere in the browser, on
  desktop and phone width.
- `tests/Integration/Hold/ChatHoldProcessRaceTest.php` (server databases only): two purges, purge and delete, a hold
  placed between two units, an erasure against a delete, an edit and a purge, two restores.
