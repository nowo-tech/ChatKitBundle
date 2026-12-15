# Tasks: client API v1 (2.4.0)

- [x] T001 Ports, values and event (`src/Contract`, `src/Model`, `src/Event`)
- [x] T002 Guard: budgets, Bearer, reachability, scope, context
- [x] T003 Controller: me, conversations (cursor), conversation, messages, message, read, realtime
- [x] T004 Tokenizer with per-reader references and link previews
- [x] T005 `realtime_events: ids` in ChatNotifier and the dock
- [x] T006 Configuration, extension, services, route loader, container parameters
- [x] T007 Tests: functional, limits, off, worker (500 rounds), tokenizer, values, OpenAPI parity, Vitest
- [x] T008 Docs: API.md, OpenAPI, CONFIGURATION, USAGE, SECURITY, UPGRADING, CHANGELOG, worker audit, concurrency
- [x] T009 2.4.1: `POST logout` (FR-CAPI-012): revoker port, guard, route, event, config, OpenAPI, docs, tests (incl. worker loop)
- [x] T010 2.4.1: audit ZBWv-I1/I2/I3 (FR-CAPI-013) and the dev lockfile refresh (ZBW-I3)
- [x] T011 2.18: `webUrl` (FR-CAPI-014: port, null default, `ChatWebUrls` checks, controller, tests incl. 404 parity) and
      `deletedReason` / `lastMessage.mine` (FR-CAPI-015); docs (API.md, USAGE, OpenAPI, CHANGELOG, UPGRADING)
- [x] T012 2.18: `POST|DELETE conversations/{uuid}/close` and `?closed=1` (FR-CAPI-016): route, event actions, feature,
      OpenAPI, docs, tests (parity with the web archive, scope, 404 parity)
- [x] T013 2.18.1: channels listed before their first message (FR-CAPI-017): `ChatChannelConversations`,
      `ChatService::channelConversation()`, every list path, tests (group member vs non-member, refusal, later pages,
      per-call cap), docs (USAGE, UPGRADING, CHANGELOG)
- [x] T014 2.18.1: ZKA-L1 `webUrl` checks (FR-CAPI-018), ZKA-I1 batch handler PHPDoc, ZKA-I2 OpenAPI `422`; `?focus=composer`
      on the full-page chat
- [x] T015 2.18.1 (owner decisions): "close all read" skips channels without messages; `ChatChannelOpeningEvent::$origin`;
      `channels.create_on_list` (env-only); UPGRADING for quota listeners; tests
