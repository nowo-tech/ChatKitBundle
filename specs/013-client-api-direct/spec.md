# Feature specification: client API contacts and direct conversations (2.28.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.28.0, unreleased)
**Design**: client contract v2 (2026-12-21), agreed with the host application and its desktop client.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#contacts-and-direct-conversations-228)

## Summary

Native clients could only write in conversations that already existed. They can now search the people the caller may write
to and open a direct conversation, inside the request's context, without telling the caller anything about people they may
not write to.

## User scenarios

- **US-01 (P1)**: Ana searches "lu" in her desktop client, picks Luis and writes to him. He sees the conversation when the
  first message arrives, not before.
- **US-02 (P1)**: in an organization's context Ana finds only the people her host application offers there. Somebody she has
  a conversation with elsewhere does not appear.
- **US-03 (P1)**: a client probes uuids. Unknown people, people Ana may not write to and people outside the context all look
  the same, and every attempt is audited.
- **US-04 (P1)**: two devices open the same pair at the same moment, or a retry races its first attempt: one conversation.
- **US-05 (P2)**: two people named "Luis Gil" match. Their e-mails tell them apart; no other e-mail is answered.
- **US-06 (P1)**: a host upgrades and does nothing: both routes stay closed, with contexts or without.

## Functional requirements

- **FR-DIR-001**: `GET contacts` (`chat:read`) answers `{contacts, truncated}`. Every person passes
  `ChatAccess::canOpenDirect()`, and the caller is never one of them. The order is the host's. `q` is trimmed and cut at 80
  characters; `limit` is 1–30, 20 by default.
- **FR-DIR-002**: with a context the only source of people is `ChatContextDirectoryInterface::contactsForContext()`. An existing
  conversation decorates a row (`conversationUuid`, only when it holds a message and is visible in the context) and never adds
  one. An empty conversation is `null` for both people, its opener included. Without the port both routes answer the audited
  404 in a context, and both features are `false`.
- **FR-DIR-003**: at most 101 candidates are read from the host, more than the answer's limit, because refused people are
  dropped afterwards. `truncated` is `true` when more allowed people were found than returned, or when the host had more
  candidates than were read. The queries do not grow with the rows. The caller's own reachability is asked once per search,
  and searches have a budget of their own per person (`client_api.limits.contacts_per_person_per_minute`, 60).
- **FR-DIR-004**: `email` is `null` except on rows whose name another row of the answer shares (case, accents, spacing,
  homoglyphs, invisible characters). One person listed twice is one row.
- **FR-DIR-005**: `POST direct` (`chat:write`, `Idempotency-Key` required) checks access before anything is written: for an
  existing conversation `canOpenDirect()` and the visibility rule of the context, for a new one `canOpenDirect()` and, in a
  context, `canOpenDirectInContext()`. Every refusal of the person is one audited 404, and does not use the key. 201 when
  this request created the conversation, 200 when it existed. A replay checks access again and repeats the first status; the
  key with another person is `422 idempotency_mismatch`. A `200` tells the caller that the conversation existed, also when it
  is empty (accepted: it takes an audited write towards that person). One conversation per pair, also under a race (REQ-RUNTIME-003).
- **FR-DIR-006**: opening sends no message, publishes nothing and notifies nobody. `GET conversations` leaves out a direct
  conversation without a message for both people, in the query, so pages, cursors and unread totals stay exact.
  `ChatClientApiWriteEvent::OPEN_DIRECT` is dispatched, on a replay too.
- **FR-DIR-007**: `me.features.contacts`, `me.features.openDirect` and `me.limits.contactsMax` describe the request's context
  and token. The OpenAPI file stays in step (parity test).
- **FR-DIR-008**: `subtitle` of a direct conversation is `""` until its first message, on every client API route that answers
  the conversation object: opening one tells no e-mail.
- **FR-DIR-009**: `client_api.contacts` (`null`, `true`, `false`) covers both routes and both features. `null` is off without a
  context policy and on with one, where the port stays the opt-in; `false` is off everywhere. Off answers the same audited 404.

## Out of scope

- Group conversations. The web API's `contacts` and `direct` routes, and the lists of the web API and `ChatQueryInterface`.
- Removing old empty conversations. The web Forward dialog and the search, which still offer empty ones.
