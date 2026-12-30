# Tasks: chat attachments and the secret hand-off (2.7.0)

- [x] T001 Contracts (scanner, scope resolver, attachments service), value objects, enums, events, entity, repository
- [x] T002 Upload (sanitize, sniff, StorageKit, unit, idempotency), scan (CAS lease, verdict, backoff, alert), send
      with files, remove, block, views, signed downloads, file context, cleanup with messages / purges / erasure
- [x] T003 Dock routes and the web download; client API routes, `me`, message files, send field; OpenAPI 1.4.0
- [x] T004 Configuration (`attachments`, `web_ui.dock.secret_handoff`), limiters, build checks, services
- [x] T005 Front end: tray, send when ready, file cards, downloads, realtime state, forward hidden; secret hand-off
      (probe, event, warning template, cleared draft, edit and thread kinds); CSS, icons, translations (7 locales)
- [x] T006 Tests: unit, functional (SC-002, edges, routes, off), client API, worker memory, two-session races, Vitest
- [x] T008 FR-010 attach policy port (owner decision 2026-11-26): upload and send checks, tests, docs
- [x] T007 Docs: CHANGELOG, UPGRADING (the host application adoption), USAGE, API, CONFIGURATION, CONCURRENCY, SECURITY, worker
      audit, ROADMAP, code inventory
