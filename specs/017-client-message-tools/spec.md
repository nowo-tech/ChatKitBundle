# Feature specification: client API message tools (2.32.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.32.0, unreleased)
**Design**: client parity, agreed order row 2.32.0 (host team and client team, 2026-12-21). Forward is 2.33.0.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#message-tools-232)

## Summary

Native clients could not do what the web dock offers for one message: see who read it, read its edit history, save it
for later (and list saved messages), pin it (and list the pins), copy its link and open a chat link. The client API now
offers each of them with the dock's own service and rule, for the token's person, narrowed to the request's context.

## User scenarios

- **US-01 (P1)**: Ana opens "Message info" on her own message in her desktop client and sees who read it and when, as on
  the web: the same people, the same read times (only when both share them), counts in large conversations.
- **US-02 (P1)**: Ana reads the previous texts of her edited message; Luis, a plain reader, gets `403 history_forbidden`
  as on the web unless the host's history policy allows him.
- **US-03 (P1)**: Ana saves a message on her phone and finds it in her Saved list on the desktop. A double tap or a
  retry never saves twice. After she leaves a channel, its saved messages vanish from the list (and come back if she
  rejoins), as on the web. In her personal context the list never shows Acme's channel.
- **US-04 (P1)**: Ana pins a message in a direct conversation and lists the pins; two devices pinning at once post one
  "pinned a message" line. In a channel without a pin policy she gets `403 pin_forbidden`, as on the web.
- **US-05 (P2)**: Ana copies a message's link (`webUrl`), and her client opens a pasted chat link natively by asking
  which message it names.
- **US-06 (P1)**: a token without `chat:write`, or a server with `client_api.writes` off, can still read info, history,
  saved and pins, never write; a conversation of another tenant or context answers the same `404` as an unknown uuid.

## Functional requirements

