# Tasks: legal hold hooks (Unreleased)

- [x] T001 Inventory of deleters and readers; design decisions D1 to D12
- [x] T002 `ChatPurgeHoldInterface`, `ChatPurgeHolds` (fail closed, savepoint, ids-only warning)
- [x] T003 `nowo_chat_message_held`, the `held` attachment state, `ChatHeldMessages` in delete, edit and file removal
- [x] T004 `ChatHoldAwarePurge` (retention, links, read times, release) and the command's counts
- [x] T005 Channel trash, whole-conversation deletes, discard of imported direct conversations, snapshot restores
- [x] T006 `ChatHeldContentInterface` with `heldBody()`
- [x] T007 Erasures take the kept content
- [x] T008 Tests on SQLite; process race test
- [ ] T009 The same tests on MySQL 8.4 and 9.7, MariaDB and PostgreSQL (CI database matrix, `.scripts/test-hold-databases.sh`)
- [x] T011 Refusal reason, replaced cards and link previews, counts for the host, build check of the port (D13 to D15)
- [x] T010 Docs: USAGE, CONFIGURATION, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG, worker audit
- [x] T012 Hidden conversations for the expired rows a hold keeps; every reader compared (D16, D17)
- [x] T013 Audit follow-up: authors of kept rows, files the scanner did not clear, snapshots, lost transactions, one lock
  order, deletes by primary key (D18 to D22)
- [x] T014 Two-session tests of erasures, edits, purges and restores (CI database matrix)
- [x] T015 Reserved key prefix, events without hidden messages, hidden messages first in a channel purge, a removed
  service (D23 to D25)
- [x] T016 A missing service is not the end of the holds: the purge refuses, `--without-holds`, refused whole deletions,
  `not_found` for reserved keys (D25 to D27)
- [x] T017 The agent's writes compared with the web and the client API; the browser test of the demo under a hold
