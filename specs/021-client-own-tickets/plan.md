# Plan: client API, own support tickets (2.36.0)

1. `ChatClientSupportController` (`GET support/topics`, `GET support/tickets`, `POST support`, `POST
   support/{uuid}/topic`, `POST support/{uuid}/resume`, `POST support/{uuid}/status`), registered through the client API
   route loader and `services.php`.
2. `ChatSupportTickets`: optional `$before` / `$after` on open, choose topic, resume and status (the key's claim first,
   its completion last, in the unit); `openKeyed()` tells whether the draft was created; `target()` split into a
   read-only `peek()`. Every change locks the row and reads it again under the lock (a locking read) and decides on it
   (Q4, Q5).
3. `ChatClientApiController`: `me.features.support` / `supportWrite` and the `me.limits` values.
4. `client_api.support` (Configuration, extension parameter, controller and `me`).
5. `ChatClientApiWriteEvent`: `support_open`, `support_topic`, `support_resume`, `support_status`.
6. Tests: functional (every route, scopes, writes off, switch off, contexts, replays, validation, another person's
   ticket), database races (double open under one key, first tickets of different people, double topic with different
   keys, reopen against close).
7. Docs: API.md, OpenAPI, CONFIGURATION, CONCURRENCY, UPGRADING, CHANGELOG.

No schema change, no new host interface.