- **FR-CMT-001 Info**: `GET conversations/{uuid}/messages/{messageUuid}/info` (`chat:read`, read budget). The
  conversation through ChatClientVisibility (ChatVoter::VIEW for the token's person, then the host's context policy),
  the message matched byte for byte in it, then ChatVoter::INFO (`message_menu.message_info` on, a text message not
  deleted, the caller's own message unless a moderator, any message with `own_messages_only` off). Anything else: the
  audited `404`. Answer: ChatMessageActions::info() unchanged — `{mode, memberCount, readCount, readTimes, readers:
  [{uuid, name, initials, avatarUrl, read, readAt}], editedAt}` plus `edits: [{editedAt}]` with edit history on.
  Read-receipt visibility is exactly the web's: the conversation's current recipients without the author; a ticket
  requester sees only the agents who read the ticket; `mode: counts` above `per_person_max_members`; read times only
  when read times are on and both the viewer and the reader share them, never a time stored before the reader turned
  sharing back on.
- **FR-CMT-002 History**: `GET …/revisions` (`chat:read`). `404` while edit history is off or for a deleted message;
  `403 history_forbidden` when ChatVoter::HISTORY refuses (the person sees the message, as the web). Answer
  `{revisions: [{editedAt, body}]}`, newest first; `body` is a client API body of tokens rendered for the caller with the
  API scope and the request's context; no card action (`post` / `select`) is listed in a previous text.
- **FR-CMT-003 Save**: `PUT` / `DELETE …/save` (`chat:write`, action budget, `Idempotency-Key`). `404` while
  `message_menu.save` is off, `client_api.writes` is off, or ChatKit's idempotency service is missing. `PUT` behind
  ChatVoter::SAVE (else the audited 404); `DELETE` needs only the message in a visible conversation. `422 too_many_saved`,
  `not_savable`, `idempotency_mismatch`. Answer `{saved, replayed}`; `saved` is the state now.
- **FR-CMT-004 Saved list**: `GET saved?cursor=` (`chat:read`). `404` while save is off. 30 per page, newest save first,
  `nextCursor` opaque (`b1.<row id>`, base64url; another list's cursor is `400 invalid_cursor`). Rows: `{savedAt,
  conversation: {uuid, kind, title}, message}`. **Lost access**: ChatMessageActions::savedPage() with the client API's
  rule as the visibility test: a row of a conversation the person left, lost, or that the request's context leaves out
  is hidden, not deleted (the web's rule: it comes back with the access), and deleted messages are never listed. The
  hidden row cannot be removed through `DELETE …/save` either (404), as on the web.
- **FR-CMT-005 Pins**: `GET conversations/{uuid}/pins` (`chat:read`) answers `{pins: [message], canPin}`: the
  conversation's pinned messages, latest pin first, at most 50, never deleted ones. `canPin` is the dock's
  ChatAccess::canPin() and the pin route offered to the token (writes on, `chat:write`).
- **FR-CMT-006 Pin**: `POST` / `DELETE …/pin` (`chat:write`, action budget, `Idempotency-Key`). `404` while writes are
  off or the host replaced ChatKit's chat service; `403 pin_forbidden` when ChatAccess::canPin() refuses; `422
  not_pinnable` (a line, a bot message, a tombstone, a thread reply), `too_many_pins`, `idempotency_mismatch`. Answer
  `{pins, canPin, replayed}`.
- **FR-CMT-007 Link**: `GET …/link` (`chat:read`) answers `{webUrl, path}` for a message that is not deleted (`404`
  otherwise, as the dock's "Copy link"): `webUrl` through the host's ChatWebUrlResolverInterface (null without one) and
  `path`, ChatKit's full-page chat path with `?message=` (null when the page routes are not imported). The dock's
  route is a `POST` only for its CSRF header; this one is a read.
- **FR-CMT-008 Resolve**: `GET links/resolve?url=` (`chat:read`) answers `{conversation: {uuid, kind, title}, message}`
  for a link that is the message's `webUrl` for this caller and context (exact string) or ChatKit's page path with
  `?message=<uuid>` (any origin, same path, same `message`). The link must contain the message uuid (the `message` query
  parameter is tried first, then up to four uuids found in the link). Anything else is the audited `404`; `400
  invalid_url` without `url`, over 2048 bytes or with control characters. A deleted message answers its tombstone. A
  link without any uuid answers the same `404` without the denial event (audit ZOU-L2). Clients call resolve only for
  links from the chat's own origin or carrying `?message=<uuid>`, never for every clicked URL, and do not treat the
  original URL as trusted because it resolved; hosts keep the `links/resolve` query string out of their access logs.
- **FR-CMT-009 Flags**: `me.features.messageInfo`, `editHistory`, `saved`, `save`, `pins`, `pin`, `messageLinks`.
  `save` and `pin` are `false` for a token without `chat:write` and while writes are off.
- **FR-CMT-010 Concurrency**: save is a savepoint insert on the unique `(user, message)` key (never two rows); pin and
  unpin read the message again under the conversation's row lock (`FOR UPDATE`), so two pins at once write one line and
  keep the first pin time (a race fix that the dock gets too), and the pinnable rules are applied again to that row (a
  delete committed meanwhile answers `not_pinnable`, audit ZOU-L1); `Idempotency-Key` claimed as the first statement of each
  unit, scoped to the token and the conversation. `max_pins` and `max_per_user` stay soft caps.
- **FR-CMT-011 Audit and events**: refusals dispatch `ChatClientApiDeniedEvent`; writes dispatch
  `ChatClientApiWriteEvent` `save`, `unsave`, `pin`, `unpin` (after a run and after a replay). The dock's own events and
  realtime signals (`ChatMessageSavedEvent`, `saved`, `pins` refresh) follow the services unchanged.
- **FR-CMT-012**: no schema change, no new host interface, no new configuration option. Stateless services
  (FrankenPHP worker mode, kernel kept alive).

## Out of scope

- Forward and its targets (2.33.0). Links to a conversation or a thread without a message.

## Open questions (built with the recommendation)

- **Q1 Lost access in the Saved list**: hide (web rule) or delete the row. Recommended: hide, as the web; documented.
- **Q2 Save scope**: save changes the person's own state (like mark unread, `chat:read` in 2.30), but it stores a row the
  person curates. Recommended: `chat:write` and the writes switch, as asked for this release; reading the list needs
  `chat:read`.
- **Q3 Revisions as tokens**: the web answers `{text, html}`; the client API never answers HTML. Recommended: `body`
  tokens with the API scope; no `html`.
- **Q4 Resolution without a host interface**: only links that hold the message uuid resolve. A host whose `webUrl` has
  no message uuid needs a parser port later. Recommended: keep (no new interface in this release).
