# Plan: client API contacts and direct conversations (2.28.0)

## Units

- `ChatContextDirectoryInterface` (new, optional host port).
- `ChatClientPeople` (new): the offer per context, the search, and the person and conversation of a `userUuid`.
- `ChatClientDirectOpener` (new): the `Idempotency-Key` of an opening and its replay.
- `ChatClientDirectController` (new): the two routes; `ChatClientApiRouteLoader` loads it.
- `ChatService::openDirectWith()`: claim, find or create, and completion in one unit of work, run once more after a lost
  unique race. `openDirect()` is unchanged.
- `ChatConversationRepository`: `findDirectsWith()` (one query) and the `$emptyDirects` argument of `findListForUser()`.
- `ChatClientApiController`: `me`, and the list without empty direct conversations.

## Decisions

- Reuse `nowo_chat_idempotency` (no schema change). The stored key is `client:` + sha256(token id, `direct`, key); the row
  keeps the conversation and whether the request created it.
- Access is checked before the key is read: a person who lost access gets the 404 and never the replay.
- Names are compared with the look-alike skeleton of the channel names, after removing invisible characters.
- Without the host port the routes are closed in a context. Falling back to the whole directory would list people of other
  contexts.
- Empty direct conversations are left out in SQL. Leaving them out of the page would shorten it and still count them.
