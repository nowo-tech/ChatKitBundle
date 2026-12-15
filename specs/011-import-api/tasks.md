# Tasks: Import API (Slack import) — 2.21

Nothing is started; tasks open once the owner answers Q-I-1..Q-I-20 of [`spec.md`](spec.md#owner-questions) and 2.19.0
(spec 010) is merged.

## 2.21.0 — core (phase 1)

- [ ] T001 Entities `ChatImport`, `ChatImportChannel`, `ChatImportRef`, `ChatGuestAuthor`; columns
      `nowo_chat_message.guest_author_id`, `nowo_chat_conversation.import_floor_message_id`,
      `nowo_chat_channel.import_state`; collation and user-reference listeners; schema-validate on MySQL / MariaDB /
      PostgreSQL / SQLite in both user-reference modes
- [ ] T002 `ChatImportPolicyInterface`, configuration `import.*` (build fails without a policy or without
      `channels.enabled`), value objects with validation, `ChatImportException` codes
- [ ] T003 Run lease (`begin`, `status`, `finish`) and `ChatImportChannel` state; worker-mode test (no state between
      calls)
- [ ] T004 `upsertChannel()` on spec 010's store (name suffix / fallback, topic, visibility, person rules, scope
      isolation, hidden `importing` state in every listing, search, recipient set and client API answer)
- [ ] T005 `upsertGuests()` and guest authors (display-name rules, inert everywhere: directory, picker, DM, mentions,
      members, reactions)
- [ ] T006 `importMessages()` chunk unit: mapping lookup, body pipeline with `ChatWriteOrigin::Import`, mention
      downgrade, truncation, timestamps, retention skip, out-of-order count, links without unfurl
- [ ] T007 Placeholder roots (create, fill in place, empty at seal), thread counters recomputed at seal
- [ ] T008 Reactions (mapped only, emoji validation, idempotent) and pins (`max_pins` at seal, no pin line)
- [ ] T009 Read floor in conversation and thread unread queries, digest and badges; `MARK_UNREAD` / `EDIT` / `DELETE`
      voter rules for imported rows
- [ ] T010 Side-effect switch: one test per event, realtime, push, digest, mention row, unfurl, auto-reply
- [ ] T011 `sealChannel()` (system line, floor, `last_message_at`, archive, events), `discardChannel()`, delta import
      rule (`channel_has_native_messages`)
- [ ] T012 Concurrency tests (two workers × three databases): same run, same chunk from two runs, seal vs late chunk,
      delta vs native send, guest erasure vs chunk; resume after a kill at every stage

## 2.21.0 — files, rendering, API, GDPR (phase 2)

- [ ] T013 Files: storage put with UUIDv5, `exists()` skip, `ChatImportFilePolicyInterface`, size / type / count caps,
      scan with `origin: import`, "File not imported"
- [ ] T014 Web rendering: "Imported" mark, guest author, placeholder, refused file; translations ×7; Vitest;
      Playwright 390 px + desktop; axe
- [ ] T015 Client API: `author.kind`, `author.guest`, `imported`, `importPlaceholder`, `channel.imported`; OpenAPI +
      parity test; API.md
- [ ] T016 GDPR: imported rows in export / erase, `exportGuest`, `eraseGuest`, `nowo:chat:import:forget`, purge of
      mapping rows and orphan guests
- [ ] T017 Docs: USAGE (host import chapter with a Slack example), CONFIGURATION, SECURITY (threat notes), CONCURRENCY
      (new write paths, volume numbers), UPGRADING (To 2.21.0 with the DDL), CHANGELOG
- [ ] T018 House audit and fixes

## 2.21.1

- [ ] T019 `ChatGuestAuthorsInterface::link()` (guest → account, batched, audited) and guest `from:` search
