# Feature specification: client API, the person (2.34.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.34.0, unreleased)
**Design**: client parity, agreed order row 2.34.0 (host team and client team, 2026-12-21): "The person: status,
automatic reply, quick replies, settings, typing, close all read, sidebar; buzz last". **Plan**: [`plan.md`](plan.md) ·
**Tasks**: [`tasks.md`](tasks.md) · **Reference**: [`docs/API.md`](../../docs/API.md#the-person-234)

## Summary

Native clients (the desktop client, the browser extension) could not change anything about the person: status, automatic
reply, quick replies, chat settings, the sidebar state, nor send typing, "Close all read" or a buzz. The client API now
offers each of them for the token's person, with the dock's own rules, limits and realtime signals. Everything is the
person's own state; no route names another person.

## User scenarios

- **US-01 (P1)**: Ana sets "Busy · In a meeting · 📅, clear after 1 h" from her desktop client; Luis (a direct contact)
  sees it live on the web, as if she had set it in the dock. With `invisible` she is offline to him, without text.
- **US-02 (P1)**: Ana turns her automatic reply on for her holidays (`range`); Luis's message gets it, as from the web.
- **US-03 (P1)**: Ana adds, edits and removes quick replies on the desktop; the dock's menu shows the same list. A double
  tap adds one; the 51st is refused.
- **US-04 (P1)**: Ana turns sounds off and "share read times" off in the desktop client; her web tabs apply it at once.
  Two devices changing different settings at the same moment keep both changes.
- **US-05 (P2)**: Ana folds "Recent" and orders by unread on the desktop; the web sidebar shows the same.
- **US-06 (P1)**: While Ana types in the desktop client, Luis sees "Ana is typing" in that conversation only. In her
  `personal` context she cannot ping the Acme channel (`404`), and typing never spends her send budget.
- **US-07 (P2)**: In her `org:acme` context "Close all read" closes only the Acme conversations without unread messages.
- **US-08 (P2)**: Ana buzzes Luis from the desktop; a second buzz within 15 s is refused, as on the web.
- **US-09 (P1)**: A token without `chat:write`, or a server with `client_api.writes` off, can read `GET person` but
  sees every write flag `false`. With writes off every write answers `404`; a token without `chat:write` gets
  `403 insufficient_scope`.

## Functional requirements

- **FR-CPS-001 Flags**: `me.features`: `person` (always), `status`, `autoReply`, `settings`, `closeRead`, `typing`, `buzz`
  (writes on, ChatKit's chat and idempotency services in use, the token holds `chat:write`), `quickReplies` (the quick
  reply repository is there), `quickReplyWrite` (both), `sidebarState` (`web_ui.sidebar.state_storage: person` and the
  writes). `me.limits`: `statusTextMaxLength`, `statusEmojiMaxLength`, `autoReplyMaxLength`, `quickRepliesMax`,
  `quickReplyTitleMaxLength`, `quickReplyBodyMaxLength`, `sidebarStateMaxKeys`, `typingPerMinute`.
- **FR-CPS-002 Read**: `GET person` (`chat:read`, read budget) answers the caller's own `status` (statusView, an
  expired status reads available), `autoReply` (autoReplyView), `settings` (preferences()), `sidebar` (null without
  person storage) and `options` (the allowed values: statuses, clearAfter, autoReplyWhen, sounds, sendKeys,
  settingKeys, sidebarModes).
- **FR-CPS-003 Writes**: every write except typing needs `chat:write`, `client_api.writes` (`404` otherwise), the
  person's action budget and the token's write budget, and an `Idempotency-Key` (`400 idempotency_key_required` /
  `idempotency_key_invalid`) scoped to token, context and route; the request hash covers the body. A replay writes
  nothing and answers the state now with `replayed: true` (an add: the quick reply it created, or null when removed
  since). `422 idempotency_mismatch`. Bodies: a JSON object of at most 32 KB (`400 invalid_json`); unknown fields `422
  unsupported_field`. One `ChatClientApiWriteEvent` per request (also after a replay): `status`, `auto_reply`,
  `settings`, `sidebar`, `quick_reply_add`, `quick_reply_edit`, `quick_reply_remove`, `close_read` (conversationUuid
  `""`), `buzz` (conversation and line).
- **FR-CPS-004 Status**: `PUT person/status` `{status, text?, emoji?, clearAfter?}` with ChatUserSettings::setStatus()
  and statusExpiry() (`422 invalid_status`); then the dock's ChatNotifier::statusChanged() to the person's reachable
  direct peers and their own devices. Answer `{status, replayed}`.
- **FR-CPS-005 Automatic reply**: `PUT person/auto-reply` with setAutoReply() (`422 invalid_auto_reply`; stricter
  than the dock on types: a non-boolean flag, a non-string or unreadable date are refused), `422 card_not_allowed` for
  typed cards in the text. Answer `{autoReply, replayed}`.
- **FR-CPS-006 Settings**: `PATCH person/settings`, 1 to 14 keys of ChatUserSettings::PREFERENCE_KEYS, applied with
  applyPreference() on the locked row, all or nothing (`422 invalid_setting`, nothing stored). Then
  ChatNotifier::preferencesChanged(). Answer `{settings, replayed}`.
