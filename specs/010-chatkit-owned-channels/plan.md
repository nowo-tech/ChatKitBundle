# Plan: ChatKit-owned channels (part A) — 2.19 / 2.22

Spec: [`spec.md`](spec.md). Nothing here is built yet; the plan follows the owner's order (web UI first, then the
client API v1 and the desktop client).

## Units

- **New (2.19)**:
  - Entities `Entity/ChatChannel` (table `nowo_chat_channel`), `Entity/ChatChannelRule` (`nowo_chat_channel_rule`),
    repositories with `ChatKitRowLock` reads.
  - Contracts `ChatChannelPolicyInterface`, `ChatGroupSourceInterface`, `ChatChannelImportSourceInterface`,
    `ChatChannelsInterface` (facade for MCP / host code).
  - `Channel/ChatOwnedChannels` (store answering the `ChatChannelSourceInterface` questions), `Channel/ChatChannelResolver`
    (owned prefix first, then the host source), `Channel/ChatChannelName` (normalisation, script check, skeleton),
    `Channel/ChatChannelManager` (create, update, archive, leave, rules, roles; one write unit each),
    `Channel/ChatChannelRequestMemo` (`ResetInterface`).
  - `Security/ChatChannelVoter`; `ChatVoter` reads `VIEW` / `SEND` / `MODERATE` for owned channels through the resolver.
  - Events `ChatChannelChangedEvent`, `ChatChannelDeniedEvent`; enums `ChatChannelVisibility`, `ChatChannelRole`,
    `ChatChannelRuleKind`, `ChatChannelChange`; models `ChatGroupRef`, `ChatGroupView`, `ChatChannelSettingsView`,
    `ChatChannelRuleView`, `ChatChannelDecision`, `ChatChannelImport`.
  - Web: `Controller/ChatChannelsController` (dock JSON + page-mode forms), Twig dialogs, dock `channels.ts`
    (create dialog, settings panel, members combobox, archived banner, leave), translations ×7.
  - Client API: `ClientApi/ChatClientChannelsController`, route loader entries, OpenAPI, parity test.
  - Command `nowo:chat:channels:import`.
- **New (2.21)**: `Channel/ChatChannelExplorer`, `ChatChannelDiscoveryInterface` (optional), explore dialog,
  `GET channels`, `POST channels/{key|uuid}/join`. **Later** (header slot): `ChatConversationHeaderActionsInterface`, `ChatHeaderAction`,
  `ChatHeaderActions` (gate, validation, cap), header slot rendering, optional UiKit adapter, `headerActions` in
  `GET conversations/{uuid}`.
- **Extended**: `ChatAccess` (resolver instead of the source gate), presenter (`channel` block, archived banner),
  `ChatPersonalData` (export / erase), `ChannelKeyCollationListener` (binary collation on `scope_key`, `name_key`,
  `group_id`), `UserReferenceListener` (new reference columns), `Configuration` (`channels.*`, `header_actions.*`),
  `me.features` / `me.channels`.

## Configuration (per profile)

```yaml
channels:
    enabled: false                 # off: nothing changes
    key_prefix: 'chatkit:'         # the host application: 'channel:' (keeps its keys on import)
    policy: null                   # service id of ChatChannelPolicyInterface (required when enabled)
    group_source: null             # service id of ChatGroupSourceInterface (optional)
    import_source: null            # service id of ChatChannelImportSourceInterface (optional)
    max_rules_per_request: 50
    discovery_source: null         # 2.21: service id of ChatChannelDiscoveryInterface (optional; Explore is always on with channels)
header_actions:                    # later (header slot)
    enabled: false
    max: 5
    uikit_subject_type: null       # opt-in UiKit 2.84 registry adapter (web only)
```

## Decisions

- ChatKit owns name, description, visibility, archive and rules; the host keeps people, groups, scopes, "may create"
  and "is moderator". Membership is never cached across requests and never read from `nowo_chat_participant`.
- One channel = one `ConversationKind::Channel` conversation, created with the channel (no lazy creation for owned
  channels); the 2.18.1 listing works the same for both kinds.
- The owned key prefix always wins over the host source: safe import with no read-only window, and a host can never
  shadow a ChatKit channel.
- Uniqueness and look-alikes are enforced by a database unique key on the skeleton, so concurrency needs no lock for
  create; everything else locks the channel row, then the conversation row (send only locks the conversation: no
  deadlock).
- Moderators act without membership and are never named to members.
- Header slot: ChatKit's own port, UiKit partial for rendering (see spec Q-A-13).
- No Doctrine migration class shipped (house rule); UPGRADING carries the DDL per platform.

## Order of work

1. Model, ports, resolver, voter, manager, events, system lines, GDPR, import (PHP only) with unit + integration +
   concurrency tests.
2. Web UI (dock + page mode), translations, Vitest, Playwright (390 px and desktop), axe.
3. Client API routes, `me.features`, OpenAPI parity, facade for MCP.
4. Docs: USAGE (channels chapter), CONFIGURATION, API.md, SECURITY (threat notes: look-alikes, private discovery,
   moderators), CONCURRENCY (new write paths), UPGRADING (To 2.19.0), CHANGELOG.
5. House audit, fixes, draft PR. Then 2.21 (explore / join) and later the header slot on the same pattern.
