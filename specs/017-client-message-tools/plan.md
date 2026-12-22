# Plan: client API message tools (2.32.0)

1. `ChatClientMessageToolsController` (info, revisions, save, saved, pins, pin, link, resolve), registered through the
   client API route loader and `services.php`.
2. `ChatClientApiController`: `presentMessagesFor()`, `conversationRef()`, `offersMessageWrites()` (internal helpers) and
   the `me.features` flags.
3. `ChatMessageActions::markSaved()` takes the key's claim and completion; `savedPage()` takes the visibility test.
4. `ChatService::pinWith()`: the key's claim and completion, the message read again under the conversation's lock (race
   fix shared with the dock's route through `pin()`).
5. `ChatClientCursor::saved()` / `readSaved()`; `ChatClientApiWriteEvent` `save`, `unsave`, `pin`, `unpin`.
6. Tests: functional (each route, every refusal, cross-context, lost access, scopes, writes off, idempotency), worker
   loop, unit (cursor), database race (two pins, two saves) on MySQL, MariaDB and PostgreSQL.
7. Docs: API.md, OpenAPI, USAGE, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG.

No schema change, no new configuration option, no new host interface.
