# Feature specification: import into an existing channel, name clashes, authorless lines and the settings dialog (2.39.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.39.0, unreleased)
**Request**: the host team, CK-IMPORT-INTO-CHANNEL (high priority). **Builds on**: [spec 011](../011-import-api/spec.md)
(the import facade) and [spec 010](../010-chatkit-owned-channels/spec.md) (owned channels). **Tasks**:
[`tasks.md`](tasks.md) · **Reference**: [`docs/API.md`](../../docs/API.md#channel-errors-and-imports-239)

## Table of contents

- [Summary](#summary)
- [User scenarios](#user-scenarios)
- [Contract](#contract)
- [Functional requirements](#functional-requirements)
- [Concurrency](#concurrency)
- [Out of scope](#out-of-scope)
- [Questions and decisions](#questions-and-decisions)
- [Tests plan](#tests-plan)

## Summary

The import facade of spec 011 found a channel only through the mapping of its external key. A source channel whose name
another channel of the scope already held got a new channel with a numeric suffix (`name-2`) and the source's
visibility. For example, an organisation with a private channel `founders` (created by hand, holding only its
"created the channel" line) that imports a public source channel `founders` would get a new **public** channel
`founders-2` next to the private one, and the host had no way to fill the existing channel instead.

2.39.0 lets the host name an existing channel as the target of a source channel. The target is kept exactly as it is.
Without a target, a name clash is refused (`channel_conflict`) and the host picks a target or asks for a new channel
explicitly; a public channel is never created next to a private channel of the same name. Channel lines no longer
count as native messages, a channel key can be pointed at another channel later, and messages already imported into
the key's previous channel are not written twice.

Two web UI fixes ship with it: channel and system lines have no author name (the list no longer says "Deleted user: A
moderator made the channel private"), and the *Channel settings* dialog shows a refused save on its field (a name an
archived channel holds) and asks every confirmation in the house modal instead of `window.confirm()`.

## User scenarios

- **US-01 (P1)**: The organisation has a private channel `founders` (Ana, admin) holding only its "created the
  channel" line. Ana imports a source export whose channel `founders` is public. Without a target the call is
  refused with `channel_conflict` and the uuid of `founders` (Ana may choose it); nothing is written. With
  `targetChannelUuid` = that uuid, the history is imported into `founders`, which stays private, keeps its name,
  description and admins, and gets no new member.
- **US-02 (P1)**: Same as US-01 with `addMembers: true`: the mapped people of the source channel who are in the scope
  and reachable become `member` (never `admin`); Ana herself is not added; the others are counted as skipped.
- **US-03 (P1)**: Bob is an importer of the organisation but not a member of the private `founders`. His target is
  refused (`target_forbidden`); his no-target import is refused with `channel_conflict` without the uuid.
- **US-04 (P1)**: A previous run created `founders-2` for the key. A new run targets `founders` for the same key:
  the key moves, `founders-2` keeps its messages, and the messages it holds are counted `duplicatesElsewhere` and
  not written into `founders`; newer messages are.
- **US-05 (P2)**: A moderator's channel line ("A moderator made the channel private") shows in the list without an
  author prefix, live and after a reload.
- **US-06 (P2)**: Ana renames a channel to a name an archived channel holds: the dialog keeps her text, marks the name
  field invalid and says that an archived channel already has that name (when she can see that channel; otherwise the
  generic "already exists").
- **US-07 (P2)**: Ana archives a channel for everyone or leaves it: a modal asks first (Cancel focused); Escape, ×,
  Cancel or the backdrop leave everything as it was.

## Contract

`Nowo\ChatKitBundle\Model\Import\ChatImportChannel` gains three optional constructor arguments (appended):

| Argument | Default | Meaning |
| --- | --- | --- |
| `?string $targetChannelUuid` | `null` | The uuid of an existing ChatKit-owned channel of the run's scope to import into |
| `bool $addMembers` | `false` | Into a kept channel, add the source's mapped members, as `member` |
| `bool $allowSuffix` | `false` | Without a target, a name clash creates a new channel with a `-2` suffix instead of `channel_conflict` |

`$visibility` now defaults to `private` (was `public`).

`ChatImportException`: new reasons `channel_conflict` and `target_forbidden`; new public property
`?string $channelUuid` (with `channel_conflict` on a name clash: the channel holding the name, only when the run's actor
may choose it as the target).

`ChatImportChannelView`: new `string $target` (`created` | `existing`), counts `membersAdded` and `membersSkipped`.
`ChatImportChunkView`: new `int $duplicatesElsewhere` (also in `counts`).

Refusals of `upsertChannel()` with a target:

| Reason | When |
| --- | --- |
| `channel_not_found` | Unknown uuid, a channel of another scope, a non-owned channel, or a direct / support / project conversation |
| `channel_busy` | Another run is importing the channel |
| `target_forbidden` | No actor (console run); the actor is not in the scope or unreachable; the channel is private and the actor is not a member (even a moderator); the actor is neither an admin of the channel nor the scope's moderator; the channel is archived |
| `channel_conflict` | Another channel key imports into that channel; or the key is being imported into another channel right now (discard it there first) |
| `channel_has_native_messages` | A person's message, bot card or buzz follows the channel's history (spec 011 Q-I-4) |

Client and web payloads: `authorName` (web) and `author.name` (client API) are `null` on channel and system lines
(`kind: system`); the conversation row's `lastMessage` gains `system`. The channel write error `name_taken` adds
`archived` next to `similarTo` (both only when the actor can see the channel holding the name).

Schema: `nowo_chat_import_channel.target VARCHAR(8) NULL`.

## Functional requirements

- **FR-IIC-001 Target**: with `targetChannelUuid`, the first `upsertChannel()` of the key in the run writes the key's
  channel mapping to the target (new, or moved from another channel) instead of creating a channel. The checks run
  under the target's row lock, on every call (a resume too).
- **FR-IIC-002 Kept as it is**: into a kept channel ChatKit never renames, re-describes, changes the visibility of,
  archives or unarchives it, and never changes an existing rule. A kept channel is a target, or a channel a key was
  imported into as a target before (`nowo_chat_import_channel.target = existing` and no `created` row): a later run of
  the key without a target is still kept and still checked like a target.
- **FR-IIC-003 Members**: into a kept channel members are added only with `addMembers`, always as `member`, only people
  in the scope and reachable (the others counted `membersSkipped`); the run's actor is never added; existing rules never
  change. A channel the import created keeps spec 011's rule (members until the first seal; `admin` promotes).
- **FR-IIC-004 Hidden while importing**: a kept channel is hidden while importing, as a new one (no listing, search,
  client API answer, realtime recipient or write but the import's), until `sealChannel()` or `discardChannel()`.
- **FR-IIC-005 Read floor**: on the first import into a kept channel the read floor moves to its newest message (its own
  lines stay below the imported history and read). Imported messages follow those lines (id order), in the source's
  time order among themselves. The seal posts "Imported from … on …" and raises the floor as usual; the activity time
  moves only forward.
- **FR-IIC-006 Native messages**: `hasNativeMessages()` counts the messages above the floor except channel and system
  lines (`kind = system`: "created the channel", renames, visibility changes, the import line).
- **FR-IIC-007 Name clash**: without a target, a source name whose skeleton another channel of the scope holds (archived
  ones too) is `channel_conflict`, unless `allowSuffix`; with `allowSuffix` the `-2`, `-3` … suffix of spec 011 applies,
  except that a public channel is never created (nor renamed) next to a private channel of the same name
  (`channel_conflict` still). The same rule applies when a re-upsert renames a channel the import created.
- **FR-IIC-008 Re-pointing**: a key mapped to channel X may be pointed at a target T by a later run. The mapping moves
  to T; a `channel_was` row remembers X; X keeps everything it holds.
- **FR-IIC-009 Duplicates elsewhere**: a message whose external id is mapped in a previous channel of the key is not
  written (`duplicatesElsewhere`), never moved nor copied. Message ids stay unique per channel (spec 011 Q-I-1).
- **FR-IIC-010 Discard**: discarding a kept channel deletes only the rows above the floor and, when this run wrote or
  moved the key's mapping, that mapping; the channel stays with its state.
- **FR-IIC-011 Default visibility**: `ChatImportChannel::$visibility` defaults to `private`.
- **FR-IIC-012 Authorless lines**: `ChatPresenter::message()` answers `authorName: null` for `kind: system`;
  `ChatPresenter::conversation()` answers `lastMessage.authorName: null` and `lastMessage.system: true`; the dock's live
  list update copies `null` and shows no author prefix for those lines; the no-JS page shows no author.
- **FR-IIC-013 Settings errors**: a refused save of *Channel settings* keeps what was typed; `name_taken` and
  `invalid_name` mark the name field (`aria-invalid`, `aria-describedby`, focus), `description_length` the description,
  `visibility_forbidden` the private toggle; any other refusal shows above the save button (`role="alert"`). With
  `details.archived` the name error says that an archived channel holds the name.
- **FR-IIC-014 Confirmations**: "Archive for everyone" and "Leave channel" ask in the house modal (native modal
  `<dialog>`, title and question, action first, Cancel focused). The bundle's UI has no `window.confirm()` or
  `window.alert()`.

## Concurrency

Every unit locks existing rows only, never a range before an insert (MySQL / MariaDB). Audit ZPE-L1: the rows are
found **before** the transaction (the target by uuid, the key's mapping and its channel); the unit's **first
statements are the locks** — the channel rows involved (target and previous channel, in id order, by id without
reading them), then the conversation written into — and only then are the rows read again (channels, conversation,
mapping `FOR UPDATE` by id, the run's row, the target's rules with a refresh). MySQL / MariaDB REPEATABLE READ take
their snapshot at the first plain read, so every check (actor rights and role, archived, importing, the holder of the
target, native messages) sees what committed while the unit waited. A mapping that moved between the first read and
the lock is `conflict` (retried by the host; the retry finds the rows again). Two runs of different actors targeting
the same channel: the second waits for the lock and gets `channel_busy`; a demotion or a person's message committed
during the wait gives `target_forbidden` or `channel_has_native_messages`
(`ChatImporterTargetRaceTest`, two processes, on the server databases). Two runs creating the key's mapping at once:
the unique key refuses one; the retry reads the mapping.

Hidden while importing: a channel being imported (new or kept) is hidden from people until its seal or discard, so no
person writes into it; a host writer that ignores the state (a bot card) may still add a row. A discard deletes only
the rows its run mapped (audit ZPE-L2), so such a row, and the channel lines written since an earlier import, stay. An
abandoned run keeps its channel hidden until the host discards or seals it (no expiry: runs do not expire in spec 011
either; `status()` lists the run's importing channels).

## Out of scope

- Deleting a channel (C): waits for the owner's design answers.
- Moving or copying messages between channels.

## Questions and decisions

| # | Question | Recommendation (built) |
| --- | --- | --- |
| Q-024-1 | How does the host name the target? | `targetChannelUuid` on `ChatImportChannel` (the public uuid). |
| Q-024-2 | Who may target a channel? | An actor (no console run) in the scope and reachable, admin of the channel or the scope's moderator; a private channel needs membership even for a moderator; never an archived channel (`target_forbidden`). |
| Q-024-3 | Refusal codes? | `channel_not_found`, `channel_busy`, `target_forbidden`, `channel_conflict` (plus spec 011's). |
| Q-024-4 | Is a targeted channel changed? | Never: name, description, visibility, admins, archive state stay; never made public, even on the first seal. |
| Q-024-5 | May a sealed key be pointed at another channel? | Yes; the mapping moves, the previous channel keeps its messages (`channel_was` remembers it). |
| Q-024-6 | Members into a kept channel? | Only with `addMembers` (default false), as `member`; the actor never; existing rules never change. |
| Q-024-7 | Which lines are native messages? | Every message above the floor except `kind = system` (channel lines and the import line); people's messages, bot cards, buzzes count. |
| Q-024-8 | Where do imported messages go? | After the kept channel's own lines (id order), in source time order among themselves; the floor moves above those lines first. |
| Q-024-9 | Duplicates: scope-wide or per channel key? | Per channel key: the key's current and previous channels. A scope-wide lookup would drop messages of hosts whose message ids are unique per channel only (spec 011 Q-I-1); no run option. |
| Q-024-10 | Is a kept channel hidden while importing? | Yes, like a new one, so no native message lands between imported ones; members see it again at seal; discard restores it. |
| Q-024-11 | Without a target, what does a name clash do? | `channel_conflict` (with the holder's uuid when the actor may choose it); `allowSuffix: true` asks for a new suffixed channel, but never a public one next to a private channel of the same name. |
| Q-024-12 | Which visibility when the host gives none? | `private` (fail closed; was `public`). The export's visibility is kept otherwise (a standard export holds public channels). |
| Q-024-13 | A later run of a kept key without a target? | Still kept and still checked like a target. |
| Q-024-14 | Discard of a kept channel? | Only the rows above the floor, and the mapping when this run wrote or moved it; the channel and its state stay. |
| Q-024-15 | `authorName` of channel and system lines? | `null` in the web payload and the client API (`author.name`); `lastMessage.system` added; the dock shows no author prefix. |
| Q-024-16 | How does the settings dialog show a 409 / 422? | On the field it concerns (`aria-invalid`, `aria-describedby`, focus) or above the save button; the typed text stays; `name_taken` with `archived` says an archived channel holds the name. |
| Q-024-17 | Which confirmations become modals? | Every native one of the bundle's UI: "Archive for everyone" and "Leave channel" (the only two). |
| Q-024-18 | Expose `archived` of the name holder? | Only with `similarTo`, so only when the actor can see the holder. |
| Q-024-19 | A stable reason for every `channel_conflict`? (the host application review) | `conflictReason`: `name_taken` / `key_in_use` / `key_importing`; `name_taken` adds `archived` only for a holder the actor can see or choose (null for a console run), like `details.archived` of the settings; `details()` for the host's JSON. |
| Q-024-20 | What does a discard of a later run delete? (audit ZPE-L2) | Only the rows its run mapped (placeholders included); the floor moves above every existing row on the run's first upsert. |
| Q-024-21 | A moved key's parent that the previous channel held only as a placeholder? A root held there? (ZPE-L3) | The placeholder does not hold it: the parent is written into the target. A real root held there is never copied: replies here keep a placeholder root. |
| Q-024-22 | Discard of the run that moved a key? (ZPE-L4) | The key points back at the channel it left (its `channel_was` row names the moving run). |

## Tests plan

- `tests/Integration/Import/ChatImporterTargetTest.php` (database matrix): the incident regression (a private channel
  and an import of the same name never yield a public copy), the default visibility, a kept private target, members,
  every refusal, channel lines vs native messages, discard, re-pointing and `duplicatesElsewhere`, a resume, a dangling
  mapping, authorless lines in the presenter.
- `tests/Functional/ChatChannelsApiTest.php`: `name_taken` with `archived`.
- `src/Resources/assets/tests/channels.test.ts`: the field error of a 409 / 422, the archived sentence, the modal
  confirmations (accept, dismiss). `confirm-dialog.test.ts`. `dock.test.ts`: no prefix for a system line.
