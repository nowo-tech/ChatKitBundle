# FrankenPHP worker mode audit (kernel not reset between requests)

| Field | Value |
|-------|-------|
| Package | `nowo-tech/chat-kit-bundle` (`symfony-bundle`) |
| Audited revision | `1.0` (`main`, 2026-10-16) |
| Audit date | 2026-10-16 |
| Method | Manual review of every service under `src/` (95 production units, see `specs/001-baseline/code-inventory.md`) + Igor deep audit (`make igor`: 70 service files, 0 KO) + PHPStan FrankenPHP rulesets |
| **Verdict** | ✅ **Viable under scenario B** — no per-request data is kept in a shared service; the only memo lives on the `Request` object |

## Table of contents

- [Execution model assumed](#execution-model-assumed)
- [Summary](#summary)
- [1.26.0 additions (2026-11-10)](#1260-additions-2026-11-10)
- [1.26.3 fix: memos cleared at the request boundary, not only by `kernel.reset` (2026-11-11)](#1263-fix-memos-cleared-at-the-request-boundary-not-only-by-kernelreset-2026-11-11)
- [1.27.0 additions: the private entity manager (REQ-ARCH-001 rule 6)](#1270-additions-the-private-entity-manager-req-arch-001-rule-6)
  - [Host requirement: clear your entity managers when the services resetter is off (REQ-RUNTIME-002 rule 7)](#host-requirement-clear-your-entity-managers-when-the-services-resetter-is-off-req-runtime-002-rule-7)
- [1.32.0 additions: retention from the runtime-setting contract (2026-11-16)](#1320-additions-retention-from-the-runtime-setting-contract-2026-11-16)
- [1.37.0 additions: message search (2026-11-19)](#1370-additions-message-search-2026-11-19)
- [2.4.0 additions: client API v1 (2026-11-25)](#240-additions-client-api-v1-2026-11-25)
- [2.4.1 additions: client API logout (2026-11-26)](#241-additions-client-api-logout-2026-11-26)
- [2.5.0 additions: client API writes (2026-11-26)](#250-additions-client-api-writes-2026-11-26)
- [2.6.0 additions: typed cards and host slots (2026-11-26)](#260-additions-typed-cards-and-host-slots-2026-11-26)
- [2.7.0 additions: attachments (2026-11-26)](#270-additions-attachments-2026-11-26)
- [2.20.0 additions: after-commit side effects (2026-12-15)](#2200-additions-after-commit-side-effects-2026-12-15)
- [Justified findings](#justified-findings)
- [Rules for future code](#rules-for-future-code)
- [2.28.0 additions: contacts and direct conversations (2026-12-21)](#2280-additions-contacts-and-direct-conversations-2026-12-21)
- [2.29.0 additions: generic card lines (2026-12-21)](#2290-additions-generic-card-lines-2026-12-21)
- [2.30.0 additions: client card actions and read markers (2026-12-22)](#2300-additions-client-card-actions-and-read-markers-2026-12-22)
- [2.31.0 additions: client search (2026-12-22)](#2310-additions-client-search-2026-12-22)
- [2.32.0 additions: client message tools (2026-12-22)](#2320-additions-client-message-tools-2026-12-22)
- [2.33.0 additions: client forward (2026-12-22)](#2330-additions-client-forward-2026-12-22)
- [2.42.0 additions: thread broadcast (2026-12-24)](#2420-additions-thread-broadcast-2026-12-24)
- [Unreleased additions: legal hold (2026-12-30)](#unreleased-additions-legal-hold-2026-12-30)

## Execution model assumed

FrankenPHP worker mode boots the Symfony kernel once per worker and serves many requests with the same container. This audit assumes the **strict** variant: the kernel is **not** rebooted between requests.

- **A — kernel not rebooted, `services_resetter` still runs:** services tagged `kernel.reset` are reset between requests.
  This is what the stock Symfony kernel does in FrankenPHP worker mode, also with `FRANKENPHP_RESET_KERNEL=false`:
  `Kernel::handle()` calls `boot()`, which runs `services_resetter` before every request after the first (the flag
  only decides whether the kernel is cloned).
- **B — no reset at all:** any per-request state kept in a service leaks into the next request. This happens wherever
  the services resetter does not run: a host that removes or bypasses `services_resetter` or drives `http_kernel`
  directly, Messenger consumers started with `messenger:consume --no-reset`, and long-running console commands.

A bundle that is safe under **B** is safe under **A** and under classic mode / PHP-FPM.

## Summary

| Area | Status | Notes |
|------|--------|-------|
| Mutable state in shared services | ✅ | Services hold only constructor-injected collaborators and configuration (most are `final readonly`; controllers and `ChatAccess` keep no request data in properties). `ChatAccess` memoizes access answers in the current main request's attributes, never in a property: nothing crosses requests, even without `services_resetter`; console / Messenger compute every time (including the `usersByIds()` / `directPeer()` directory lookups). The property memos (`ChatReferences`, `ChatAvatars`, `ChatUserSettingsRepository`, `UserReferenceListener`) are emptied at every request / command / message boundary by `ChatRequestBoundaryListener` (since 1.26.3; see below), and by `kernel.reset`. |
| Caches | ✅ | Presence, recipient lists and digest markers live in the configured PSR-6 pool (`cache_pool`) with TTLs — shared storage, not process memory. |
| Static properties / `static` locals | ✅ | None |
| Request / user / locale captured in services | ✅ | Controllers and the Twig extension read the user and locale per call; no service stores them. |
| Superglobals, `putenv`, `ini_set`, `setlocale`, `exit` | ✅ | None in `src/` |
| Doctrine entities | ✅ | Per-row state (annotated `@igor-ignore` with the reason); not services. |
| Blocking I/O and timeouts | ✅ | No outbound HTTP or subprocess in the bundle; Mercure publishing uses the host's `HubInterface` client (timeouts in [USAGE.md](USAGE.md#timeouts)); Web Push / email run in Messenger workers. |
| PHPStan FrankenPHP rulesets | ✅ | `ruleset-classic.neon` + `ruleset-worker.neon` included in `phpstan.neon.dist` |
| Igor worker-state audit | ✅ | `make igor` in `release-check` (REQ-CS-008) |

## 1.26.0 additions (2026-11-10)

| Unit | Status | Notes |
|------|--------|-------|
| `ChatApiController::csrf()` (`GET …/api/csrf`, route `nowo_chat_api_csrf`) | ✅ | Reads the user and the session's `nowo_chat` token per call (token manager over the current request's session); nothing kept in the controller. |
| `ChatDockExtension` `$dialogRuntime` / `$packages` (`web_ui.dock.dialog_runtime`) | ✅ | A config boolean and the stateless `assets.packages` service; the runtime URL is computed per call. |
| Verified without the services resetter | ✅ | `ChatCsrfRefreshTest` drives the container's `http_kernel` (`handle()` + `terminate()`) directly: two people served in turn (50 rounds: each gets their own id, the other's token is refused) and 1,000 heartbeats (`presence` + `csrf`) under 64 KiB on stable Symfony. On Symfony 8.2.0-BETA1 the main firewall's `kernel.request` listener itself keeps about 0.7-1.5 KB per request (anonymous requests too, no bundle code involved); there the test compares the heartbeat's per-request slope with a host route behind the same firewall. |

## 1.26.3 fix: memos cleared at the request boundary, not only by `kernel.reset` (2026-11-11)

Scenario B above was not met by 1.9.0 to 1.26.2: four property memos were emptied only by `kernel.reset`, so wherever
the services resetter does not run (scenario B: a host that removes or bypasses `services_resetter` or drives
`http_kernel` directly, `messenger:consume --no-reset`, long-running commands) they crossed requests, messages or
commands. A stock web worker (scenario A, including `FRANKENPHP_RESET_KERNEL=false`) was not affected. The
security-relevant one was `ChatReferences::$resolved` (access-filtered reference cards per viewer): a revoked or deleted
item kept its card for that viewer until the process restarted. The bundle-owned path is the e-mail digest:
`ChatDigestDispatcher` under `messenger:consume --no-reset` kept a revoked card's title, subtitle and badge in the
preview, and kept sending digests to a user who had opted out (memoised `ChatUserSettings` row). 1.26.3 clears every memo at the boundaries the bundle sees itself
(REQ-RUNTIME-002 rule 1); `ResetInterface` stays as a second line (rule 2).

| Stateful unit | Holds | Cleared by |
|---------------|-------|------------|
| `ChatReferences::$resolved` | viewer id => `type:id` => card or "not readable" (access-filtered) | `ChatRequestBoundaryListener` + `kernel.reset` |
| `ChatReferences::$cardsResolved` (2.6) | card scope (person, conversation, context, API flag) => `type:id` => typed card or "hidden" | `ChatRequestBoundaryListener` + `kernel.reset` (the same `reset()`) |
| `ChatAvatars::$urls` | public id => sanitised picture URL | `ChatRequestBoundaryListener` + `kernel.reset` |
| `ChatUserSettingsRepository::$memo` | user id => managed `ChatUserSettings` | `ChatRequestBoundaryListener` + `kernel.reset` |
| `UserReferenceListener::$resolved` (id mode only) | `WeakMap` of entities whose users are set | `ChatRequestBoundaryListener` + `kernel.reset` |
| `ChatChannelRowMap` (2.23.1) | ChatKit-owned channel rows (by key, uuid, id, "not found" too) and their rules, for one main request; never a viewer's decision | `ChatRequestBoundaryListener` + `kernel.reset`; also a new main request, a row the current manager no longer holds, and `ChatChannelRequestMemo::reset()` after every channel write; nothing is kept without a request |
| `ChatWebContext` (2.24) | the host's web context per person (ChatWebContextResolverInterface) on the main request's attributes | the request itself (no property); `ChatRequestBoundaryListener` + `kernel.reset` remove it too |
| `ChatAccess` | access answers on the main request's attributes | the request itself (no property) |

**Boundary events** (`src/Worker/ChatRequestBoundaryListener.php`, registered in the bundle's `services.php`): main
`kernel.request` (priority 2048, before the firewall), `kernel.terminate`, `console.terminate`, Messenger
`WorkerMessageHandledEvent` and `WorkerMessageFailedEvent`. Sub-requests keep the memos of their main request. The
listener's references are lazy (an iterator of `IGNORE_ON_UNINITIALIZED_REFERENCE` references): only memos already
built in the process are reset, so a request that never touches the chat builds none of them.

**Worker tests** (one kernel, the container's `http_kernel` called directly: no reboot, no `services_resetter`):

- `tests/Functional/ChatWorkerAccessMemoTest.php`: Luis is granted document 7 and served its card; the grant is deleted
  with plain SQL; the next request shows the neutral "Content not visible" chip and no reference; granted again, the
  card comes back. Then two people (Ana, Luis) in turn for 200 rounds (400 requests) while Luis is granted and revoked
  every round and the host changes Ana's picture every round: each response holds only what that person may open now,
  and the picture of that request (the card is asserted first, so it is proven on every round); memory may grow by at
  most 4 MiB after a 20-round warm-up. The `/doc` test provider reads its grants from the database on every call.
- `tests/Integration/Worker/ChatRequestBoundaryListenerTest.php`: the listener is on every boundary event; the main
  `kernel.request` and the other boundaries empty the reference, avatar and settings memos; a sub-request does not;
  memos not built yet are skipped (the listener builds none), and built ones are emptied.
- `tests/Unit/Doctrine/UserReferenceListenerResetTest.php`: `reset()` forgets the resolved entities.
- Memory: `ChatCsrfRefreshTest` (1.26.0) keeps the 1,000-heartbeat flat-memory check (64 KiB on stable Symfony).

## 1.27.0 additions: the private entity manager (REQ-ARCH-001 rule 6)

| Stateful unit | Holds | Cleared by |
|---------------|-------|------------|
| `ChatKitEntityManager` (opt-in in 1.27–1.x, always since 2.0) | the private Doctrine manager of the chat rows, its rollback bookkeeping and its non-service repositories | `ChatRequestBoundaryListener` (last, after the memos) + `kernel.reset`: the manager is dropped FIRST, then its pending changes are logged (class and count) and cleared, each step guarded; recreated when closed, on another connection, or stale after a rollback (DBAL 4 middleware) |
| `PrivateManagerRepositoryFactory` | repositories of one private manager | collected with that manager (audit NZ pattern; the bundle's repositories are container services) |
| `StringReferenceSchemaGuard` (only with `doctrine.user_reference: string`) | whether the user columns were found binary NO PAD (a passed check only; a schema fact, never request data) | `kernel.reset`; a failing check keeps nothing, so the next query checks again |
| Port gates (`Port\*Gate`) | the host's twin | nothing request-scoped (stateless); the value copies (`ChatRequestContext`, `ChatSecurityUser`) are built per call |

Worker test: `tests/Functional/ChatPrivateEntityManagerWorkerTest.php` — one kernel, `http_kernel->handle()` /
`terminate()` (no services resetter), 300 rounds in which Ana and Eve each write in their own direct conversation with
Luis and list their conversations; each sees only hers, Eve's read of Ana's conversation answers 404, the private
manager is dropped after every request, an application insert left pending in the application's manager for the whole
run is never flushed, and memory grows by at most 4 MiB after a 30-round warm-up. Rule 4 (bundle-owned EMs): the
private manager is cleared at every boundary, recreated when closed, keeps no entity across requests, and the bundle's
transactions open and close within the call.

### Host requirement: clear your entity managers when the services resetter is off (REQ-RUNTIME-002 rule 7)

ChatKit reads `ChatUserSettings` (presence visibility, e-mail digest) through its private entity manager (since 2.0 always; in 1.x only with `doctrine.private_entity_manager: true`), which the bundle drops at every boundary. Your own entity managers are yours to clear: a host that
removes or bypasses `services_resetter`, drives `http_kernel` directly, starts `messenger:consume --no-reset` or runs
long console commands must also clear its Doctrine entity managers at every boundary (main request, Messenger
message, console command). Otherwise the identity map keeps returning the managed row this thread loaded first, and a
change another thread made (e.g. a user hiding their presence or opting out of digests) is not seen until the
manager is cleared (audit MC-C-L1). Stock Symfony, including FrankenPHP worker mode with
`FRANKENPHP_RESET_KERNEL=false`, runs the resetter and needs nothing extra.

## 1.32.0 additions: retention from the runtime-setting contract (2026-11-16)

| Unit | Status | Notes |
| --- | --- | --- |
| `RuntimeSettingRetentionPolicyProvider` (`runtime.retention_days`) | ✅ | `final readonly`, no state: asks the contract's `RuntimeSettingResolver` on every call. The resolver's memo holds one value per unit of work and is cleared by the contract's `RuntimeSettingBoundaryListener` (main `kernel.request`, `kernel.terminate`, `console.command` / `console.terminate`, Messenger worker events) and `kernel.reset`. `ChatRuntimeRetentionTest` runs 50 `set` + `nowo:chat:purge` rounds alternating two values in one kept-alive kernel: every purge sees the latest value. |
| `RetentionUnavailableException` | ✅ | Plain exception (setting id and reason, no stored value). |

## 1.37.0 additions: message search (2026-11-19)

| Unit | Status | Notes |
| --- | --- | --- |
| `ChatMessageSearch`, `ChatMessageSearchSql`, `ChatSearchIndex` | ✅ | `final readonly`, configuration and collaborators only. The viewer's scope (channel keys, agent flag) is built per call and passed down; nothing is memoised outside `ChatAccess`'s request attributes. The retention window is asked on every search (`ChatRetention`, as the purge). |
| `ChatSearchController`, `ChatMessageSearchProvider` (SearchKit) | ✅ | Read the user per call; the provider compares it with the query's identifier every time. |
| `ChatSearchSchemaListener` | ✅ | `final readonly`, the two table-name prefixes only. |
| Verified without the services resetter | ✅ | `ChatMessageSearchTest::testPermissionMatrix` serves five viewers in turn from one kernel that is never rebooted (`disableReboot()`): each gets exactly their own rows. |

## 2.4.0 additions: client API v1 (2026-11-25)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientApiGuard` | readonly; the host's resolver and context policy are asked on every request; the call (principal + context) is stored in the request attributes only (`_nowo_chat_client`) | Safe |
| `ChatClientApiController` | readonly, no property written | Safe |
| `ChatMessageTokens` | readonly; reference cards come from `ChatReferences`' per-request memo, which is emptied at every request boundary | Safe |
| `ChatClientApiRouteLoader` | runs while the router cache is built; no per-request state | Safe |
| Rate limiters `nowo_chat_client_ip` / `nowo_chat_client_token` | in the framework's rate-limiter pool (share it across workers) | Safe |

`ChatClientApiWorkerTest` covers this. It runs 500 rounds through `http_kernel` on one kernel with no resetter:

- two people in two contexts never see each other's context;
- a reference grant flipped every round shows exactly as the grant stands;
- a token revoked half-way is refused on the next request;
- memory stays within 4 MB after the warm-up.

## 2.4.1 additions: client API logout (2026-11-26)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientApiGuard::logout()` | readonly guard; the host's resolver and `ChatClientTokenRevokerInterface` are asked per call; the bearer and principal live in locals only | Safe |
| `ChatClientTokenRevokerInterface` (host) | contract: revoke per call, keep nothing of the call, own write unit | Host |
| Dock `statusRefreshTimer` (browser) | one debounce timer per dock instance (tab), cleared on `destroy()`; not server state | Safe |

`ChatClientApiLogoutTest::testSignInAndOutOnOneKernel` runs 300 rounds on one kernel with no resetter: two people sign in
and out in turn, each logout revokes only its own token, the other person keeps being served, and memory stays flat.
`ChatClientApiWorkerTest` now signs its token out half-way with `POST logout`.

## 2.5.0 additions: client API writes (2026-11-26)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientApiController` write routes (send, thread reply, reactions, edit, delete) | readonly; the key, the text, the call and the looked-up rows are locals; the write is `ChatService`'s own unit of work | Safe |
| `ChatClientApiGuard` (`writes()`, `written()`, write and send budgets) | readonly; the flag is configuration; the budgets live in the rate-limiter pool; `ChatClientApiWriteEvent` is built per call | Safe |
| `ChatService::editWith()`, `deleteWith()`, `setReaction()` | the claim and completion closures are passed per call and run inside the unit of work; nothing is kept | Safe |
| Rate limiter `nowo_chat_client_write` | in the framework's rate-limiter pool (share it across workers) | Safe |

`ChatClientApiWritesTest::testOnOneKernelNothingOfAWriteStays` writes 120 times (60 sends, 60 reactions) through
`http_kernel` on one kernel with no resetter, two people and two tokens in turn: every answer is the caller's own
(`mine`), every count is exact. The race writers (`tests/Database/Support/concurrent-writer.php`, modes `capisend`,
`capireact`, `capichat`) are worker loops too: 60 client API requests per process, no transaction left open, no closed
manager. Igor: no new mutable property or static.

## 2.6.0 additions: typed cards and host slots (2026-11-26)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatCards` | the tagged card, composer action and slot providers (constructor) and the card provider map built once from them (`$byKey`, like `ChatReferences::$byKey`: container data, not request data) | Safe |
| `ChatReferences` | new per-request memo `$cardsResolved`, keyed by the full card scope, emptied with `$resolved` by `reset()` at every request boundary | Safe |
| Card, composer action and slot value objects | `final readonly`, built per call | Safe |

`ChatCardsWorkerTest` grants and revokes a card at every request for 300 rounds on one kernel (no services resetter):
each request renders the card as the host answers it then, and memory stays flat. Igor: 0 KO, 0 WARN.

## 2.7.0 additions: attachments (2026-11-26)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatAttachments`, `ChatAttachmentScan`, `ChatAttachmentObjects`, `ChatAttachmentCleanup`, `ChatAttachmentDownloads`, `ChatAttachmentViews`, `ChatAttachmentFileContext` | `final readonly`, collaborators only; rows re-read by id or uuid on every call, never kept | Safe |
| `ChatAttachmentSigner` | the HMAC key derived from `kernel.secret` once in the constructor (constant container data) | Safe |
| `ChatAttachmentOptions`, `ChatAttachmentTypes` | configuration built at container build; `effectiveMaxBytes()` reads php.ini on every call | Safe |
| `ChatFileStream` | per-call value object over StorageKit's `FileStream`, closed in `finally` (and on destruct); not cloneable or serializable | Safe |
| `ChatAttachmentsSweepCommand` | none | Safe |

Upload bytes stay in PHP's own temporary file (read, never moved); nothing is buffered in a service. The scanner
contract forbids keeping the stream. `ChatAttachmentsWorkerTest` uploads, scans, sends and downloads for 300 rounds on
one kernel with a block every other round: access follows the rows on every request and memory stays flat. Igor: 0 KO.

## 2.20.0 additions: after-commit side effects (2026-12-15)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatAfterCommit` (only with `defer_side_effects_to_commit`) | held / ready closures of the current transaction; dropped on rollback and at an unseen end, run at the safe points, and **emptied** (with a warning when something was left) at the main `kernel.request` and by `kernel.reset` | Safe |
| `ChatAfterCommitEventDispatcher` | none (decorates the dispatcher for ChatKit's services only) | Safe |
| `ChatMessageOrigin`, `ChatDockExtension::$originLabels` | constants; the label map is container data | Safe |

`ChatAfterCommitKernelTest::testANewRequestStartsWithNothingHeld` leaves a transaction open with a held effect and
starts the next request on the same kernel: nothing crosses.

## Justified findings

Inline `@phpstan-ignore` comments for a rule of `nowo-tech/phpstan-frankenphp` (REQ-CS-006 rule 4). This is the complete
list, 21 comments (4 in `src/`, 17 in `tests/`); `phpstan.neon.dist` ignores nothing. Every comment gives its reason in
parentheses.

| Place | Comments | Identifier | Why the rule cannot be met |
|-------|----------|------------|----------------------------|
| `src/Doctrine/ChatKitEntityManager.php`, `flush()` | 1 | `frankenphp.worker.noFlushWithoutClosedManagerRecovery` | This is the manager's own `flush()`. The recovery is in the same class: `live()` replaces a closed private manager on the next call, and the transaction runner resets the manager after a failed write |
| `src/Service/ChatMentions.php`, `sync()` | 1 | `frankenphp.worker.noFlushWithoutClosedManagerRecovery` | Runs only inside the unit of work of `ChatService`. The transaction runner recovers the manager when the unit fails; a second recovery inside the unit would hide the failure from it |
| `src/Import/ChatImportHistory.php`, the two writes of an import unit | 2 | `frankenphp.worker.noFlushWithoutClosedManagerRecovery` | The import facade runs every unit through `ChatKitWrites::runRecovering()`, which recovers the manager |
| `tests/Integration/Doctrine/StringReferenceLookAlikeWritesTest.php` | 1 | `frankenphp.worker.noFlushInHandWrittenTransaction` | The test plays a host application that flushes inside its own transaction. Test only |
| `tests/Integration/Doctrine/PrivateEntityManagerPartsTest.php` | 1 | `frankenphp.worker.noRollbackAfterNestedBegin` | The test plays the host application's own transaction around ChatKit. Test only |
| `tests/Integration/BundleBootTest.php`, `tests/Support/Deprecation/DeprecationRecorder.php` | 2 | `frankenphp.worker.noSetErrorExceptionHandler` | Collecting the deprecations raised by a call needs an error handler. It is restored right after. Test only |
| `tests/Database/Support/LoadDatabaseTestCase.php` (2), `tests/Database/HostStiUserAcrossManagersDatabaseTest.php` (1), `tests/Database/SchemaForeignKeysDatabaseTest.php` (1) | 4 | `frankenphp.worker.noMutableStaticProperty` | The flag "the schema exists" has to outlive the test object, so that the schema is created once per test process. Test only |
| `tests/Integration/Import/ChatImporterTargetRaceTest.php`, `ChatImporterFinishedRunRaceTest.php`, `ChatImportHistoryRaceTest.php`, `tests/Integration/Channel/ChatImportedDirectRaceTest.php`, `ChatChannelTrashProcessRaceTest.php`, `tests/Integration/Service/ChatChannelRaceTest.php` | 6 | `frankenphp.classic.noUnlimitedIoTimeout` | A race needs real second PHP processes, and `proc_open()` has no timeout argument. Each child ends with its database lock wait. Test only |
| `tests/Database/ConcurrentWritersTest.php` | 1 | `frankenphp.classic.noUnlimitedIoTimeout` | The same: real second PHP processes. The CI job has a timeout. Test only |
| `tests/Database/Support/SecondConnection.php` | 1 | `frankenphp.classic.noUnlimitedIoTimeout` | The same: a real second PHP process. `stream_set_timeout()` bounds every read. Test only |
| `tests/Support/race/import_history.php` | 1 | `frankenphp.classic.noExitOrDie` | The process has to die with its transaction open, like a killed worker. Test only |

## Rules for future code

- Keep presence, typing and counters in storage (database / cache pool / Mercure), never in service properties.
- Per-request memoization goes on the `Request` (as `ChatAccess` does), or in a service implementing `ResetInterface`
  that is also cleared by `ChatRequestBoundaryListener` (add it there). `kernel.reset` alone is not enough.
- Any outbound client added later needs explicit timeouts (REQ-RUNTIME-001).

Re-run this audit (and update the table) whenever services are added under `src/`.

## 2.28.0 additions: contacts and direct conversations (2026-12-21)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientPeople` | readonly; the candidates, the names compared and the conversations found are locals; people and access are asked again per request | Safe |
| `ChatClientDirectOpener` | readonly; the key, the hash and the closures are locals | Safe |
| `ChatClientDirectController` | readonly; the call is a request attribute, as for the other client API controllers | Safe |
| `ChatService::openDirectWith()` | the claim and completion closures are passed per call and run inside the unit of work | Safe |

`ChatClientApiDirectTest::testNothingIsKeptBetweenRequestsOnOneKernel` runs 200 rounds on one kernel with no resetter while
the people of a context change between requests: every answer follows its own request, and memory stays flat.

## 2.29.0 additions: generic card lines (2026-12-21)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatCards::previewLine()` | nothing kept: the provider is asked each time with the reader's locale, the line is a local | Safe |
| `ChatReferences::plainText()` | the lines of a message are a local list passed to the replacement closure | Safe |

`ChatCardPreviewLineTest` reads the same message in two languages and changes the provider's line between requests on one kernel:
every answer follows its own request.

## 2.30.0 additions: client card actions and read markers (2026-12-22)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientCards` | readonly; the offer is computed from the call per request; the card after an action is rendered by `ChatCards` directly, never read from the request memo of `ChatReferences` | Safe |
| `ChatClientCardsController` | readonly; the call is a request attribute, the key and the value are locals | Safe |
| `ChatCardActions::selectOptions()` / `handles()` | the options are locals; `handles()` reads the handler map built once from the container's immutable tagged services | Safe |
| `ChatThreads::cursor()` | reads the row per call | Safe |

`ChatClientApiCardActionsTest::testOneKernelServesEveryoneInTurn` serves a token that may act, a read-only token, a viewer
without actions and an out-of-context request in turn on one kernel with no resetter, with the card changed between rounds:
every answer follows its own request and the card is read fresh each time.

## 2.31.0 additions: client search (2026-12-22)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientSearchController` | readonly; the call is a request attribute, the query, the cursor and the narrowing closure are locals | Safe |
| `ChatMessageSearch::searchWithin()` | readonly, as `search()`; the per-conversation answers of the narrowing live in a local array of one `collect()` call, never in a property | Safe |
| `ChatClientApiGuard` (`BUDGET_SEARCH`) | the limiter factory is a service; the bucket lives in the rate-limiter pool | Safe |

`ChatClientApiSearchTest::testOneKernelServesEveryoneInTurn` serves two people and two contexts in turn on one kernel with
no resetter, twenty rounds: every answer follows its own request and memory stays flat.

## 2.32.0 additions: client message tools (2026-12-22)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientMessageToolsController` | readonly; the call is a request attribute, the key, the cursor, the link and its candidates are locals | Safe |
| `ChatMessageActions::markSaved()` / `savedPage()` | readonly; the key hooks and the visibility closure are arguments of one call, the per-conversation answers a local array | Safe |
| `ChatService::pinWith()` | stateless; the message is re-read into the request's entity manager under the lock | Safe |

`ChatClientApiMessageToolsTest::testOneKernelServesManyCallers` serves two people and two contexts in turn on one kernel
with no resetter, forty rounds: info, the Saved list and its context never leak between callers.

## 2.33.0 additions: client forward (2026-12-22)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatClientForwardController` | readonly; the call is a request attribute, the body, the targets, the key and the copies are locals | Safe |
| `ChatForwarder::forward()` | readonly; the context and the API flag are arguments, the owned channel rows and the wrapped claim / completion closures live for one call | Safe |
| `ChatChannelRepository::lockSharedArchived()`, `ChatService::stillThereShared()` | stateless; one locking read in the current unit | Safe |
| `ChatClientApiGuard::spendSends()` | readonly; the rate limiter's storage is the framework's pool | Safe |

`ChatClientApiForwardTest::testOneKernelServesManyCallers` serves two people and two contexts in turn on one kernel with no
resetter, thirty rounds: the picker of one context or person never shows another's conversations.

## 2.42.0 additions: thread broadcast (2026-12-24)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatThreads::reply()` (`broadcast`) | readonly; the flag is an argument, the draft and the hash are locals | Safe |
| `ChatService::postAll()` | the lock list and the stored message are locals of one call | Safe |
| `ChatAccess::canReplyInChannelThreads()` | memoised in the request memo (reset at the request boundary, like `canWriteChannel()`) | Safe |
| `ChatPresenter` / `ChatThreadContextView` | the context is built per message and per reader; nothing kept | Safe |
| `ChatImportChunkWriter` (re-mark) | the rows to mark are a local of one chunk | Safe |

`ChatThreadBroadcastApiTest` serves several people in turn on one kernel (`disableReboot()`): each reader's context and
`canBroadcast` are their own.

## Unreleased additions: legal hold (2026-12-30)

| Service | State | Verdict |
| --- | --- | --- |
| `ChatPurgeHolds` | readonly; every question reaches the host, no answer is kept; whether a hold left something is read again every time | Safe |
| `ChatHoldAwarePurge` | readonly; cursors, pages and counts are locals of one run | Safe |
| `ChatHeldMessages`, `ChatHeldPreviews`, `ChatHeldContent`, `ChatHeldShelf` | readonly; nothing kept | Safe |
| `PurgeHoldPass` | build time only | Safe |
| `ChatChannelTrash`, `ChatConversationPurger` (`$holds`) | the authors of a channel are a local of one run; the question is asked again in every unit | Safe |

`ChatHoldPurgeTest` and `ChatHeldMessagesTest` change the host's answer between runs on one kernel, without a reset: each
run follows the current answer.
