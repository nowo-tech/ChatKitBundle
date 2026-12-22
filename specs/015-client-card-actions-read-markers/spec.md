# Feature specification: client API card actions and read markers (2.30.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.30.0, unreleased)
**Design**: client parity, agreed order row 2.30.0 (host team and client team, 2026-12-21), CK-CLIENT-CARD-ACTIONS.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#card-actions-and-read-markers-230)

## Summary

Native clients draw the buttons of typed cards but could not run them, and could not mark a conversation as unread from a
message or mark a thread as read. They now can, with the web dock's own rules: the same services, the same viewer,
conversation and message checks, the same tenant boundary (the request's context), and the token's scopes on top.

## User scenarios

- **US-01 (P1)**: Ana presses *Resolve* on an alert card in her desktop client. The host's handler runs once, even when
  she double-clicks or the client retries, and the answer carries the card as it is now.
- **US-02 (P1)**: Ana opens *Assign*: the client asks for the options, shows them, and is told when the list was cut.
- **US-03 (P1)**: a card changed elsewhere; the client fetches that one card again without reloading the page.
- **US-04 (P1)**: a token with `chat:read` only, a server with writes off, or a host that did not turn the switch on:
  the client sees no `post`/`select` action and the routes refuse to run one.
- **US-05 (P1)**: a client probes ids of other tenants, conversations Ana is not in, messages of other conversations or
  cards a message does not hold: one audited 404, as on the web.
- **US-06 (P1)**: Ana marks a conversation unread from a message on her phone while her laptop reads it: the read cursor
  row is locked, the last writer wins, nothing is lost.
- **US-07 (P2)**: Ana reads a thread in the client; its unread dot goes away on the web too.

## Functional requirements

- **FR-CCA-001**: `client_api.card_actions` (bool, default `false`) opens the card action routes. Off, they answer 404
  and `me.features.cardActions` is `false`. It needs `client_api.principal_resolver`.
- **FR-CCA-002**: `me.features.cardActions` is `true` only with the switch on, a ChatCardActionHandlerInterface,
  `client_api.writes` on and a token holding `chat:write`. With it `false`, every card the client API answers leaves out
  its `post` and `select` actions (links stay). With it `true` the web's rule applies: a `post`/`select` action is listed
  when the host's handler allows it to the reader (as the dock) and the type has a handler.
- **FR-CCA-003**: `POST conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}` (`chat:write`,
  writes on, the switch on, a required `Idempotency-Key`, the person's action budget as the dock plus the token's write
  budget) runs ChatCardActions::run() with the request's context and `api: true`. Body `{}` / empty for a `post`,
  `{value}` for a `select`. The key is stored scoped to the token and the conversation (`client:` prefix), so a key of
  the dock or of another device is another key. Answer `{ok, notice, replayed, card}`. `ChatClientApiWriteEvent`
  `card_action` is dispatched after a run and after a replay.
- **FR-CCA-004**: the refusals are the dock's codes: 404 `not_found` (audited), 403 `card_action_forbidden`, 422
  `card_action_invalid_value`, 422 `card_action_failed`, 422 `idempotency_mismatch`. A 403 or 422 carries the current
  `card`; a 404 none. On a replay the card is the current one, and a replay calls no `ChatCardUpdatesInterface::changed()`
  (audit ZOR-I1). A card the reader may not see answers exactly like one the message does not hold (404), on the client
  and on the web dock; 403 only for a visible card that does not offer the action or that the handler refuses (audit
  ZOR-L1). The run route authenticates before it looks at the switch: 401 without a valid token (audit ZOR-I2).
- **FR-CCA-005**: `GET …/actions/{action}/options` (`chat:read`, the read budget, the switch on, the same checks as a
  run) answers `{options: [{value, label}], truncated}`; a token without `chat:write` or writes off: 404, as the action
  is not listed. `truncated` is `true` when the handler offered more than 100 distinct values.
- **FR-CCA-006**: `GET conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}` (`chat:read`, read budget,
  `me.features.cards`) answers `{card}`: the reference token of that card exactly as in the message body, rendered now
  for the reader in the request's context. A card the reader may not see (audit ZOR-L1), a card the message does not
  hold (outside code), a deleted message, a bot-only type outside its bot's message: the same audited 404.
- **FR-CCA-007**: `POST conversations/{uuid}/messages/{messageUuid}/unread` (`chat:read`, action budget, as `read`)
  runs ChatMessageActions::markUnreadFrom() after ChatVoter::MARK_UNREAD for the token's person (the menu item on, not
  the caller's own message, not an imported one, a conversation they may read); anything else 404. Answer `{ok,
  readUpTo}`. `me.features.markUnread`.
- **FR-CCA-008**: `POST conversations/{uuid}/messages/{messageUuid}/thread/read` (`chat:read`, action budget) body
  `{messageId}` (integer ≥ 1, else 422 `invalid_message_id`) runs ChatThreads::markRead() on the message's root; never
  back, never past the newest reply. 404 while threads are off. Answer `{ok, readUpTo}` (the thread cursor).
  `me.features.threadRead`.
- **FR-CCA-009**: every conversation goes through ChatClientVisibility (ChatVoter::VIEW for the token's person, then the
  host's context policy); every message is matched byte for byte in it. Unknown, foreign and out-of-context ids are one
  audited 404.
- **FR-CCA-010**: no schema change. Stateless services (FrankenPHP worker mode, kernel kept alive).

## Out of scope

- An "ask first" text on actions, a search text for options (a new optional port), host composer entries and menu
  entries for clients: later rows of the agreed order.

## Open questions (built with the recommendation)

- **Q1**: unread and thread read need `chat:read` only, work with `client_api.writes` off, and dispatch no client write
  event (Q-BD-8 precedent of `POST …/read`); mark unread still fires `ChatConversationMarkedUnreadEvent`. Recommended: keep.
- **Q2**: the card route follows `me.features.cards` only, not `client_api.card_actions`. Recommended: keep.
- **Q3**: options answer 404 to a read-only token or while writes are off (the action is not listed). Recommended: keep.
- **Q4**: `post` / `select` actions of a card type no handler runs are left out even when actions are offered.
  Recommended: keep.
- **Q5**: idempotency keys are per token and conversation: another device of the same person runs again. Recommended:
  keep, as the other client writes.
- **Q6**: an option search port and an "ask first" text are left for a later row. Recommended: defer.
- **Q7**: bot and system lines answer 404 on the card route; the action route follows the dock's `ChatCardActions` rule.
  Recommended: keep.
- **Q8**: `ChatApiException::$details` widened to any JSON value (docblock only, no BC break). Recommended: keep.
- **Q9**: `MARK_UNREAD` is checked with `voter->decide` (the bundle's rules, as the other client routes), not
  `isGranted` with host voters. Recommended: keep.
- **ContextKey** (audit ZOR-I3): `ChatCardScope::$contextKey` may be null through the API (no context policy, token not
  bound); documented that a tenant-scoped handler must refuse when `$api && $contextKey === null`.

