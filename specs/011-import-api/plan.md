# Plan: Import API (import of another chat's history) — 2.25

Spec: [`spec.md`](spec.md). Nothing here is built yet. Builds on [spec 010](../010-chatkit-owned-channels/plan.md)
(2.19.0 owned channels); work starts once 2.19.0 is merged and the owner has answered Q-I-1..Q-I-20.

## Units

- **New**:
  - Entities `Entity/ChatImport` (`nowo_chat_import`), `Entity/ChatImportChannel` (`nowo_chat_import_channel`),
    `Entity/ChatImportRef` (`nowo_chat_import_ref`), `Entity/ChatGuestAuthor` (`nowo_chat_guest_author`), repositories
    with `ChatKitRowLock` reads and batched mapping lookups.
  - Contracts `ChatImportInterface` (facade), `ChatImportPolicyInterface` (required when `import.enabled`),
    `ChatImportFilePolicyInterface` (optional, quota), `ChatGuestAuthorsInterface` (find; `link` in 2.21.1).
  - Models `ChatImportStart`, `ChatImportChannel`, `ChatImportMember`, `ChatImportGuest`, `ChatImportMessage`,
    `ChatImportAuthor`, `ChatImportReaction`, `ChatImportFile`, `ChatImportFileDecision`, views `ChatImportRunView`,
    `ChatImportChannelView`, `ChatImportChunkView`, `ChatImportReport`; `ChatImportException` (codes).
  - `Import/ChatImporter` (facade implementation), `Import/ChatImportLease`, `Import/ChatImportChunkWriter` (one unit
    per chunk), `Import/ChatImportPlaceholders`, `Import/ChatImportSealer`, `Import/ChatImportFiles`,
    `Import/ChatImportMentions` (downgrade to plain text), enum `ChatWriteOrigin` (`Native`, `Import`).
  - Events `ChatImportedEvent`, `ChatImportFinishedEvent`, `ChatGuestErasedEvent`.
  - Commands `nowo:chat:import:status <run>`, `nowo:chat:import:forget <run|--older-than>`.
- **Extended**:
  - `ChatMessage` (`guestAuthor`, `meta.import`, `isImported()`, `isImportPlaceholder()`), `ChatConversation`
    (`importFloorMessageId`), spec 010 `ChatChannel` (`importState`).
  - `ChatMessageRepository::countUnreadByConversation()` and thread unread queries (read floor), `ChatOwnedChannels` /
    listings / search scope (hide `importing`), `ChatVoter` (`EDIT` / `DELETE` / `MARK_UNREAD` / `SEND` / `REACT` /
    `PIN` rules for imported rows and importing channels).
  - The send body pipeline (`ChatMessaging` internals) takes `ChatWriteOrigin`; side-effect dispatch points check it.
  - `ChatPresenter` (author kind, guest, imported mark, placeholder, refused file), dock TypeScript + Twig, translations ×7.
  - Client API message / conversation rows, OpenAPI, parity test.
  - `ChatPersonalData` (`exportGuest`, `eraseGuest`, imported rows in export), `ChatConversationPurger` (mapping rows,
    orphan guests), `ChatAttachmentScannedEvent` / `ChatAttachmentBlockedEvent` (`origin`).
  - `ChannelKeyCollationListener` (new binary columns), `UserReferenceListener` (`started_by_*`), `Configuration`.

## Configuration (per profile)

```yaml
import:
    enabled: false            # needs channels.enabled: true (spec 010); build fails otherwise
    policy: null              # service id of ChatImportPolicyInterface (required when enabled)
    file_policy: null         # service id of ChatImportFilePolicyInterface (optional; host quota)
    chunk_size: 200           # max messages per importMessages() call (1..1000)
    chunk_bytes: 2097152      # max body bytes per chunk
    lease_seconds: 120        # run lease of one worker
    file_roots: []            # directories files may be read from (default: sys_get_temp_dir())
```

## Decisions

- Facade only (no HTTP, no MCP); the host streams the export and calls it chunk by chunk.
- Idempotency through one mapping table keyed by scope, kind, container and external id; forgettable after the import.
- Guests are a separate author kind in their own table; they are never users and never subjects of a voter.
- Order stays by id: channels are hidden and write-locked while importing; delta imports only without native messages.
- Read state through a per-conversation floor (no index change, no participant rows, correct for future members).
- One pass with placeholder roots for late or missing thread parents.
- Every send-side effect is switched off by one `ChatWriteOrigin::Import` flag, tested per effect.
- No Doctrine migration class (house rule); UPGRADING "To 2.21.0" carries the DDL from the spec.

## Order of work

1. Model, mapping, guests, policy port, facade (channels, guests, messages, replies, placeholders, reactions, pins),
   read floor, hidden state, voter rules, side-effect origin, seal, events — unit + integration + concurrency + worker
   tests.
2. Files (storage put, quota port, idempotent uuid, scan origin).
3. Rendering (web), client API fields, OpenAPI.
4. GDPR (`exportGuest`, `eraseGuest`, `import:forget`, purge), docs: USAGE (import chapter for hosts), CONFIGURATION,
   SECURITY, CONCURRENCY, UPGRADING (To 2.21.0 + DDL), CHANGELOG.
5. House audit, fixes, draft PR.
