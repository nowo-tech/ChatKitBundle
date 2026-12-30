# Feature specification: host storage, attachment previews, Files and links tab, link unfurls (2.12.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.12.0, unreleased)
**Request**: the host application `docs/ops/BUNDLES-REQUESTS/2026-11-29-chatkit-previews-unfurls-files-tab.md` (spec 259 blocks B and
C), plus the client API `request_id` from the host's correlation provider. Follows the 2.7 attachments (spec 006) and the
roadmap decisions of 2026-11-18 (StorageKit by default, mandatory scan).
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md)

## Summary

0. Client API errors and `X-Request-Id` carry the host's correlation id when the host registers
   `Nowo\CorrelationContract\CorrelationIdProviderInterface`; ChatKit's own id (a valid client header or a random one)
   only without a provider.
1. Hosts may keep chat files in their own storage (`ChatAttachmentStorageInterface`); StorageKit stays the default
   adapter. The scan stays mandatory; signed per-reader downloads keep working.
2. Previews of clean files drawn by the host (`ChatAttachmentPreviewProviderInterface`), served from ChatKit's signed
   preview URL (checked like a download on every request) and framed in an `<iframe sandbox="">`; built-in image
   thumbnails without a provider.
3. A "Files and links" tab per conversation (files by kind, links), keyset paged, with the timeline's per-reader rules;
   client API parity.
4. Link unfurls: the host's fetcher (`ChatLinkUnfurlFetcherInterface`) answers Open Graph data through its outbound URL
   guard; ChatKit caches it per message and renders a safe card. ChatKit never fetches a URL.

## User scenarios

- **US-01 (P1)**: the host application stores chat files in its Files module (per-organization buckets) without StorageKit; a member
  downloads a file through a URL signed for them; a guest who lost access gets the uniform 404.
- **US-02 (P1)**: a PDF sent to a channel shows its first page in the message, drawn by the host application in a sandboxed frame; a
  screenshot shows inline with a lightbox; a file still being scanned shows no preview.
- **US-03 (P1)**: a member opens *Files and links*, filters images, scrolls back page by page; a deleted message's file
  is not listed.
- **US-04 (P2)**: a link to an external article shows its title, description and proxied image; the author removes the
  preview from the message.
- **US-05 (P2)**: a native client quotes `request_id` from an error; the host finds the request in its logs by the same
  correlation id.

## Functional requirements

### 0. Correlation id

- **FR-CORR-001**: `ChatClientRequestId` asks the host's `CorrelationIdProviderInterface` (service id = the interface,
  `NULL_ON_INVALID_REFERENCE`) on every client API answer: its current id is the `X-Request-Id` header and the error
  body's `request_id`. A provider that has no id or throws falls back to ChatKit's own id. Without a provider: 2.11's
  behaviour (a valid incoming header kept, else 32 random hex characters). Kept in the request attributes only.

### 1. Storage port

- **FR-STORE-001**: `Contract\ChatAttachmentStorageInterface` (`put`, `open`, `deliver`, `delete`, `exists`) with
  `Model\ChatAttachmentPut`, `ChatStoredFile` (key 1–36 of `[A-Za-z0-9._-]`, size, SHA-256), `ChatStoredFileRef`,
  `ChatFileDeliveryRequest`. Config `attachments.storage` (service id; null: the StorageKit adapter
  `Attachment\StorageKitChatAttachmentStorage`, which needs StorageKit ^2.2 as in 2.7).
- **FR-STORE-002**: with a host storage, StorageKit is not required and ChatKit's StorageKit file context is not
  registered. The bytes move before any lock (rule 9); a failed row write deletes the stored copy; the scan reads through
  `open()`; downloads go through `deliver()` after the same checks as 2.7; it answers a `Model\ChatFileDelivery` (redirect,
  stream or partial; no HTTP type in the port, REQ-ARCH-001 rule 3) and ChatKit builds the answer with the allow-listed
  `Content-Type`, `nosniff`,
  `Cache-Control: private, no-store`, the sandbox CSP and the `Content-Disposition` on the answer.
- **FR-STORE-003**: the scope resolver's target (`ChatStorageTarget`) is passed to `put()` (per-tenant buckets).

### 2. Previews

- **FR-PREV-001**: `Contract\ChatAttachmentPreviewProviderInterface::previews()` (batched, clean files the reader may
  see) and `render()` (answers `Model\ChatPreviewDocument`: an HTML page with an optional own policy, or an image);
  `Model\ChatAttachmentPreview` (`frame` | `image`, width, height),
  `ChatAttachmentPreviewSubject`. Config `attachments.previews.provider`, `builtin_images` (default true),
  `url_ttl_seconds` (default 120).
