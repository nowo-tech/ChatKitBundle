# Tasks: ChatKit-owned channels (part A) — 2.19 / 2.20

Nothing is started; tasks open once the owner answers Q-A-1..Q-A-16 of [`spec.md`](spec.md#owner-questions).

## 2.19.0 — model and web UI (first)

- [ ] T001 Entities `ChatChannel`, `ChatChannelRule`, repositories, enums and models; collation and user-reference
      listeners; schema-validate on MySQL / MariaDB / PostgreSQL / SQLite in both user-reference modes
- [ ] T002 Ports `ChatChannelPolicyInterface`, `ChatGroupSourceInterface`; configuration `channels.*` (build fails
      without a policy when enabled)
- [ ] T003 `ChatChannelName` (normalisation, script check with and without ext-intl, skeleton) with a look-alike corpus
      test
- [ ] T004 `ChatOwnedChannels` + `ChatChannelResolver` wired into `ChatAccess`, listings, recipients, mentions, push,
      digest, search, 2.18.1 listing; owned-prefix precedence test
- [ ] T005 `ChatChannelVoter` and `ChatVoter` changes; 403/404 matrix tests
- [ ] T006 `ChatChannelManager` (create, update, visibility, archive / unarchive, leave, rules, roles) with system
      lines, `ChatChannelChangedEvent`, `ChatChannelDeniedEvent`, last-admin invariant under lock
- [ ] T007 Concurrency tests (two workers × three databases): look-alike creates, two last admins leaving, demote vs
      leave, archive vs send, idempotent replays, parallel import
- [ ] T008 GDPR export and erasure for the new tables
- [ ] T009 Import port and `nowo:chat:channels:import` (dry run, idempotent, suffix on look-alike, report)
- [ ] T010 Web UI: create dialog, channel header items, settings panel (About / Members), archived banner, leave
      dialog, page-mode forms; translations ×7; Vitest; Playwright 390 px + desktop; axe; MWG checks

## 2.19.0 — client API v1 and MCP facade (after T010)

- [ ] T011 `ChatClientChannelsController`: `POST conversations`, `GET|PATCH …/channel`, `POST|DELETE …/archive`,
      `POST …/leave`, members routes, `GET channels/groups`; Idempotency-Key; budgets; `ChatClientApiWriteEvent`
- [ ] T012 `me.features.channelManagement`, `channelCreate`, `me.channels`; `conversation.channel` block
- [ ] T013 `ChatChannelsInterface` facade (`origin`) for Beacon MCP tools
- [ ] T014 OpenAPI + parity test; API.md
- [ ] T015 Docs: USAGE, CONFIGURATION, SECURITY, CONCURRENCY, UPGRADING (To 2.19.0, DDL), CHANGELOG
- [ ] T016 House audit and fixes

## 2.20.0 — explore / join and header slot

- [ ] T017 `ChatChannelExplorer`, optional `ChatChannelDiscoveryInterface`; web Explore page / dialog
- [ ] T018 `GET channels`, `POST channels/{key|uuid}/join`; 404 parity tests (private, archived, out of scope,
      look-alike key)
- [ ] T019 `ChatConversationHeaderActionsInterface`, `ChatHeaderAction` validation and cap, dock rendering through
      UiKit `header_slot` (fallback partial without UiKit 2.84), optional UiKit adapter
- [ ] T020 `headerActions` in `GET conversations/{uuid}`, `me.features.channelExplore` / `headerActions`; OpenAPI
- [ ] T021 Docs, CHANGELOG, house audit
