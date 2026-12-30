# Tasks: ChatKit-owned channels (part A) — 2.19 / 2.22

Owner answers Q-A-1..Q-A-16: as recommended (2026-12-15). Amendments: [`spec.md`](spec.md#amendments-2026-12-15).
`[x]` done in the 2.19.0 PR, `[~]` partly done (what is left is listed under the task).

## 2.19.0 — model and web UI (first)

- [x] T001 Entities `ChatChannel`, `ChatChannelRule`, repositories, enums and models; collation and user-reference
      listeners; schema-validate on MySQL / MariaDB / PostgreSQL / SQLite in both user-reference modes
- [x] T002 Ports `ChatChannelPolicyInterface`, `ChatGroupSourceInterface`; configuration `channels.*` (build fails
      without a policy when enabled)
- [x] T003 `ChatChannelName` (normalisation, script check with and without ext-intl, skeleton) with a look-alike corpus
      test
- [x] T004 `ChatOwnedChannels` + `ChatChannelResolver` wired into `ChatAccess`, listings, recipients, mentions, push,
      digest, search, 2.18.1 listing; owned-prefix precedence test
- [x] T005 `ChatChannelVoter` and `ChatVoter` changes; 403/404 matrix tests
- [x] T006 `ChatChannelManager` (create, update, visibility, archive / unarchive, leave, rules, roles) with system
      lines, `ChatChannelChangedEvent`, `ChatChannelDeniedEvent`, last-admin invariant under lock
- [~] T007 Concurrency tests (two workers × three databases): look-alike creates, two last admins leaving, demote vs
      leave, archive vs send, idempotent replays, parallel import
- [x] T008 GDPR export and erasure for the new tables
- [x] T009 Import port and `nowo:chat:channels:import` (dry run, idempotent, suffix on look-alike, report)
- [~] T010 Web UI: create dialog, channel header items, settings panel (About / Members), archived banner, leave
      dialog, page-mode forms; translations ×7; Vitest; Playwright 390 px + desktop; axe; MWG checks

      Playwright 390 px + desktop and axe run in CI on this PR (Vitest covers the dialogs; page-mode forms reuse the
      dock dialogs); the PR ships only with every job green.
- T007 (corrected after audit ZKF-L5): 2.19 has **no** two-connection test. The multi-database CI jobs run the
  single-process suite on MySQL / MariaDB / PostgreSQL; the race losers are staged in one process with a test runner
  (`ChatChannelRacesTest`: a key claimed meanwhile, a lost unique-key race, a right or a scope lost before the lock, a
  lost import key). Real two-connection cases in `tests/Database` are T027 (open).
- T001 note: schema checked through the schema tool on MySQL 8 and PostgreSQL platforms and SQLite in tests.

## 2.19.0 — client API v1 and MCP facade (after T010)

- [x] T011 `ChatClientChannelsController`: `POST conversations`, `GET|PATCH …/channel`, `POST|DELETE …/archive`,
      `POST …/leave`, members routes, `GET channels/groups`; Idempotency-Key; budgets; `ChatClientApiWriteEvent`
- [x] T012 `me.features.channelManagement`, `channelCreate`, `me.channels`; `conversation.channel` block
- [x] T013 `ChatChannelsInterface` facade (`origin`) for the host application MCP tools
- [x] T014 OpenAPI + parity test; API.md (routes keyed by channel uuid: confirmed decision in the spec)
- [x] T015 Docs: USAGE, CONFIGURATION, SECURITY, CONCURRENCY, UPGRADING (To 2.19.0, DDL), CHANGELOG
- [~] T016 House audit and fixes (CS, PHPStan, Igor, coverage done; the house audit runs before the tag)

## 2.21.0 — explore / join (2.20.0 shipped the message origin badge)

- [x] T017 `ChatChannelExplorer`, optional `ChatChannelDiscoveryInterface` (`channels.discovery_source`); web
      *Explore channels* dialog (dock button, `?browse=channels`)
- [x] T018 `GET channels`, `POST channels/{key|uuid}/join` (web, client API, `ChatChannelsInterface::explore()` /
      `join()`); 404 parity tests (private, archived, out of scope, look-alike key); join races (same key, joined
      meanwhile, archived before the lock)
- [x] T020a `me.features.channelExplore`; OpenAPI; `ChatClientApiWriteEvent::CHANNEL_JOIN`
- [~] T021 Docs, CHANGELOG (CS, PHPStan, Rector, coverage done; the house audit runs before the tag)

## 2.22.0 — explorable scopes and visibility by scope (CK-EXPLORE-SCOPES)

- [x] T028 `ChatChannelExplorePolicyInterface` (explorable scopes): Explore, `channel.join`, `channel.see` for
      non-members of public channels; own channels listed whatever their scope; 404 parity; race under the lock
- [x] T029 `ChatChannelVisibilityPolicyInterface::allowsPublic()`: create, visibility change (under the lock), import
      (`madePrivate`, "N made private"); `403 visibility_forbidden`; `canCreatePublic`, `permissions.makePublic`; dock
- [x] T030 Docs (spec, API, OpenAPI, USAGE, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG); tests ×3 layers

## Later — conversation header slot (not in 2.21; to be scheduled)

- [ ] T019 `ChatConversationHeaderActionsInterface`, `ChatHeaderAction` validation and cap, dock rendering through
      UiKit `header_slot` (fallback partial without UiKit 2.84), optional UiKit adapter
- [ ] T020b `headerActions` in `GET conversations/{uuid}`, `me.features.headerActions`; OpenAPI

## Open audit follow-ups (2.19)

- [ ] T022 Audit ZKF-L3: look-alike names beyond the 2.19 skeleton — zero-width joiners, non-Latin/Greek/Cyrillic
      scripts, the Hangul filler, the Braille blank; consider `Spoofchecker::getSkeleton()` (intl) behind the same
      `name_key`, with a migration note for rows whose key changes
- [ ] T023 Audit ZKF-L4: the `name_taken` oracle — document it (SECURITY.md) and dispatch `ChatChannelDeniedEvent`
      when the holder of the name is not SEE-visible to the actor
- [ ] T024 Audit ZKF-I1: the moderator flag on archives brought in by the import (`archivedBy` never names a moderator)
- [ ] T025 Audit ZKF-I2: GDPR export of the archived channels a person created or archived
- [ ] T026 Audit ZKF-I5: `membersCount` without expanding every group rule (count query or cached count)
- [ ] T027 Audit ZKF-L5: real two-connection cases in `tests/Database` (look-alike creates, two last admins leaving,
      demote vs leave, archive vs send, replays, parallel import) in the database matrix
