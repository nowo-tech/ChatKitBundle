# Tasks: legal hold hooks (Unreleased)

- [x] T001 Inventory of deleters and readers; design decisions D1 to D12
- [x] T002 `ChatPurgeHoldInterface`, `ChatPurgeHolds` (fail closed, savepoint, ids-only warning)
- [x] T003 `nowo_chat_message_held`, the `held` attachment state, `ChatHeldMessages` in delete, edit and file removal
- [x] T004 `ChatHoldAwarePurge` (retention, links, read times, release) and the command's counts
- [x] T005 Channel trash, whole-conversation deletes, discard of imported direct conversations, snapshot restores
- [x] T006 `heldBody()` and `ChatHeldContentInterface`
- [x] T007 Erasures take the kept content
- [x] T008 Tests on SQLite; process race test
- [ ] T009 The same tests on MySQL 8.4 and 9.7, MariaDB and PostgreSQL (CI database matrix, `.scripts/test-hold-databases.sh`)
- [x] T011 Refusal reason, replaced cards and link previews, counts for the host, build check of the port (D13 to D15)
- [x] T010 Docs: USAGE, CONFIGURATION, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG, worker audit
