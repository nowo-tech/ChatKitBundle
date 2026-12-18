# Tasks: Import API (external chat history) — 2.25

Owner answers: Q-I-1..Q-I-20 accepted as recommended (2026-12-15). Spec 010 is merged. Phase 1 ships in 2.25.0; the
items marked *deferred* stay open for a later minor.

## 2.25.0 — core (phase 1)

- [x] T001 Entities `ChatImport`, `ChatImportChannel`, `ChatImportRef`, `ChatGuestAuthor`; columns
      `nowo_chat_message.guest_author_id`, `nowo_chat_conversation.import_floor_message_id`,
      `nowo_chat_channel.import_state`; collation and user-reference listeners; schema names test; the import tests run
      on SQLite locally and on MySQL / MariaDB / PostgreSQL in the CI database matrix (filter `ChatImporter`), in
      `relation` and `id` user-reference modes. Extra column: `nowo_chat_import.label` (the host's run label).
- [x] T002 `ChatImportPolicyInterface`, configuration `import.*` (build fails without a policy or without
      `channels.enabled`), value objects with validation, `ChatImportException` codes
- [x] T003 Run lease (`begin`, `status`, `finish`) and `ChatImportChannel` state; every call re-reads run, policy and
      rows (worker mode: the request memo is emptied on every call, chunk rows leave the manager)
- [x] T004 `upsertChannel()` on spec 010's store (name suffix / fallback, topic, visibility, person rules, scope
      isolation, hidden `importing` state in the lists, Explore, `channelsOf()`, owned-row lookups — so access checks,
      search, client API and realtime recipients — until sealed)
- [x] T005 `upsertGuests()` and guest authors (display-name rules; guests are not users, so the directory, picker, DM,
      mentions, members and reactions never see them)
- [x] T006 `importMessages()` chunk unit: mapping lookup, body pipeline (the send sanitiser in a dedicated import write
      path instead of a `ChatWriteOrigin` flag on `send`: none of `send`'s side effects is reachable from it), mention
      downgrade, truncation, timestamps, retention skip, out-of-order count, Links rows without unfurl
- [x] T007 Placeholder roots (create, fill in place, counted empty at seal), thread counters recomputed at seal
- [x] T008 Reactions (mapped only, emoji validation, caps, idempotent per chunk) and pins (`max_pins` at seal, no pin
      line)
- [x] T009 Read floor in the conversation unread query (used by lists, badges, digest and the client API; imports write
      no thread-read or mention rows); `MARK_UNREAD` / `EDIT` / `DELETE` / placeholder voter rules
- [x] T010 Side-effect switch: tests assert no realtime publish, push, mention row, participant row, or message event
      for imported rows (only the audit events at seal and finish)
- [x] T011 `sealChannel()` (system line, floor, `last_message_at`, archive, events), `discardChannel()`, delta import
      rule (`channel_has_native_messages`)
- [x] T012 Concurrency: staged races (begin lost to a parallel begin, duplicate key retried once then `conflict`,
      transient failure, busy lease and expired lease, seal / discard vs late chunk); resume = the same chunks again
      (duplicates). *Deferred:* two-process worker stress runs in `tests/Database`.

## Later — files, rendering, API, GDPR (phase 2)

- [ ] T013 *Deferred.* Files: storage put with UUIDv5, `exists()` skip, `ChatImportFilePolicyInterface`, size / type /
      count caps, scan with `origin: import`, "File not imported" (2.25.0 counts files as `filesRefused`, reason
      `files_not_supported`, and keeps the message)
- [ ] T014 *Partly done.* Done: guest author name, placeholder text, localised import line, translations ×7, message
      JSON fields. Open: dock "Imported" mark, Vitest, Playwright 390 px + desktop, axe
- [ ] T015 *Partly done.* Done: `placeholder: true` on placeholder roots (OpenAPI, API.md), `readUpTo` with the read
      floor. Deferred: `author.kind`, `author.guest`, `imported`, `channel.imported`
- [ ] T016 *Partly done.* Done: imported rows in the user export, `exportGuest`, `eraseGuest`, `ChatGuestAuthorsInterface::find()`,
      mapping rows purged with their conversation. Open: `nowo:chat:import:forget`, purge of orphan guests
- [x] T017 Docs: USAGE (import chapter), CONFIGURATION, SECURITY, CONCURRENCY, UPGRADING (To 2.25.0 with the DDL),
      CHANGELOG
- [x] T018 House checks: PHPUnit, PHPStan, CS, Rector, Igor, PHPDoc gate, translation parity

## Audit ZMP (PR #186 @ e6093a2) follow-ups, done in this PR

- [x] M1 reaction emoji exact collation (listener + UPGRADING ALTER), `findOneFor()` emoji check, import reactions in
      savepoints (folding schemas drop and count), CHANGELOG Fixed, DB-matrix test (native + import)
- [x] M2 dock author groups: guests (no uuid) compared by guest id and name; Vitest; assets rebuilt
- [x] L1 one emoji per distinct value, each person once; L2 authors, reactors, pinners, creator scope-checked;
      L3 visibility and members only until the first seal; L4 `channel_busy`, discard deletes only the run's row;
      L5 guest row locks (chunk + erasure) with the race test; L6 placeholder authored by no one, client API
      `placeholder`; L7 `readUpTo` with the floor; L8 channel `createdAt` bounds (`invalid_timestamp`)
- [x] I8 spec neutralised, `/specs` export-ignored; I9 exact emoji mapping in USAGE
- [ ] I1–I7 recorded only (see the audit appendix)

## Later

- [ ] T019 `ChatGuestAuthorsInterface::link()` (guest → account, batched, audited) and guest `from:` search
