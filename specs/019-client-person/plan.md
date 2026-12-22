# Plan: client API, the person (2.34.0)

1. `ChatClientPersonController` (`GET person`, `PUT person/status`, `PUT person/auto-reply`, `PATCH person/settings`,
   `PATCH person/sidebar`, quick replies, `POST conversations/close-read`, `POST conversations/{uuid}/typing`,
   `POST conversations/{uuid}/buzz`), registered through the client API route loader and `services.php`.
2. `ChatClientApiController`: the `me.features` flags and `me.limits` values; an internal helper for the close-read
   candidates (the dock's rule in the request's context).
3. `ChatClientApiGuard`: a typing budget (`BUDGET_TYPING`: no action / write budget; the dock's typing limiter is asked
   by the route, which drops the ping when it is spent).
4. `ChatUserSettingsRepository::update()` (the locked-row unit of `mergeSidebarState()`, generalised, with the key's
   claim and completion) and `ChatQuickReplyRepository` writes under the person's settings row lock.
5. `ChatIdempotency::runRecorded()`: a key whose result is a list of strings (a quick reply id, a count) instead of
   messages. `ChatService::buzzWith()` and `archiveWith()` take the key's claim and completion in their unit.
6. `ChatClientApiWriteEvent`: `status`, `auto_reply`, `settings`, `sidebar`, `quick_reply_add`, `quick_reply_edit`,
   `quick_reply_remove`, `close_read`, `buzz`.
7. Tests: functional (every route, every refusal, scopes, writes off, contexts, typing budget, buzz), database races
   (quick reply double add and cap, concurrent settings), unit.
8. Docs: API.md, OpenAPI, USAGE, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG.

No schema change, no new configuration option, no new host interface.
