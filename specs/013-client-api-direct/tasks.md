# Tasks: client API contacts and direct conversations (2.28.0)

- [x] T001 `ChatContextDirectoryInterface`, `ChatClientPeople`, `findDirectsWith()`
- [x] T002 `ChatService::openDirectWith()`, `ChatClientDirectOpener`
- [x] T003 Controller, route loader, services, `me` features and limit, `ChatClientApiWriteEvent::OPEN_DIRECT`
- [x] T004 `GET conversations` without empty direct conversations
- [x] T005 Tests: functional (with and without contexts, without the port), budgets, staged races, worker loop
- [x] T006 REQ-RUNTIME-003 race modes (`capidirect`, `capidirectkey`) on MySQL, MariaDB and PostgreSQL
- [x] T007 Docs: API.md, OpenAPI 1.8.0, USAGE, INSTALLATION, SECURITY, CONCURRENCY, worker audit, UPGRADING, CHANGELOG,
      code inventory
- [x] T008 Audit ZOA: empty `subtitle` and `conversationUuid` until the first message, `client_api.contacts`, the search budget
