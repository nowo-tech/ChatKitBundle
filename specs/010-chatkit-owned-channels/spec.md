# Feature specification: ChatKit-owned channels (part A) — 2.19 / 2.21

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: 2.19.0 in progress (phase 1: model, lifecycle, web UI, client API v1, facade, import). Owner questions
Q-A-1..Q-A-16 answered as recommended (2026-12-15); coordinator amendments 1–2 and the ZKC follow-ups are folded in
[Amendments](#amendments-2026-12-15) and win over the older text below.
**Request**: host application request 2026-12-14 "client API v1 writes and group conversations" (the host application decision D-20261214-15,
The host application host spec 283), part A; the host application additions "Explore / join" and "conversation header slot".
**Owner decision (2026-12-15)**: ChatKit owns its channels: create, archive for everyone, leave, members and a channel
admin role. Groups and projects come in through a host port. Build order: web UI first, then the client API v1 and
the desktop client, all behind `me.features.channel_management` (see Q-A-1 for the exact key). The moderator is never
named on deleted messages.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md)
**Depends on**: 2.18.0 (per-viewer `close`, `deletedReason`, `webUrl`), 2.18.1 (every readable channel is listed before
its first message; this spec assumes it everywhere).

## Table of contents

- [Amendments (2026-12-15)](#amendments-2026-12-15)
- [Summary](#summary)
- [Today's model (2.18)](#todays-model-218)
- [User scenarios](#user-scenarios)
- [Data model](#data-model)
- [Coexistence with host channels and migration](#coexistence-with-host-channels-and-migration)
- [Host ports](#host-ports)
- [Roles](#roles)
- [Lifecycle](#lifecycle)
- [Permissions](#permissions)
- [Auditing](#auditing)
- [Worker mode and concurrency](#worker-mode-and-concurrency)
- [Database migrations](#database-migrations)
- [Web UI flows](#web-ui-flows)
- [Client API v1](#client-api-v1)
- [MCP exposure](#mcp-exposure)
- [Explore / join (2.21)](#explore--join-221)
- [Explorable scopes and visibility by scope (2.22)](#explorable-scopes-and-visibility-by-scope-222)
- [Conversation header slot (later)](#conversation-header-slot-later)
- [Privacy (GDPR)](#privacy-gdpr)
- [Delivery plan](#delivery-plan)
- [Success criteria](#success-criteria)
- [Out of scope](#out-of-scope)
- [Owner questions](#owner-questions)

## Amendments (2026-12-15)

Owner answers Q-A-1..Q-A-16: all as recommended. The coordinator amendments below win over any older sentence of this
spec.

**B — host ports.**

- Groups are looked up by the exact `(type, id)` pair, never by a label or a prefix.
- `ChatChannelPolicyInterface::contextOf(scopeKey): ?string` maps a scope to the client API context; ChatKit never
  assumes a scope key equals a context key. An owned channel is visible to a client API token only when
  `contextOf(scope) === token context`.
- Scope membership and reachability are checked again on every request (no cached membership in services).
- The group picker has two levels: a project (`hasChildren`, not assignable), then its roles (`project_role`).
- The people picker is host-owned: `peopleFor(actor, scope, query, limit)` (the host filters enabled, not anonymised,
  in-scope people; for a non-member moderator it is host-filtered as well).
- `membersCount` counts the people who pass the checks now (person and group rules, scope, reachable).

**C — privacy.**

- `ChatGroupSourceInterface::describe()` hides group labels from a viewer who cannot see the project (the rule shows
  as "Group not visible to you").
- Every URL handed to the browser is built from named routes.
- Private channels never appear in Explore (2.21).

**D — data and import.**

- `archived_by` and `added_by` are nullable (`SET NULL`); the moderator is never named.
- Import never refuses a name: a name ChatKit would refuse, or one already taken, is imported with `-2`, `-3` … (an
  empty or unusable name becomes `channel-<uuid8>`) and listed as `renamed`. Only an invalid key is refused. SC-003
  compares messages, mutes and per-viewer archives before and after.
- A system line whose translation key is unknown renders `chat.system_line_unknown`.
- `ChatChannelChangedEvent::$details` carries the subject's user reference (`subjectRef`) for member changes.
- `ChatChannelOpeningEvent::$origin` is `open` (default), `create` or `import`.

**E — UI and facade.**

- `?new=channel` opens *Create channel*; `?browse=channels` opens *Explore channels* (2.21).
- *Channel settings* and *Add members* sit in the conversation window header (2.19); the add-members flow has the
  project → role step.
- `ChatChannelsInterface` also offers `channelsOf(scope, limit)` and `canWrite(user, channelUuid)`.

**Owner answers relayed with amendment 2 (all as recommended).**

1. The host application's channel quota counts only `project:` conversations with at least one message; `origin: list` rows are
   ignored; `create_on_list` stays true.
2. Deleted the host application rooms are purged before the import; the importer may skip unknown rows.
3. Scope → context always goes through `contextOf()`.
4. Rejected names are imported with `-2` and reported.
5. The people picker is host-owned (`peopleFor()`).
6. A non-member moderator's picker is host-filtered; `describe()` hides the rest.

**ZKC follow-ups (2.18.1 audit, Low).**

- ZKC-L3: `ChatChannelConversations::ensure()` catches any `Throwable` per channel and logs only the class name.
- ZKC-L1/L2: only real creations count toward the per-call cap (attempts stay bounded at three per creation); a key
  refused earlier in the request is skipped for the rest of it.
- ZKC-I5: the client API's first page may create conversation rows for channels outside the token's context
  (documented in SECURITY.md; no message, no participant, hidden by the context filter).

**Client API routes: confirmed decision (the host application, 2026-12-15).** The client API routes are keyed by the channel uuid
under `/chat/v1/channels…` (`POST channels`, `GET|PATCH channels/{uuid}`, `POST|DELETE channels/{uuid}/archive`,
`POST channels/{uuid}/leave`, `GET|POST channels/{uuid}/members`, `DELETE channels/{uuid}/members/{ruleId}`,
`POST …/{ruleId}/role`, `GET channels/scopes`, `GET channels/people`, `GET channels/groups`), mirroring the web routes.
They replace the `conversations/{uuid}/channel…` rows of the [Client API v1](#client-api-v1) table. The host application's three
binding conditions, each coded and tested:

1. **Links both ways:** every conversation payload (client API and web JSON) carries `channel: {uuid, visibility,
   archived, myRole}` for a ChatKit-owned channel and `channel: null` otherwise; every channel payload carries
   `conversationUuid`.
2. **Feature flags gate the routes:** without `me.features.channelManagement` every channel route answers `404
   not_found`; without `channelCreate` `POST channels` answers `403 create_forbidden`. docs/API.md lists every route
   with its error codes.
3. **Access on every request:** each route checks the token's context and VIEW (SEE) on each call, before reading the
   body; a channel the caller cannot see (private, archived, out of context, unknown) answers `404`, never `403`.

**Other implementation choices (2.19.0).**

- Member changes write one system line with a count ("Ana added 3 members") instead of one line per person.
- Without a page context the web API has no default scope (`defaultScope(…, null, null)`); the dock asks
  `GET channels/scopes` and preselects the policy's default.

## Summary

ChatKit gains its own channel store. A channel is a ChatKit row with a name, a description, a visibility (public or
private), an archived state that applies to everyone, and membership rules: people (each with a role, `admin` or
`member`) and host groups (user groups, project roles, …) resolved through a new host port. Who may create channels
and who moderates them stay host decisions, asked through a policy port. Host-owned channels
(`ChatChannelSourceInterface`) keep working unchanged and can live next to ChatKit-owned ones; the host application moves its spec 184
rooms into ChatKit with an idempotent import that keeps every conversation and message.

Everything is off until a profile sets `channels.enabled: true`. The web UI ships first, then the client API v1 and
the desktop client, behind one `me.features` flag.

## Today's model (2.18)

Read from the code at `v2.17.0` + the 2.18.0 draft (PR #166):

- `ConversationKind::Channel` conversations are keyed by `nowo_chat_conversation.channel_key` (unique, binary
  collation, `ChatChannelKey` format rule LQ). The row is created on first open (`ChatService::openChannel()` →
  `createChannel()`, `ChatChannelOpeningEvent` may veto); 2.18.1 lists every readable channel even before that.
- Everything else about a channel comes from the host: `ChatChannelSourceInterface` (`channelsFor`, `find`,
  `contextChannel`, `canUse`, `members`) returning the `ChatChannel` value (`key`, `label`, `readOnly`, `subtitle`,
  `icon`), with the optional companions `ChatChannelWritePolicyInterface` and `ChatChannelMentionPolicyInterface`.
- ChatKit stores no channel name, no membership and no role. `nowo_chat_participant` is per-viewer state only (read
  cursor, mute, per-viewer archive = 2.18 "close", auto-reply time).
- "Archive" in ChatKit is per viewer (`ChatService::archive()`); a channel is read only for everyone only when the host
  says `ChatChannel::$readOnly`.
- `ChatVoter::MODERATE` = support agent (`ChatAccessPolicyInterface::isSupportAgent()`) who can view the conversation.
  A moderator deletion shows "Removed by a moderator"; the client API exposes `deletedReason: moderator`, never a name.
- The host application implements rooms host-side (spec 184: `ChatRoomChannel`, `ChatChannelMember` rules person / group /
  project role with an `admin` flag on person rules, `RoomChannelAccess`, `RoomChannelManager`, *Browse channels*).
  Its keys are `channel:<uuid>`. This spec moves that model into ChatKit.

## User scenarios

- **US-01 (P1)**: a person allowed by the host creates `#design-review` (private), adds two people and the *Design*
  user group; everyone it reaches sees it in the dock at once, before any message.
- **US-02 (P1)**: the creator is the channel's admin; they rename it, change the description, make it public and add
  the *Project Atlas / any role* rule.
- **US-03 (P1)**: an admin archives the channel for everyone: it becomes read only for all members, leaves *Explore*,
  and can be unarchived by an admin or a moderator.
- **US-04 (P1)**: a member who joined personally leaves; the channel disappears from their list. The last admin cannot
  leave or step down until another admin exists.
- **US-05 (P1)**: someone creates `#dеsign-review` with a Cyrillic `е` in the same organisation: refused as a
  look-alike of an existing name.
- **US-06 (P1)**: the desktop client (token with `chat:read` + `chat:write`) does US-01..US-04 through the client API v1,
  retries a create with the same `Idempotency-Key` and gets the same channel back.
- **US-07 (P2, 2.21)**: a person opens *Explore channels*, finds a public channel of their organisation and joins it;
  private channels they cannot see are never listed, in the web or the API.
- **US-08 (P2, later)**: the conversation header shows host actions (for example *Open project*, *Start call*) that the
  host's provider returns for this viewer.
- **US-09 (P1)**: a host that keeps its own `ChatChannelSourceInterface` and never enables `channels` sees no change.
- **US-10 (P2)**: a moderator who is not a member archives a private channel that broke the rules, without being able
  to read its messages; members see "A moderator archived the channel".

## Data model

### `nowo_chat_channel` (new)

| Column | Type | Notes |
|--------|------|-------|
| `id` | int, PK | |
| `uuid` | uuid string, unique | Public id (`PublicIdTrait`). Exposed as `channel.uuid`. |
| `conversation_id` | FK → `nowo_chat_conversation.id`, unique, `ON DELETE CASCADE` | Created in the same unit of work as the channel; the conversation's `channel_key` is `<key_prefix><uuid>`. |
| `scope_key` | varchar(120), binary collation | The host scope the channel belongs to (the host application: `instance`, `org:<id>`). Same format rule as `ChatChannelKey`. |
| `name` | varchar(60) | As entered, after normalisation (see [Lifecycle](#lifecycle)). |
| `name_key` | varchar(240), binary collation | Look-alike skeleton of the name. **Unique with `scope_key`** (`uniq_nowo_chat_channel_name`). |
| `description` | varchar(250), nullable | Shown as the `ChatChannel` subtitle (cut to 160). |
| `visibility` | varchar(16) enum `public` \| `private` | |
| `archived_at` | datetime, nullable | Archived for everyone. |
| `archived_by_*` | user reference, nullable, `SET NULL` | Every user-reference mode (`relation` / `id`). |
| `created_by_*` | user reference, nullable, `SET NULL` | |
| `created_at`, `updated_at` | datetime | |
| `version` | int | Optimistic version for settings edits (`expectedVersion`). |

Indexes: `(scope_key, visibility, archived_at)` for *Explore*; `(conversation_id)` unique.

### `nowo_chat_channel_rule` (new)

One row per membership rule.

| Column | Type | Notes |
|--------|------|-------|
| `id` | int, PK | |
| `uuid` | uuid string, unique | Public id of the rule (API `ruleId`). |
| `channel_id` | FK → `nowo_chat_channel.id`, `ON DELETE CASCADE` | |
| `kind` | varchar(16) enum `user` \| `group` | |
| `user_*` | user reference, nullable | `kind = user` only; `ON DELETE CASCADE` (an erased person loses the rule). |
| `group_type` | varchar(32), nullable | `kind = group` only. Opaque host type, e.g. `user_group`, `project_role`. |
| `group_id` | varchar(120), nullable, binary collation | `kind = group` only. Opaque host id, e.g. `<project uuid>:*`. `ChatChannelKey` format rule. |
| `role` | varchar(16) enum `admin` \| `member` | Only `user` rules can be `admin`; group rules are always `member`. |
| `added_by_*` | user reference, nullable, `SET NULL` | |
| `created_at` | datetime | |

Unique keys: `(channel_id, user_*)` and `(channel_id, group_type, group_id)`. Index `(user_*)` for "my channels",
`(group_type, group_id)` for "channels of my groups".

### Unchanged tables

- `nowo_chat_conversation`: a ChatKit-owned channel is a `ConversationKind::Channel` row like any other; its
  `channel_key` carries the owned prefix. No new column.
- `nowo_chat_participant`: still per-viewer state only. Membership is **never** read from it (a participant row of a
  person who left keeps their read cursor and is ignored).
- `nowo_chat_idempotency`: reused for the create / members / join keys (scoped hash as in 2.5).

### Value objects and enums (new)

`ChatChannelVisibility` (`Public`, `Private`), `ChatChannelRole` (`Admin`, `Member`), `ChatChannelRuleKind` (`User`,
`Group`), `ChatGroupRef {type, id}`, `ChatGroupView {ref, label, memberCount|null, icon|null}`,
`ChatChannelSettingsView`, `ChatChannelRuleView`, `ChatChannelDecision {allowed, reason}`, `ChatChannelChange` (audit
enum, see [Auditing](#auditing)).

## Coexistence with host channels and migration

### Resolution order

An internal `ChatChannelResolver` sits in front of every channel lookup that today goes to the host source gate
(`ChatAccess::channel()`, listings, realtime recipients, mentions, push, digest, search, client API, 2.18.1 listing):

1. A key that starts with the profile's `channels.key_prefix` is answered **only** by the ChatKit store
   (`ChatOwnedChannels`). A host source answer for such a key is ignored and logged once per request (warning, class
   name only): a host cannot shadow a ChatKit-owned channel.
2. Any other key goes to the host `ChatChannelSourceInterface` exactly as today.
3. Listings merge both lists; a key returned by both is taken from ChatKit.

The ChatKit store answers the same questions as the host port (`channelsFor`, `find`, `canUse`, `members`, `canWrite`,
`canMentionAll`) from its own rows and the host group port, so the rest of the bundle (voter, presenter, realtime,
push, digest, search, mention inbox, client API) keeps one code path.

### Backward compatibility

- `channels.enabled: false` (the default): no new route, no new menu, the resolver goes straight to the host source,
  `me.features.channelManagement` is `false`. The two new tables exist (schema update) but stay empty.
- `ChatChannelSourceInterface`, `ChatChannel`, `ChatChannelWritePolicyInterface` and
  `ChatChannelMentionPolicyInterface` are unchanged. A host may keep host-owned channels for some keys (the host application:
  `project:<uuid>`) and let ChatKit own others.
- `ChatChannel` gains no required argument; a ChatKit-owned channel is presented with the same value (`label` = name,
  `subtitle` = description, `readOnly` = archived, `icon` = null; the dock draws the private lock from the channel's
  visibility, see [Web UI flows](#web-ui-flows)).

### Migrating host channels into ChatKit (the host application rooms)

- New optional port `ChatChannelImportSourceInterface::channels(?string $afterKey, int $limit): iterable<ChatChannelImport>`
  (`key`, `uuid`, `scopeKey`, `name`, `description`, `visibility`, `archivedAt`, `createdBy`, `createdAt`, `rules`:
  person + role, or group ref).
- Command `nowo:chat:channels:import [--dry-run] [--batch=100] [--after-key=…]`:
  - The imported channel keeps its **key** (the host application: `channel:<uuid>`; set `channels.key_prefix: 'channel:'`) and its
    **uuid**, so the existing conversation row, messages, threads, pins, links, read cursors and deep links stay.
  - One unit of work per channel; idempotent by key (a second run updates nothing it already holds; `--dry-run` reports
    adds, skips and refusals). A name that collides as a look-alike inside its scope is imported with a numeric suffix
    (`name-2`) and reported, never merged.
  - The conversation row is created when missing (2.18.1 lists the channel anyway).
- Because the owned prefix wins (rule 1 above), an imported key is served by ChatKit the moment its row commits, even
  while the host source still answers it: no read-only window, no double answer. The host then removes its source for
  those keys and drops its own tables in its own release.
- Rollback: disabling `channels.enabled` sends the owned prefix back to the host source (rows kept); the host can
  re-enable its source until it drops its tables.

## Host ports

All framework-free (REQ-ARCH-001 rules 1 and 3), asked on every request, never memoised across requests.

### `ChatChannelPolicyInterface` (required when `channels.enabled`)

```php
interface ChatChannelPolicyInterface
{
    /** Scopes the user is active in (deny by default: [] = no ChatKit-owned channel at all). */
    public function scopesOf(ChatUserInterface $user): array;            // list<string>

    /** The scope a new channel goes to from this page / client context (null = ask the user to pick one of scopesOf()). */
    public function defaultScope(ChatUserInterface $user, ?ChatRequestContext $page, ?string $clientContext): ?string;

    /** "Create chat channels": may the user create one more channel in the scope (plan limits included)? */
    public function canCreate(ChatUserInterface $user, string $scopeKey): ChatChannelDecision; // reason: forbidden|limit_reached

    /** Moderates every channel of the scope without being a member (manage, archive, members; never read a private channel). */
    public function isModerator(ChatUserInterface $user, string $scopeKey): bool;
}
```

The build fails when `channels.enabled` is true and no policy is aliased. The host application maps `canCreate()` to its existing
"Create chat channels" permission and plan limit (spec 180), `isModerator()` to platform managers and organisation
admins inside the scope (owner decision 2026-11-09: never across organisations).

### `ChatGroupSourceInterface` (optional; without it only people can be members)

```php
interface ChatGroupSourceInterface
{
    /** Group refs the user belongs to in the scope (one call per request for "my channels"). */
    public function groupsOf(ChatUserInterface $user, string $scopeKey): array;          // list<ChatGroupRef>

    /** Everyone in these groups (realtime recipients, push, digest, mention @channel). */
    public function members(array $groups, string $scopeKey): array;                     // list<ChatUserInterface>

    /** Labels and member counts for display; unknown refs are left out (shown as "Unknown group"). */
    public function describe(array $groups, string $scopeKey): array;                    // array<string, ChatGroupView>

    /** Groups the actor may add, for the picker. */
    public function search(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit): array; // list<ChatGroupView>

    /** May the actor add this group to a channel of the scope? Asked again on every add. */
    public function canAssign(ChatUserInterface $actor, ChatGroupRef $group, string $scopeKey): bool;
}
```

A group ref is opaque to ChatKit (`type` ≤ 32 bytes `[a-z0-9_]`, `id` follows the `ChatChannelKey` rule). Membership
is always re-read: a person removed from a user group in the host loses the channel on their next request.

### Existing ports reused

- `ChatAccessPolicyInterface::isReachable()`: a disabled account is never a member, whatever the rules say.
- `ChatDirectoryInterface`: the people picker (`contactsFor`) and uuid lookups for added people.
- `ChatConversationContextInterface` / `ChatClientContextPolicyInterface`: the client context of a ChatKit-owned
  channel is its `scope_key` (ChatKit answers it itself; the host's context policy still decides `allows()` /
  `includes()`).
- `ChatChannelOpeningEvent`: still dispatched when the conversation row of a new channel is created, so a host veto keeps
  working; a veto refuses the create (`create_forbidden`).

## Roles

- **admin** (person rule only): rename, description, visibility, archive / unarchive, add and remove rules, promote and
  demote, plus everything a member does. `@channel` / `@here` allowed (subject to `limits.mention_all_per_hour`).
- **member** (person rule with role `member`, or any group rule): read, write while not archived, leave (person rule
  only), close for themselves.
- **creator default**: the creator gets a person rule with role `admin`. ChatKit records `created_by` for audit only;
  being the creator grants nothing after a demotion.
- **moderator** (host policy, not a role stored by ChatKit): everything an admin does on channels of the scope, without
  being a member, except that (2.47) on a private channel they are not a member of they may not add members
  (themselves included) or make it public — both would let them read it. A moderator who is not a member never reads
  the messages of a private channel (no `VIEW`); on a
  public channel they read like anyone who could join. A moderator is never shown by name: system lines say "A
  moderator …" (Q-A-6), and the existing "Removed by a moderator" rule is unchanged.
- Admin via a group (for example "project managers are admins") is out of scope (Q-A-4).

## Lifecycle

### Create

- Input: `name`, `description?`, `visibility` (`public` default, Q-A-5), `scope?` (only when the policy gives no
  default), `members.users[]` (uuids), `members.groups[]` (`{type, id}`).
- **Name rules** (`ChatChannelName`):
  - trimmed, a leading `#` dropped, Unicode NFC, inner whitespace runs collapsed to one space;
  - 2–60 characters after that (the host application's spec 184 bounds);
  - refused, never cleaned: control, format (bidi overrides, zero-width), surrogate, private-use, line / paragraph
    separators (the `ChatChannelKey` character classes), and emoji-only names (Q-A-3);
  - **mixed scripts** refused (`name_mixed_script`): Latin with Cyrillic or Greek letters in one name (digits, `-`, `_`,
    `.` and spaces are script-neutral). With ext-intl the `Spoofchecker` single-script check runs; without it ChatKit's
    shipped script table does the same check.
- **Uniqueness per scope**: `name_key` = the look-alike skeleton: NFKC case fold, then ChatKit's shipped confusable
  fold (Cyrillic / Greek homoglyphs to Latin, `0`→`o`, `1`/`l`/`|`→`i`, `rn`→`m`, separators `-`, `_`, `.`, space
  folded to one), then accents stripped. `(scope_key, name_key)` is a unique key, so two concurrent creates of
  `design-review` and `Design_Review` cannot both win: the loser gets `409 name_taken`. Archived channels keep their
  name (Q-A-9).
- **Members**: every person must be reachable and in the scope (`ChatDirectoryInterface` + `isReachable()` +
  `scopesOf()`); every group must pass `canAssign()`. One refusal refuses the whole create (`unknown_member` /
  `member_not_allowed`, the offending uuids or refs listed). Up to `channels.max_rules_per_request` (default 50) rules
  per request.
- One unit of work: channel row, conversation row (via `ChatChannelOpeningEvent`), creator rule, member rules,
  idempotency claim, system line "*Ana created the channel*". Side effects after commit: realtime `channel` hint to
  every reached member (the 2.18.1 listing picks it up), `ChatChannelChangedEvent(created)`.

### Rename and description

Admins and moderators. Same name rules and uniqueness as create; a rename to the same `name_key` with different
spelling (case, separators) is allowed. Optional `expectedVersion`: stale → `409 channel_conflict`. Each change posts
a system line ("*Ana renamed the channel to #design*") and dispatches `ChatChannelChangedEvent(renamed |
description_changed)`.

### Privacy

Public ↔ private by admins and moderators. Public → private keeps every existing rule (joined people stay). Private →
public makes it discoverable in its scope. A system line is posted; `ChatChannelChangedEvent(visibility_changed)`.

### Archive and unarchive for everyone

Admins and moderators. Archived: read only for every member (`ChatChannel::$readOnly`; send / edit / react / pin /
links refused as today), out of *Explore*, still listed for its members (dock "Archived channels" section, the 2.18
`closed` filter untouched), no `@channel`, no new rules, no join. Unarchive restores everything. Unrelated to the
per-viewer **close** of 2.18 (both can be true). System line; `ChatChannelChangedEvent(archived | unarchived)`.

### Leave

A person with a person rule removes it. Refused:

- `409 last_admin` when they are the only admin and the channel has other members (a sole remaining person may leave;
  the channel stays, admin-less, for moderators to act on — Q-A-8);
- `422 leave_through_group` when they would still be a member through a group rule (they are told which group; they can
  close it for themselves instead — Q-A-7).

Leaving keeps their messages and their participant row (read cursor) and drops them from realtime recipients after the
commit. System line "*Ana left the channel*" (Q-A-6).

### Last-admin protection

The invariant "a channel with at least one other member has at least one admin among its person rules" is checked
under the channel row lock for: leave, demote, remove a person rule. Moderators bypass it (they can remove or demote
the last admin, which leaves the channel admin-less until they promote someone). Erasure (GDPR) also bypasses it.

### Members add, remove, promote, demote

- Add people or groups: admins and moderators (2.47: a moderator only on a channel that is public or that they are a
  member of — this narrows the re-staffing of Q-A-8). Same checks as create; an existing rule is a no-op (reported as
  `unchanged`). A person added as `admin` directly is allowed for admins and moderators.
- Remove a rule: admins and moderators; removing one's own person rule is a leave.
- Promote / demote (`role`): person rules only (`422 not_a_person`).
- Changes post one system line per request ("*Ana added Luis and Design*"), drop the realtime recipient cache after
  commit, and dispatch one `ChatChannelChangedEvent(member_added | member_removed | role_changed)` per rule.

### Join (2.21)

A person in the scope joins a public, unarchived channel: a person rule with role `member`. Already a member → no-op
(`joined: true`). Private, archived, out of scope or unknown → `404` (never `403`).

## Permissions

New voter `ChatChannelVoter` on a `ChatChannelSubject` (channel row + viewer), deny by default, re-read every request:

| Attribute | Granted to |
|-----------|-----------|
| `nowo_chat.channel.create` (subject: scope key) | `channels.enabled` and `canCreate(user, scope)->allowed` and scope ∈ `scopesOf(user)` |
| `nowo_chat.channel.see` | member; or public channel in one of the user's scopes; or moderator of its scope |
| `nowo_chat.channel.join` | public, unarchived, in scope, not yet a member, reachable |
| `nowo_chat.channel.leave` | has a person rule |
| `nowo_chat.channel.manage` (rename, description, visibility, members, roles) | admin who is still a member and in scope; or moderator of its scope |
| `nowo_chat.channel.archive` | same as manage |

The existing `ChatVoter` keeps its attributes. For ChatKit-owned channels `VIEW` = member (group rules resolved through
`groupsOf()`), `SEND` = member and not archived, `MODERATE` (message deletion) = support agent as today **or** channel
moderator of the scope who can view it. Every lookup of an unknown, private-and-not-visible, or out-of-scope channel is
`404`; `403` only for a channel the viewer may see but not act on (`manage_forbidden`), exactly as the web answers.

## Auditing

- One event, dispatched after commit: `ChatChannelChangedEvent {change: ChatChannelChange, channelUuid,
  conversationUuid, scopeKey, actorRef, actorCapacity: admin|moderator|member|system, origin: web|client_api|mcp|import,
  details}` where `details` holds ids and enum values only (old/new visibility, rule uuid, rule kind, group ref, role),
  plus `old`/`new` name on rename (names are not personal data; descriptions are not carried).
- `ChatChannelChange`: `created`, `renamed`, `description_changed`, `visibility_changed`, `archived`, `unarchived`,
  `member_added`, `member_removed`, `role_changed`, `joined`, `left`, `imported`.
- Refusals that matter for security (`manage_forbidden` on a visible channel, `create_forbidden`, look-alike refusals)
  dispatch the existing `ChatClientApiDeniedEvent` on the client API and a new `ChatChannelDeniedEvent` on the web, ids
  only, so the host can rate-alert.
- The host application maps the event to its `chat.channel_changed` audit row (Admin → User → Activity), as spec 184 does today.
- Client API writes also dispatch `ChatClientApiWriteEvent` (`channel_create`, `channel_update`, `channel_archive`,
  `channel_unarchive`, `channel_leave`, `channel_members`, `channel_join`).

## Worker mode and concurrency

REQ-RUNTIME-003, [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md) patterns:

- **Worker mode** (kernel reset false): no channel, rule, group or policy answer is kept in a service between requests.
  Per-request memo (the viewer's group refs, used by the listing, the voter and recipients in one request) lives in a
  `ChatChannelRequestMemo` keyed by the main request and implementing `ResetInterface`; Igor runs on the new services.
- **Write units**: every action is one `ChatKitWrites::runRecovering()` unit on ChatKit's private manager; side effects
  (realtime, events, push, recipient cache drop) after commit. Lost savepoint: roll back to the entry level, close the
  connection if that fails, rethrow the original exception (house pattern).
- **Locks**:
  - Create: the `(scope_key, name_key)` unique key decides; a duplicate-key violation answers `409 name_taken`, never
    `CONFLICT_001`. The `Idempotency-Key` row is claimed in the same unit: a retry racing the first attempt replays.
  - Settings, archive, rules, roles, leave, join: `ChatKitRowLock` exclusive on the `nowo_chat_channel` row first, then
    the conversation row (`lockActivity`), always in that order (no deadlock with send, which locks only the
    conversation). The last-admin count and the archived flag are read **under** that lock.
  - Send vs archive: send already locks the conversation row; archive takes it after the channel row, so a message
    either commits before the archive or is refused after it. Covered by a two-process test.
  - Settings edits carry `expectedVersion`; without it the last writer wins (web forms always send it).
  - Batch operations (several rules) sort by id before locking.
- **Conflicts**: deadlocks / lock waits answer 409 `CONFLICT_001` + `Retry-After` (or `CONFLICT_002` when the request
  already committed), as every ChatKit route.
- **Tests**: two worker processes on MySQL, MariaDB and PostgreSQL: concurrent creates of look-alike names, two admins
  leaving at once (exactly one refused), demote vs leave of the last two admins, archive vs send, join retry with the
  same key, import run twice in parallel.

## Database migrations

- 2.19.0 adds `nowo_chat_channel` and `nowo_chat_channel_rule` (no change to existing tables). ChatKit ships no
  Doctrine migration class (house rule): UPGRADING gives the `doctrine:migrations:diff` path, the expected DDL for
  MySQL 8 / MariaDB 11 / PostgreSQL 16, and the binary collations that `ChannelKeyCollationListener` extends to
  `scope_key`, `name_key` and `group_id`.
- `StringReferenceSchemaGuard` and `UserReferenceListener` cover the new user-reference columns in both modes.
- Hosts that never enable `channels` still get the empty tables (one schema for every profile); `doctrine:schema:validate`
  stays clean.
- Data migration for host channels: `nowo:chat:channels:import` (above). Nothing runs automatically.

## Web UI flows

Web first (owner order), dock and full page, no-JavaScript page mode kept, UiKit tokens, strict CSP, WCAG 2.1 AA, seven
locales, Modern Web Guidance (dialogs, combobox, menus), UiKit form actions primary first.

1. **New channel**: sidebar "Channels" section header gets **+** (only when `channel.create` is granted for a scope).
   A UiKit dialog (`<dialog>`, focus trap, Escape) with name (live `#` preview and inline errors from the server,
   `aria-describedby`), description, visibility radio (Public / Private with a one-line explanation), scope select only
   when several scopes and no default, and a members combobox mixing people (`contactsFor`) and groups (`search`).
   Submit → CSRF, `Idempotency-Key` from the dock, opens the new channel.
2. **Channel header** (ChatKit-owned): name, lock icon for private, archived badge; a **Channel settings** item in the
   header menu for `manage`, **Leave channel** for `leave`, and the 2.18 per-viewer **Close** for everyone.
3. **Channel settings** panel (dialog on the dock, page in page mode): *About* (name, description, visibility,
   Archive / Unarchive with a confirmation naming the consequence "read only for everyone") and *Members* (rules list:
   people with role badge and menu Promote / Demote / Remove; groups with label and member count, Remove; **Add
   members** combobox). Read-only view for members without `manage`.
4. **Archived banner** in the timeline: "This channel was archived by Ana on 12 Dec" ("by a moderator" when a
   moderator did it) with **Unarchive** for those allowed; the composer is replaced by the banner.
5. **Leave** confirmation dialog; errors `last_admin` (with "Make someone admin" shortcut) and `leave_through_group`
   (with "Close it for me instead").
6. **System lines** for every change, rendered per reader in their locale.
7. **Explore channels** (2.21): sidebar link and page/dialog with search, cursor paging, rows `#name`, description,
   member count, **Join** / **Open**.
8. **Header actions slot** (later, not in 2.21): see below.

## Client API v1

All routes below need `client_api.writes: true` and `channels.enabled: true` (else **404**), scopes `chat:read` +
`chat:write` for writes (`403 insufficient_scope`), the same voters as the web, CSRF-free (stateless token), and the
2.5 budgets (`writes_per_token_per_minute`, the person's action budget). Unknown / invisible / foreign-context uuids are
**404** (audited); 403 only where the web answers 403.

| Route | Body | Answer |
|-------|------|--------|
| `POST conversations` | `{type: "channel", name, description?, visibility?, scope?, members?: {users: [uuid], groups: [{type, id}]}}`; **`Idempotency-Key` required** | `201 {conversation, channel}`; replay `200 {…, replayed: true}` |
| `GET conversations/{uuid}/channel` | — | `{channel}` |
| `PATCH conversations/{uuid}/channel` | `{name?, description?, visibility?, expectedVersion?}` | `{channel}` |
| `POST` / `DELETE conversations/{uuid}/archive` | — | `{channel}` (archive / unarchive for everyone) |
| `POST conversations/{uuid}/leave` | — | `{ok: true}` |
| `GET conversations/{uuid}/channel/members?cursor=` | — | `{rules: [ChannelRule], nextCursor}` |
| `POST conversations/{uuid}/channel/members` | `{users?: [{uuid, role?}], groups?: [{type, id}]}`; **`Idempotency-Key` required** | `{added: [ChannelRule], unchanged: [ruleId]}` |
| `PATCH conversations/{uuid}/channel/members/{ruleId}` | `{role: "admin" \| "member"}` | `{rule}` |
| `DELETE conversations/{uuid}/channel/members/{ruleId}` | — | `{ok: true}` |
| `GET channels/groups?q=&limit=` | — | `{groups: [ChatGroupView]}` (picker; `canAssign` filtered) |
| `GET channels?q=&cursor=` (2.21) | — | see [Explore / join](#explore--join-221) |
| `POST channels/{key}/join` (2.21) | **`Idempotency-Key` required** | `{conversation}` |

`channel` object: `{uuid, key, name, description, visibility, archived, archivedAt, archivedBy: {name}|{moderator: true}|null,
scope, version, membersCount, myRole: "admin"|"member"|null, permissions: {manage, archive, leave, addMembers}}`.
`ChannelRule`: `{ruleId, kind: "user"|"group", role, user?: {uuid, name, initials, avatarUrl}, group?: {type, id,
label, memberCount}, addedAt}`. The existing `conversation` object gains `channel: {uuid, visibility, archived, myRole}`
for ChatKit-owned channels (null otherwise) and keeps `webUrl` (2.18).

**Errors** (`{ok: false, error, code?, details?}`):

| Status | `error` | When |
|--------|---------|------|
| 400 | `idempotency_key_required`, `invalid_body` | missing key; malformed JSON / wrong types |
| 403 | `insufficient_scope`, `feature_disabled`, `create_forbidden`, `limit_reached`, `manage_forbidden` | as named; `manage_forbidden` only on a channel the caller can see |
| 404 | `not_found` | unknown, private-not-visible, foreign context, feature off |
| 409 | `name_taken` (`details.similarTo` = the existing name only when the caller can see that channel), `last_admin`, `channel_conflict` (stale `expectedVersion`), `archived` (rules on an archived channel), `CONFLICT_001/002` | |
| 422 | `invalid_name` (`details.reason`: `length`, `characters`, `mixed_script`, `emoji_only`), `description_length`, `unknown_member`, `member_not_allowed`, `not_a_person`, `leave_through_group`, `too_many_rules`, `idempotency_mismatch`, `unsupported_field` | |
| 429 | `rate_limited` + `Retry-After` | budgets |

**`me.features`** (2.19): `channelManagement: bool` (true when `channels.enabled`, writes on, and the token holds
`chat:write`; Q-A-1 on the key name), `channelCreate: bool` (the person may create in at least one scope now). 2.21 adds
`channelExplore` (the header slot adds `headerActions` later). `me.channels: {scopes: [{key, label, canCreate}], nameMinLength: 2,
nameMaxLength: 60, descriptionMaxLength: 250}` so Desktop validates before sending.

OpenAPI (`docs/openapi`) and API.md updated with the parity test, as for every client route.

## MCP exposure

ChatKit ships no MCP server; the host application's MCP tools call ChatKit services (as its `chat_*` tools do today). 2.19 adds the
framework-free facade `ChatChannelsInterface` (`create`, `update`, `archive`, `leave`, `rules`, `addRules`,
`removeRule`, `setRole`, `explore`, `join`) taking the acting `ChatUserInterface` and an `origin` (`mcp`), returning the
same views as the client API and throwing `ChatChannelActionException` with the same error codes. Same voters, same
budgets, same events (`origin: mcp`). Recommended the host application tools: `chat_channel_list` (exists) extended with
`visibility`/`archived`, `chat_channel_explore`, `chat_channel_join`, `chat_channel_create`, `chat_channel_update`,
`chat_channel_archive`, `chat_channel_leave`, `chat_channel_members`, `chat_channel_member_add`,
`chat_channel_member_remove` (Q-A-12 on which ship enabled).

## Explore / join (2.21)

- `GET channels?q=&cursor=&limit=` (`chat:read`): `{channels: [{key, name, description, membersCount, joined,
  canJoin}], nextCursor}`, ordered by name (`name_key`), at most 50 per page, opaque cursor (2.4 `ChatClientCursor`).
- **Which channels**: exactly the web's *Explore channels* list: public, unarchived ChatKit-owned channels of the
  caller's scopes **in the request's client context**; plus the caller's own archived channels (`joined: true`,
  `canJoin: false`). Private channels are listed only to their members (`joined: true`) — never to moderators who are
  not members (Q-A-10). `q` matches the name and the description, case and accent insensitive, on the skeleton too
  (searching `design` finds `Dеsign`).
- `membersCount` = distinct reachable people now (rules resolved through the group port in one call per page);
  `canJoin` = the `channel.join` voter.
- `POST channels/{key}/join` (`chat:write`, `Idempotency-Key` required): `{conversation}`; already joined → same answer.
  `404` for private-not-member, archived, out-of-scope, unknown and look-alike keys (403/404 parity: never `403`). The
  key is URL-encoded in the path (`channel%3A<uuid>`); the uuid form `channels/{uuid}/join` is accepted too (Q-A-11).
- Host-owned channels (`ChatChannelSourceInterface`) are **not** listed: they have no public/private notion. A host
  that wants them in *Explore* implements the optional `ChatChannelDiscoveryInterface::discoverable(user, scope, query,
  cursor)` companion (2.21, optional; the host application does not need it).
- Web: the *Explore channels* page and dialog use the same service (`ChatChannelExplorer`) and the same answer.

**Implementation notes (2.21.0).**

- Rows also carry `uuid`, `conversationUuid`, `visibility`, `archived` and `membersCountCapped`, all part of the client
  contract (always present; `conversationUuid` set for every ChatKit-owned row, `null` with `uuid` and `visibility`
  for host rows). The six fields above keep their names and types; `canJoin` is always `false` when `joined` is
  `true`. Desktop joins by the lower-case uuid (Q-A-11).
- `limit` defaults to 50 and is clamped to 1–50; a page reads at most 500 channels, so a filtered page may hold fewer
  rows than `limit` (or none) with a `nextCursor`; an invalid cursor is `400 invalid_cursor`.
- `membersCount` (audit ZMH-L1): one group-port call per channel that has group rules (`ChatGroupSourceInterface::
  members()` answers one union per call), memoised per request, at most 1000 candidates examined; the additive
  `membersCountCapped: true` marks a lower bound. Host rows are clamped to 1000 the same way.
- A replayed join answers the membership now: `409 not_member` after a leave (audit ZMH-I4). Hosts have no veto on a
  self-join beyond `scopesOf()` and reachability (audit ZMH-I2).
- `ChatChannelDiscoveryInterface::discoverable()` also takes `int $limit`, and its rows (`ChatDiscoveredChannel`) are
  listed after ChatKit's channels, scope by scope, read only (`canJoin: false`, `uuid: null`): joining a host channel
  happens in the host. Wired with `channels.discovery_source`.
- `ChatChannelsInterface::join()` answers `{channel, replayed}` (the `channel` view; MCP tools read the conversation
  through it); the client API answers `{conversation}` (the object of `GET conversations/{uuid}`).
- `me.features.channelExplore` has the value of `channelManagement` (the host application condition 2: every channel route is
  offered with it). `channel.join` also needs the person to be reachable now.
- Web: a dialog (dock button next to *New message*, `?browse=channels`), no separate page.

## Explorable scopes and visibility by scope (2.22)

Host request CK-EXPLORE-SCOPES (2026-12-17): a scope that spans every tenant (e.g. `instance`) must keep the channels
people are already members of, while nobody outside a chosen group finds or joins its public channels, and its
channels stay private unless the host allows otherwise. `scopesOf()` alone cannot express it: it also decides
membership.

- **`ChatChannelExplorePolicyInterface::explorableScopesOf(ChatUserInterface): list<string>`** (optional; the policy
  service implements it). Default: `scopesOf()`. Only scopes also in `scopesOf()` are kept.
  - *Explore* (web, client API, MCP) lists public channels only of these scopes; the person's own channels are listed
    whatever their scope (as before, private and archived ones included).
  - `channel.join` and the `channel.see` rule for non-members of a public channel use these scopes: a public channel
    outside them answers the same `404 not_found` as an out-of-scope one (join and look-up, never `403`), and the join
    asks again under the channel row lock.
  - Membership, reading, writing, recipients, counts, moderators and the creation scopes keep using `scopesOf()`.
- **`ChatChannelVisibilityPolicyInterface::allowsPublic(?ChatUserInterface $actor, string $scopeKey): bool`**
  (optional; default `true`). Asked when a channel is created public, when a channel is made public (again under the
  lock) and on import (`$actor` null). Refusal: `403 visibility_forbidden` (web, client API and facade; audited with
  `ChatChannelDeniedEvent`). Making a channel private is never refused; existing public channels stay public until
  changed. Exposed as `canCreatePublic` per scope (`GET channels/scopes`, web and client API) and
  `permissions.makePublic` on the `channel` object; the dock checks and locks *Private* when public is not allowed.
- **Import:** a public channel of a scope that may not hold public channels is imported private and reported
  (`madePrivate`, and "N made private" in `nowo:chat:channels:import`); the import source can also hand a channel in as
  private itself. A re-run skips what ChatKit holds.
- Worker mode: `explorableScopesOf()` is memoised on the main request only (and asked once per Explore page);
  `allowsPublic()` is never memoised.
- Audit ZMI (2.22): a port that throws denies (no explorable scope / private only, class names logged); the
  under-lock refusal is audited; unarchiving a public channel where the person may no longer make it public brings it
  back private; decorators of the policy must forward both interfaces.

## Conversation header slot (later)

The host application asks for a per-conversation host action provider `(conversation, viewer) -> {key, label, icon, url, dialog}`,
rendered escaped by the dock only when present and exposed later as `headerActions` in the client API.

**Decision proposed (Q-A-13): ChatKit's own framework-free port, rendered with UiKit's `header_slot` partial.**

UiKit 2.84 (`HeaderSlot\HeaderActionsProviderInterface::actions(string $subjectType, string $subjectId,
?UserInterface $viewer): iterable<Action>`, PR #200, still a draft) fits the *rendering* but not the *port*:

1. Its viewer is Symfony's `UserInterface` read from the token storage. ChatKit's host ports take `ChatUserInterface`
   (REQ-ARCH-001 rule 3; 2.0 removed the last framework-typed ports), and on the client API the viewer is the token
   principal's chat participant, not a session user.
2. The client API needs a stable `key` and a JSON shape; `View\Action` has no key and carries web-only fields (CSRF,
   form, modal ids, confirm scopes).
3. ChatKit must only ask for conversations the viewer may open (2.18 `webUrl` rule); the UiKit registry calls every
   provider without that gate and asks kits to apply `SafeHref` themselves.

So:

- `ChatConversationHeaderActionsInterface::actionsFor(ChatClientConversationRef $conversation, ChatUserInterface
  $viewer): list<ChatHeaderAction>` (optional, tagged, several providers concatenated in priority order).
- `ChatHeaderAction {key (`[a-z0-9_.-]{1,40}`, unique per conversation), label (≤ 60, plain text), icon (UX icon name,
  `[a-z0-9:-]`), url (absolute http(s) or same-origin path, 2.18 `webUrl` rules, ≤ 2048), dialog (bool: open in the
  host's dialog instead of navigating)}`. Invalid actions are dropped and logged by class name; at most 5 per
  conversation (Q-A-14).
- Asked only after `VIEW` passed, never for a 404 conversation; a throwing provider yields no actions (logged).
- Web: ChatKit maps each action to a UiKit `View\Action` and renders UiKit's `header_slot` partial (escaped, nothing
  when empty) — this is the only UiKit 2.84 dependency, so the ChatKit floor moves to `nowo-tech/ui-kit-bundle:^2.84`
  in the release that ships the slot, once 2.84.0 is tagged. Without 2.84 the dock renders the same markup from ChatKit's
  own partial (fallback, so the slot does not wait for UiKit).
- Hosts that already register UiKit header providers can opt in to an adapter
  (`header_actions.uikit_subject_type: 'nowo_chat.conversation'`) that asks the UiKit registry for web pages only;
  its actions are web-only (never in `headerActions`).
- Client API: `GET conversations/{uuid}` gains `headerActions: [{key, label, icon, url, dialog}]` (empty list when
  none); `me.features.headerActions`. Not in list rows (one provider call per row is too costly).

## Privacy (GDPR)

- Export (`ChatPersonalData`): the channels a person created, their person rules (channel name, role, added at) and
  the rules they added.
- Erasure: the person's rules are deleted (cascade); `created_by`, `archived_by`, `added_by` become null (shown as
  "Deleted user"); the last-admin invariant does not block erasure. System lines are rendered per reader from refs, so
  an erased actor shows as "Deleted user".
- Channel names and descriptions are content of the scope, not personal data; they stay.
- Retention: channels and rules live as long as their conversation; `nowo:chat:purge` is unchanged.

## Delivery plan

ETAs are estimates from 2026-12-15 (each phase: build, house audit, fixes, draft PR; tagging by the owner's flow).

| Phase | Version | Content | ETA |
|-------|---------|---------|-----|
| 0 | 2.18.0 / 2.18.1 | `close`, `deletedReason`, `webUrl` (PR #166); channels listed before the first message (2.18.1) | in progress |
| 1a | 2.19.0 (web) | Data model, ports, voters, events, system lines, import command, **web UI** (create, settings, members, archive, leave), GDPR, docs | 2026-12-21 |
| 1b | 2.19.0 (API) | Client API v1 channel routes, `me.features.channelManagement`, `ChatChannelsInterface` facade for MCP, OpenAPI | same release, after 1a lands (web first); 2026-12-22 |
| — | The host application | Adopt 2.19, alias the policy and group ports, run the import on staging then production, MCP tools, Desktop 1.1 channel screens | from 2026-12-22 |
| 2 | 2.21.0 | Explore / join (web + API + MCP facade). 2.20.0 shipped the message origin badge instead | 2026-12-24 |
| 2b | later | Header actions slot (web + API), UiKit 2.84 floor when tagged (not in 2.21; to be scheduled) | — |
| 2c | 2.22.0 | Explorable scopes and visibility by scope (CK-EXPLORE-SCOPES, host request 2026-12-17) | 2026-12-18 |
| 2d | 2.23.0 | Light read of a person's channels for a host sidebar (`ChatChannelsInterface::channelRefsFor()`, constant query count; host request 2026-12-17) | 2026-12-18 |
| 3 | 2.24.0 | Part C: named threads (titles, per-channel threads list, close/reopen a thread, API, MCP) | 2026-12-31 |
| 4 | 2.25.0 | Part D: send with undo (pending messages, delayed Messenger delivery, CLIENTS contract points) | 2027-01-12 |
| 5 | 2.26.0 | Part B: group conversations (multi-person "New message", DM reach rules, member cap) | 2027-01-19 |

Part C before D and B because threads already exist and C is the cheapest (the request's own advice). Each phase gets
its own `specs/NNN-*` folder.

## Success criteria

- **SC-001**: every route and voter attribute has allow and deny tests, including foreign-scope, private-not-member,
  look-alike name and key, archived channel, last admin, group removed in the host between two requests; 403/404 parity
  asserted between web and client API.
- **SC-002**: the concurrency tests listed above pass on MySQL, MariaDB and PostgreSQL with two worker processes; Igor
  clean; one kernel serving two users in a loop without resetter leaks nothing.
- **SC-003**: a host with `channels.enabled: false` passes the 2.18 test suite unchanged; the host application's rooms import with
  zero message loss (counts of messages, threads, pins, participants equal before and after) on a production copy.
- **SC-004**: PHP coverage stays at the gate, PHPStan max, CS, 100% of `BUNDLES_FULL_SPECS_DETAILS.md` REQs, seven
  locales, axe clean on the new dialogs, MWG checks for dialog / combobox / menu.

## Out of scope

Deleting a channel for everyone (moderation / retention stays with the host; Q-A-15), channel admins through groups,
per-channel notification defaults, channel icons uploaded by users, shared channels across scopes, guests, parts B, C
and D (own specs).

## Owner questions

Each with the recommended answer (**R**).

- **Q-A-1 — `me.features` key name.** The request says `channel_management`; every existing key is camelCase (`send`,
  `threadReply`, `deleteOwn`). **R:** `channelManagement` (+ `channelCreate`, later `channelExplore`, `headerActions`);
  The host application and Desktop read the camelCase key.
- **Q-A-2 — Who may create channels.** **R:** only the host policy (`canCreate`, the host application: the "Create chat channels"
  permission and the plan limit); ChatKit adds no role of its own.
- **Q-A-3 — Name rules.** **R:** 2–60 characters, NFC, leading `#` dropped, no control / format / bidi characters,
  mixed Latin–Cyrillic–Greek refused, emoji allowed inside a name but not emoji-only, uniqueness per scope on the
  look-alike skeleton (case, accents, separators, homoglyphs, `0/o`, `1/l/i`).
- **Q-A-4 — Admins through groups** ("project managers administer the project channel"). **R:** not now; admin is a
  person rule only, moderators cover the gap.
- **Q-A-5 — Default visibility on create.** **R:** public (as the host application's spec 184 form); the dialog shows the choice.
- **Q-A-6 — Naming the actor in channel system lines.** The owner rule covers deleted messages. **R:** name admins and
  members ("Ana archived the channel"), never moderators who act without being admins ("A moderator archived the
  channel"); the audit event always holds the real actor.
- **Q-A-7 — Leaving while still a member through a group.** **R:** refuse with `leave_through_group` and offer the
  per-viewer Close (the host application's current behaviour); ChatKit does not add per-person exclusions from a group rule.
- **Q-A-8 — The last admin.** **R:** cannot leave, step down or be removed by another admin while other members remain;
  moderators can; erasure can; an admin-less channel shows "No admin — a moderator can assign one" to members.
- **Q-A-9 — Names of archived channels.** **R:** stay taken (unarchive never fails on a name clash); an admin can
  rename an archived channel to free the name.
- **Q-A-10 — Private channels in Explore for moderators.** **R:** no; moderators manage private channels from a host
  admin list (or the 2.19 settings panel by link), *Explore* shows private channels only to their members.
- **Q-A-11 — Join route parameter.** the host application wrote `channels/{key}/join`; keys contain `:`. **R:** accept both the
  URL-encoded key and the channel uuid; Desktop uses the uuid.
- **Q-A-12 — MCP tools enabled by default.** **R:** read tools (`list`, `explore`, `members`) and `join` / `leave`
  on; `create`, `update`, `archive`, `member_add`, `member_remove` shipped but off until the tenant enables agent
  channel management (agents can change who reads a channel).
- **Q-A-13 — Header slot design.** **R:** ChatKit's own framework-free port (`ChatConversationHeaderActionsInterface`,
  `ChatUserInterface` viewer, called only after `VIEW`), rendered with UiKit 2.84's `header_slot` partial, plus an
  opt-in adapter to UiKit providers for web pages only. Reason: UiKit's port takes a Symfony session user and has no
  action key, so it cannot serve the client API or the token principal.
- **Q-A-14 — Header actions cap.** **R:** 5 per conversation (same as card actions), overflow into a "More" menu on
  narrow docks.
- **Q-A-15 — Delete for everyone.** the host application rooms have "delete, purge after N days". **R:** keep it host-side in 2.19
  (the host application calls `ChatServiceInterface` to delete the conversation after its retention); a ChatKit `delete` with a grace
  period can come later if another host needs it.
- **Q-A-16 — Migration of the host application rooms.** **R:** ChatKit imports them keeping the `channel:<uuid>` keys and uuids
  (`channels.key_prefix: 'channel:'`), served by ChatKit as soon as each row commits; the host application removes `RoomChatChannels`
  and its tables in its following release, after the import report shows zero refusals.