- **FR-CPS-007 Sidebar**: `PATCH person/sidebar` with the dock's rules (ChatSidebar::foldableKeys(), at most 20 keys,
  booleans, mode `recent`/`unread`; `422 invalid_sidebar_state`), merged with ChatUserSettingsRepository::
  mergeSidebarState(). `404` without person storage. Answer `{sidebar, replayed}`.
- **FR-CPS-008 Quick replies**: `GET` (read), `POST` (`201`), `PATCH {id}`, `DELETE {id}` with ChatQuickReply's rules
  (`422 invalid_quick_reply`, `422 too_many_quick_replies` at 50). Another person's or an unknown id: the audited `404`.
- **FR-CPS-009 Close all read**: `POST conversations/close-read`: the dock's rule on the conversations visible in the
  request's context (ChatClientVisibility), the dock's scan (50, or 500 in a context), ChatService::archive() for the
  caller only, under the conversations' locks by id. Answer `{closed, replayed}`; ChatNotifier::listChanged().
- **FR-CPS-010 Typing**: `POST conversations/{uuid}/typing`, `chat:write` and writes on, **no key**. Its own budget, the
  dock's typing limiter under the dock's key (`nowo_chat_typing_<person>`); it does not spend the person's action budget
  nor the token's write budget (the per-IP and per-token request budgets still apply). Over the budget: `200 {ok: true,
  sent: false}` before any database read, as the dock. Within it: the conversation visible in the request's context and
  ChatVoter::SEND, else the audited `404`; then ChatNotifier::typing() to the conversation's readers only. `{ok, sent}`.
- **FR-CPS-011 Buzz**: `POST conversations/{uuid}/buzz`: visible in the context (`404`), ChatVoter::SEND (`403
  read_only`), direct only (`422 buzz_direct_only`), the dock's two buzz limiters under the dock's keys (`429
  buzz_too_soon` with `Retry-After`; a replay spends none), ChatService::buzzWith() with the key's claim and completion
  in its unit. `201 {message, replayed}` (`200` replay).
- **FR-CPS-012 Global state**: status, automatic reply, settings, quick replies and the sidebar state are one per person
  (the dock's single ChatUserSettings row), the same in every context; the docs say so. Close all read, typing and buzz
  follow the request's context.
- **FR-CPS-013 Concurrency**: settings-row writes (status, automatic reply, settings, sidebar) run in one unit of work
  on the row read with a write lock (ChatUserSettingsRepository::locked() and mergeSidebarState()). A person without a
  row gets the defaults row first, in its own short unit before the locked one (a savepoint insert; when another
  request inserted it first, that row is used): the locked unit never reads a missing key with `FOR UPDATE`, which
  deadlocks two first writes on MySQL/MariaDB (audit ZOW-M1). Quick reply writes through the client API take the same
  lock first, then count / read the quick reply again under it: the cap holds between client API writers, an add with
  one key writes one row, an edit after a delete is `404`. Tested with concurrent writers.
- **FR-CPS-014**: no schema change, no new configuration option, no new host interface. Stateless services (FrankenPHP
  worker mode, kernel reset false).

## Out of scope

- The sidebar's sections, items and host actions (the host's entries open web dialogs: row 2.35.0).
- Push subscriptions (`push` stays read-only: it needs the browser's subscription).
- A status or settings per context (the dock has none).

## Open questions (built with the recommendation)

- **Q1 Status per context** (owner, the host application): the dock keeps one status per person, shown to every direct contact
  whatever the tenant. A per-context status would need a schema change and a web change. Recommended: keep one status
  per person (as the web) and document it; revisit only if the host application asks.
- **Q2 Typing without a key** (CLIENTS): typing is ephemeral; a key would store a row per ping. Recommended: no key,
  `200 sent: false` over the budget (the dock's silent drop) instead of `429`, so clients never back off their sends.
- **Q3 Typing and invisible** (owner): the dock sends typing while the person's status is `invisible`, which tells the
  conversation's members they are there. Recommended: keep the web's behaviour in this release (parity) and decide for
  web and clients together; a client may simply not send typing while invisible.
- **Q4 Settings in one request** (CLIENTS): the dock sends one key per call; the client API takes several at once, all
  or nothing. Recommended: keep (fewer calls, one write event, no half-applied form).
- **Q5 Keys on the person's state** (CLIENTS): status, settings and sidebar are target states (a repeat writes the same),
  yet a retry after a lost answer could undo a change made meanwhile on another device. Recommended: require the key,
  as save/pin in 2.32.
- **Q6 Quick reply duplicates** (owner): the web allows two quick replies with the same title and text. Two adds with two
  different keys are two quick replies. Recommended: keep (parity); the key covers a double tap and a retry.
- **Q7 Buzz** (owner): included. It follows the dock's rules and budgets, with a key so that a retry does not buzz
  twice. Recommended: ship it in 2.34.0.
- **Q8 Status presets** (CLIENTS): the dock's `status_presets` (quick buttons and the "more" list) have translation keys
  as labels, so they are not in `GET person` yet. Recommended: add them in a later release with labels translated for the
  request's locale.
- **Q9 The dock's own writes** (owner): the dock's routes for quick replies and settings keep their 1.11 behaviour: the
  quick reply cap is counted without a lock (two tabs at 49 may end at 51) and a person's first settings write does not
  take the row lock. The client API uses the locked path. Recommended: move the dock's routes onto
  `ChatUserSettingsRepository::locked()` in a patch release (no GHSA: own data only, soft cap).
