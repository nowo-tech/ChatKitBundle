# Feature specification: client API forward (2.33.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.33.0, unreleased)
**Design**: client parity, agreed order row 2.33.0 (host team and client team, 2026-12-21): forward alone, after the
message tools (2.32.0). **Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#forward-233)

## Summary

Native clients could not forward a message, which the web dock offers since 1.36. The client API now lists the targets
the caller may forward to and forwards a message to one or more of them, with the dock's own forwarder and rules, for the
token's person. Forward takes content out of one conversation, so the request's context is enforced on both sides: the
source and every target must belong to it.

## User scenarios

- **US-01 (P1)**: Ana forwards a message of her direct conversation with Luis to Bea from her desktop client, with "FYI"
  as a comment. Bea gets the comment and the copy, marked "Forwarded", as from the web.
- **US-02 (P1)**: In her `org:acme` context Ana picks the Acme channel and two people as targets; one forward writes the
  three copies, or none when one target is refused (`403 forward_forbidden` names its index).
- **US-03 (P1)**: In her `personal` context Ana can neither forward an Acme message nor forward into the Acme channel:
  both answer the same `404` as an unknown id. The picker never lists the Acme channel there.
- **US-04 (P1)**: A double tap or a retry after a lost answer forwards once (the `Idempotency-Key` replays).
- **US-05 (P2)**: A message with files, or with typed cards, is refused as on the web (`has_attachments`,
  `card_not_allowed`); a line, a bot message or a tombstone is not forwardable (`404`).
- **US-06 (P1)**: A token without `chat:write`, or a server with `client_api.writes` off, sees `me.features.forward:
  false` and both routes answer `404`.

## Functional requirements

- **FR-CFW-001 Flag**: `me.features.forward` is `true` while `message_menu.forward` is on, `client_api.writes` is on,
  ChatKit's chat and idempotency services are in use and the token holds `chat:write`. `me.limits.forwardMaxTargets`
  (`message_menu.forward.max_targets`, asked on every request: runtime settings) only while `forward` is `true`.
- **FR-CFW-002 Targets**: `GET forward-targets?q=` (`chat:read`; read budget, the contacts budget with a non-empty `q`).
  `404` while `forward` is `false`. At most 30 rows `{conversationUuid, contactUuid, kind, title, initials, avatarUrl}`:
  the caller's most recent conversations (50, or 500 scanned when a context narrows them) visible in the request's
  context (ChatClientVisibility) where ChatForwarder::mayForwardInto() allows; with `q` (≤ 80 characters, on the title)
  also people offered by `GET contacts` in this context (ChatClientPeople) that ChatForwarder::mayForwardTo() allows and
  whose direct conversation is not already listed. No people without `me.features.contacts` in this context.
- **FR-CFW-003 Forward**: `POST conversations/{uuid}/messages/{messageUuid}/forward` (`chat:write`, `Idempotency-Key`,
  the send budget once per target as the dock, plus the action and write budgets). Body `{targets, comment?}`; any
  other field `422 unsupported_field`. Answer `201 {messages: [{conversation: {uuid, kind, title}, message}], replayed}`
  (`200` for a replay), one row per distinct target in request order.
- **FR-CFW-004 Source**: the conversation visible in the request's context, the message matched byte for byte in it,
  then ChatVoter::FORWARD (forward on; a text message, not deleted, not an import placeholder; from a ticket only with
  `from_support`). Anything else: the audited `404 not_found`.
- **FR-CFW-005 Targets of a forward**: each entry exactly one of `{conversationUuid: string}` or `{contactUuid:
  string}`. A conversation must be visible to the caller in the request's context; a person must be writable in it
  (ChatClientPeople::writable(), the `POST direct` rule, with `me.features.contacts` true here). Otherwise the audited
  `404 not_found`. Then ChatForwarder's own checks unchanged (mayForwardInto / mayForwardTo, ChatMessageForwardingEvent,
  ChatForwardPolicyInterface): `403 forward_forbidden` with `target` (the index) and `reason` when the veto gave one.
- **FR-CFW-006 All or nothing**: every target is checked before anything is written; every comment and copy is written
  in one unit of work. One refusal refuses the whole forward; nothing is written. A direct conversation the forward
  opened is removed again when nothing is written (the dock's audit UB-7).
- **FR-CFW-007 Content**: the dock's copy — mentions as plain names, #references kept (neutral title for what the
  forwarder may not open), the source remembered and named only to readers who may read it. Files (`422
  has_attachments`) and typed cards (`422 card_not_allowed`) are never forwarded: no file reference, signed URL or card
  is copied, so a target's members gain no access to the source's files. The comment goes through the send pipeline
  with the client API flag and the request's context (as a client send: the host's canShare() sees both).
- **FR-CFW-008 Caps**: `422 invalid_targets` for a missing, non-list or empty `targets`, more than
  `forwardMaxTargets` entries, or a malformed entry. Duplicates count against the cap and are forwarded once.
  `invalid_comment` (not a string), `text_too_long`, `invalid_link`, `card_not_allowed` for the comment.
- **FR-CFW-009 Idempotency**: the key is scoped to the token, the request's context and the source conversation; the
  request hash covers the source, the targets as sent and the comment. A replay re-runs every access check first, then
  answers the first forward's copies (`replayed: true`); `422 idempotency_mismatch` for another body.
- **FR-CFW-010 Races** (ChatForwarder, so the dock's route gets them too): in the unit, after the key's claim, the
  ChatKit-owned channel rows of the targets are locked (shared, in id order) and read again before the conversation
  locks (the house order channel → conversation); an archived one refuses the forward (`forward_forbidden`, its
  index). After the conversation locks the source message is read again under a **shared** row lock (`FOR SHARE`;
  MariaDB `LOCK IN SHARE MODE`), never an exclusive one: each copy's foreign key to the source already holds a shared
  lock on its row, so two forwards of one source upgrading to an exclusive lock would deadlock (audit ZOV-M1). A source
  deleted meanwhile answers `404 not_found` (a delete committed first is seen; one arriving later waits for the unit). Nothing is written in either case and the key's
  claim rolls back. Rights the host decides are checked before the unit, as for a send (REQ-RUNTIME-003 rule 9).
- **FR-CFW-011 Events**: refusals dispatch `ChatClientApiDeniedEvent`; one `ChatClientApiWriteEvent` `forward` per copy
  (target conversation, copy uuid; also after a replay). The dock's events, realtime and Web Push are unchanged.
- **FR-CFW-012**: no schema change, no new host interface, no new configuration option. Stateless services (FrankenPHP
  worker mode, kernel kept alive).

## Out of scope

- Forwarding files or typed cards (refused as on the web). Forwarding several messages at once. Forward into a new
  group conversation.

## Open questions (built with the recommendation)

- **Q1 Picker scope without `chat:write`**: the targets list is only useful to forward. Recommended: `404` while
  `forward` is `false` (one flag for both routes).
- **Q2 404 vs 403 for an out-of-context target**: the web answers `404 not_found` for a target the caller may not see.
  Recommended: the same audited `404` without the index (no oracle for ids of other contexts).
- **Q3 Host veto and the client API**: `ChatForwardRequest` and `ChatMessageForwardingEvent` do not tell a client
  forward from a web forward, nor carry the context. Recommended: unchanged in this release (no new interface; both
  sides are already in the request's context); the host application may ask for it later.
- **Q4 Rights the host decides, under the lock**: channel membership through the host's provider, blocks and ticket
  status are checked before the unit, as for every send (no host call under a lock). Recommended: keep.