- **FR-PREV-002**: preview URL = the existing file routes with variant `preview` (`nowo_chat_file`,
  `nowo_chat_api_v1_file`), signed for reader + attachment + variant (+ token + context on the client API). Each request:
  signature and expiry, live access (`visible()`), clean state, download budget; then `render()`. The answer gets
  `Content-Security-Policy: default-src 'none'; img-src data: blob:; style-src 'unsafe-inline'; font-src data:; frame-ancestors 'self'; sandbox`,
  `nosniff`, `Cache-Control: private, no-store`, `Referrer-Policy: no-referrer`, `Cross-Origin-Resource-Policy: same-origin`,
  `Content-Disposition: inline`. Any failure is the uniform 404.
- **FR-PREV-003**: web `GET <prefix>/api/attachments/previews?uuids=` (`nowo_chat_api_attachment_previews`, read budget,
  at most 50 uuids) answers `{previews: {uuid: {mode, url, width, height, expiresAt}}}` for files the reader may see;
  others are left out. Built-in image previews (`builtin_images`) use the signed `original` URL in `image` mode.
- **FR-PREV-004**: the dock draws `frame` previews as `<iframe sandbox="" referrerpolicy="no-referrer" loading="lazy">`
  and `image` previews as `<img loading="lazy" decoding="async" alt="<name>">` opening a lightbox (`<dialog>`); never for
  drafts or non-clean files.
- **FR-PREV-005**: client API attachments carry `urls.preview` (+ `preview: {mode, width, height}`) when a preview
  exists, signed for the token and context.

### 3. Files and links tab

- **FR-FILES-001**: `Contract\ChatSharedFilesInterface::sharedFiles()` → `Model\ChatSharedFilesPage`; clean, attached,
  not deleted files of messages that are not deleted, in a conversation the reader may read now; optional kind; keyset
  cursor (`v1.<messageId>.<position>`, base64url) newest message first.
- **FR-FILES-002**: web `GET <prefix>/api/conversations/{uuid}/files?kind=&cursor=` (`nowo_chat_api_files`) and client
  API `GET /chat/v1/conversations/{uuid}/files` (`nowo_chat_api_v1_files`) and `GET /chat/v1/conversations/{uuid}/links`
  (`nowo_chat_api_v1_links`, the links shared in messages, keyset `before`). Unknown or unreadable conversation: 404.
  Config `attachments.files_tab` (default true); the links half needs `links.enabled`.
- **FR-FILES-003**: links listed are the http(s) links written in messages the reader may read (deleted messages left
  out); `#references` are not links and never appear, so nothing the reader may not open is listed.

### 4. Unfurls

- **FR-UNF-001**: `Contract\ChatLinkUnfurlFetcherInterface::fetch(ChatLinkUnfurlRequest): ?ChatLinkUnfurl`. Config
  `unfurls.enabled` (default false), `unfurls.fetcher` (required when enabled), `unfurls.max_per_message` (default 3).
  Needs symfony/messenger.
- **FR-UNF-002**: after a send or an edit commits, a Messenger message asks the fetcher for the first
  `max_per_message` external links of the message that have no cached card; answers are cached per message and URL
  (table `nowo_chat_message_unfurl`); then `message_updated` tells open clients. ChatKit never fetches URLs.
- **FR-UNF-003**: safe rendering: title / description / site name stored as plain text (control characters removed,
  cut to 200 / 300 / 80), the link only http(s), the image only a root-relative host URL (else dropped); clients render
  with `textContent`, `rel="noopener noreferrer nofollow"`, `referrerpolicy="no-referrer"`.
- **FR-UNF-004**: web `GET <prefix>/api/conversations/{uuid}/unfurls?messages=<uuid,…>` (`nowo_chat_api_unfurls`, at most
  50 messages) and client API `GET /chat/v1/conversations/{uuid}/unfurls` (`nowo_chat_api_v1_unfurls`); *Remove preview*:
  web `DELETE <prefix>/api/conversations/{uuid}/messages/{messageUuid}/unfurls` (`nowo_chat_api_unfurls_remove`, the
  author only, CSRF) and client API `DELETE /chat/v1/conversations/{uuid}/messages/{messageUuid}/unfurls`
  (`nowo_chat_api_v1_unfurls_remove`, writes on). Idempotent.

## Non-functional

- Tenant / context isolation as in 2.7 (client API context checked on every route); REQ-UI-002 deny by default with one
  uniform 404; REQ-RUNTIME-003 (409 + `Retry-After` CONFLICT_001 / 002 on lock conflicts, the host manager never
  cleared, reset or closed); FrankenPHP worker mode (no per-request state in services); UiKit components; 7 locales;
  Modern Web Guidance for the dock (sandboxed iframes, `loading="lazy"`, `<dialog>` lightbox).
- Query budget (the host application SC-003): previews and unfurls are batched per message list (one provider call, one query).
