# Plan: client API card actions and read markers (2.30.0)

## Units

- `ChatClientCardsController` (new): the card state, options and run routes; `ChatClientApiRouteLoader` loads it.
- `ChatClientCards` (new, internal): whether card actions are offered to a call, one card's token rendered now, and the
  removal of `post`/`select` actions from message bodies.
- `ChatCardActions`: `selectOptions()` (options and `truncated`), `handles()`; `options()` and `run()` unchanged.
- `ChatMessageTokens::card()`: the reference token of one card (the body's shape).
- `ChatClientApiController`: `unread` and `thread/read` routes, the `me` features, bodies without handled actions when
  they are not offered.
- `ChatThreads::cursor()`: the reader's thread cursor.
- `ChatApiException::$details`: any JSON value (the refusal's `card`).
- Configuration `client_api.card_actions`, parameter `nowo_chat_kit.client_api.card_actions`, runtime setting entry.

## Decisions

- One authorisation path: the routes call the services of the dock (ChatCardActions, ChatMessageActions, ChatThreads) and
  ChatClientVisibility, never a copy of their checks.
- The web's rule for actions (the host's handler decides) once the call may write; no extra "may send" check.
- Read markers use `chat:read` and do not need `client_api.writes`, as `POST conversations/{uuid}/read` (Q-BD-8: the
  reader's own state).
- The card after an action is rendered by ChatCards directly, never from the request memo of ChatReferences.
- Reuse `nowo_chat_idempotency`: the stored key is `client:` + sha256(token id, conversation uuid, key).
