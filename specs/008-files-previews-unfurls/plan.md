# Plan: host storage, attachment previews, Files and links tab, link unfurls (2.12.0)

**Spec**: [`spec.md`](spec.md) · **Tasks**: [`tasks.md`](tasks.md)

## Design

- **Storage port.** `ChatAttachments`, `ChatAttachmentScan`, `ChatAttachmentObjects` and `ChatAttachmentDownloads` talk
  to `ChatAttachmentStorageInterface` only. `StorageKitChatAttachmentStorage` wraps StorageKit's uploader, references,
  reader, delivery and remover exactly as 2.7 did (a copy whose row is not written is expired, never removed from the
  bucket inline). The attachment uuid is chosen before `put()` (UUID v7) so a storage can key the bytes by it. With a
  host storage the extension registers neither the adapter nor ChatKit's StorageKit file context, and wires the scope
  resolver into `ChatAttachments` (its target goes to `put()`).
- **Hardening.** `ChatAttachmentDownloads::harden()` sets `private, no-store`, `nosniff`, the CSP, `no-referrer` and
  ChatKit's `Content-Disposition` on any storage or provider answer (redirects keep no body headers).
- **Previews.** `ChatAttachmentPreviews` batches visibility (one query for the rows joined with their messages, one
  access check per conversation), asks the provider once, signs `preview` URLs (`ChatAttachmentSigner`, variant
  `preview`) and built-in image URLs (variant `original`). The `preview` variant of the existing file routes is routed to
  `respond()` (same signature / access / clean / budget checks as downloads) and the provider renders with a lazy
  opener over the storage; the stream is closed in a `finally`.
- **Files tab.** `ChatSharedFiles` over `ChatAttachmentRepository::sharedPage()` (keyset `message_id DESC, position ASC`).
  Links reuse the link index (`ChatLinks::shared()`). Client API routes live in `ChatClientFilesController` (same guard,
  visibility and uniform 404).
- **Unfurls.** `ChatLinkUnfurls` listens to sent / edited / deleted events, queues `UnfurlChatMessageLinks`, and in the
  handler calls the host's fetcher outside any transaction; `ChatUnfurlText` sanitizes; rows written by DBAL in a
  savepoint (a key another worker took is not an error). Removal writes `removed` markers first, then flips existing
  cards, so a racing worker can never re-add one.
- **Dock.** `previews.ts` (batcher, sandboxed frame, lazy image, `<dialog closedby="any">` lightbox with click-outside
  fallback), `unfurls.ts` (batcher, text-only cards, http(s) links, host images only), `files-panel.ts` (kind filter,
  links, keyset paging).

## Concurrency (REQ-RUNTIME-003)

No new lock. Storage, provider and fetcher calls run outside ChatKit's transactions. Unfurl writes are single
statements (savepoint inside an open transaction); removal is idempotent and race-safe by ordering. Lock conflicts on
existing units keep answering 409 + `Retry-After` (CONFLICT_001 / 002); the host EntityManager is never touched.
