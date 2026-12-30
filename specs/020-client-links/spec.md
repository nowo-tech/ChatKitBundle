# Feature specification: client API, links and composer (2.35.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.35.0, unreleased)
**Design**: client parity, agreed order row 2.35.0 (host team and client team, 2026-12-21): "Pinned links, preview while
writing, host's composer actions and menu entries". **Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#links-and-composer-235)

## Summary

Native clients (the desktop client, the browser extension) could read the links shared in a conversation (2.12) but not its
pinned links, could not ask for the host's link previews of a link the person is typing, and only knew the host's
composer actions by name (2.6), without the message menu entries. The client API now offers the pinned links (list, add,
change, remove) with the dock's rules, the host's link previews for up to 10 URLs, and the host's composer actions and
message menu entries with the host page each one opens.

Nothing here fetches a remote URL: pinned links are validated and stored as typed (`links`: "nothing is ever fetched from
a link"); the link previews come from the host's `ChatLinkPreviewProviderInterface`, which resolves the host's own
links for the viewer. Remote pages are only read by the link cards (unfurls) after a message is sent, through the
unfurl fetcher and its SSRF guard; no client API route reaches that fetcher.

## User scenarios

- **US-01 (P1)**: Ana opens the Acme channel in her desktop client and sees its pinned links (the stand-up meeting, the
  board), as the web shows them under the header.
- **US-02 (P1)**: Ana pins the sprint board from the desktop; Luis's web dock shows it at once (the dock's `links`
  signal). A double tap pins it once; the 21st link is refused (`too_many_links`), even when two devices add at once.
- **US-03 (P1)**: Ana renames a pinned link on the desktop while Luis removes it on the web: one of them wins cleanly
  (her change after the removal is `404`), nothing is half-written.
- **US-04 (P1)**: In a channel whose pinned links only its managers change (`links.channel_managers: admins`), Bea
  (a member) sees the links and `canManage: false`; her add is `403 links_forbidden`, as on the web.
- **US-05 (P2)**: While Ana types `https://beacon.test/projects/acme/issues/42` in the desktop composer, the client asks
  for its preview and shows "Acme · 42 · Issue · open" above the composer; for Bea, who cannot open Acme, the answer is
  empty.
- **US-06 (P2)**: The host offers "One-time secret" in the composer and "Report" in the message menu. With
  `client_api.host_entries` on, the desktop client lists them and opens the host page in the browser (or an embedded web
  view) with the conversation and message in the query; the host page checks the person again.
- **US-07 (P1)**: A token without `chat:write`, or a server with `client_api.writes` off, reads the pinned links with
  `canManage: false` and `me.features.pinnedLinkWrite: false`. With writes off every link write answers `404`; a token
  without `chat:write` gets `403 insufficient_scope`.
- **US-08 (P1)**: In her `personal` context Ana cannot read or change the pinned links of the Acme channel, nor list its
  host entries (`404`, audited).

## Functional requirements

- **FR-CLK-001 Flags**: `me.features`: `pinnedLinks` (`links.enabled`), `pinnedLinkWrite` (`pinnedLinks`, writes on,
  ChatKit's chat and idempotency services in use, the token holds `chat:write`), `linkPreviews` (the host aliased a
  `ChatLinkPreviewProviderInterface`), `hostEntries` (`client_api.host_entries` on and the host has a card type, composer
  action or menu slot provider). `me.limits`: `pinnedLinksMax` (`links.max_pinned`, runtime settings), `linkUrlMaxLength`
  (2048), `linkTitleMaxLength` (120), `linkPreviewsMax` (10), `linkPreviewUrlMaxLength` (500).
- **FR-CLK-002 Read pinned links**: `GET conversations/{uuid}/pinned-links` (`chat:read`, read budget): the
  conversation visible in the request's context (ChatClientVisibility; the audited `404` otherwise and while `links` is
  off). Answer `{links, canManage, max}` with the dock's `presentPinned()` rows, oldest first. `canManage` is the dock's
  rule (ChatVoter::SEND and ChatAccess::canManageLinks() with `links.channel_managers`) and `false` for a token that
  cannot write here (no `chat:write`, writes off).
- **FR-CLK-003 Write pinned links**: `POST conversations/{uuid}/pinned-links` `{url, title?}` (`201`), `PATCH
  conversations/{uuid}/pinned-links/{linkUuid}` `{url, title?}`, `DELETE …/{linkUuid}`. `chat:write`, writes on (`404`
  otherwise, before anything else), the person's action budget (shared with the dock) and the token's write budget, an
  `Idempotency-Key` (`400 idempotency_key_required` / `idempotency_key_invalid`) scoped to token, context, conversation
  and route (and the link for PATCH / DELETE); the request hash covers the body. The conversation visible in the context
  (audited `404`), then `403 links_forbidden` where the person may not manage the links, then the link of exactly this
  uuid in the conversation (audited `404`). The dock's ChatLinks validation and codes: `422 invalid_link_url`,
  `invalid_link_title`, `too_many_links`. Bodies: a JSON object of at most 16 KB (`400 invalid_json`), unknown fields
  `422 unsupported_field`, `url` a string (`422 invalid_link_url`), `title` a string or null (`422 invalid_link_title`).
  A replay writes nothing and answers the state now with `replayed: true` (an add: the link it created, or `link: null`
  when removed since). `422 idempotency_mismatch`. Answers `{link, links, canManage, max, replayed}` (DELETE without
  `link`). The dock's events (ChatLinkAddedEvent, ChatLinkUpdatedEvent, ChatLinkRemovedEvent) and `links` signal follow
  unchanged; plus one `ChatClientApiWriteEvent` per request (also after a replay): `pinned_link_add`, `pinned_link_edit`,
  `pinned_link_remove` (the conversation; never the URL or the title).
- **FR-CLK-004 Concurrency**: every keyed pinned link write runs in one unit of work whose first statement claims the
  key, then locks the conversation row (`PESSIMISTIC_WRITE`, as the dock's add since audit FZ-L2): an add counts again
  under the lock (the cap holds between every writer that adds, the dock included), an edit or a removal reads the link
  again under the lock (gone meanwhile: the audited `404`, nothing written). The same key twice writes once. Tested with
  concurrent writers (cap, double add, edit against removal).
- **FR-CLK-005 Link previews**: `GET link-previews?url=<u>&url=<u>…` (also `url[]=`), `chat:read`, read budget (the
  dock's `nowo_chat_read_<person>` budget, shared), behind `client_api.link_previews` (off by default, see Q9). One URL
  rule shared with the dock (`ChatLinkPreviewUrls::accepts()`): at most 500 bytes of valid UTF-8, `https?://` or a
  root-relative path (`/…`, not `//…` or `/\…`), no control characters; the others are left out silently, as the dock. Duplicates count once;
  more than 10 distinct URLs: `400 too_many_urls` (the dock cuts at 10 silently). Only the host's provider is asked,
  with the token's person; keys the provider did not ask for are dropped. Answer `{previews: {<url>: {title, subtitle,
  badge}}}` (an object, also when empty). `404` with the switch off or without a provider (NullLinkPreviewProvider). A
  provider that throws answers no previews (logged with its class name). ChatKit fetches nothing.
- **FR-CLK-006 Host entries**: `GET conversations/{uuid}/host-entries` (`chat:read`): `client_api.host_entries` on
  (`404` otherwise), the conversation visible in the context (audited `404`), the dock's slots budget (the reference
  limiter under the dock's key `nowo_chat_slots_<person>`, `429 rate_limited`). Answer `{composerActions, menuSlots}`
  from ChatCards::composerActions() / menuSlots() with the dock's scope (ChatComposerScope with `canSend` from
  ChatVoter::SEND, the request's context and the new `api: true`): composer actions only to someone who may write here
  and only with the writes offered to the token (as 2.6's `composerActions` of `GET conversations/{uuid}`); each entry
  has `path` (the host page, root-relative, with `conversation=<uuid>` set as the dock sets it). Menu slots with target
  `selection` are left out (the selection reaches the host page only inside the browser). The dock's limits (8 actions,
  8 slots), order, deduplication and slash rules.
- **FR-CLK-007 Composer scope**: `ChatComposerScope` gains `$api` (false on the web, true through the client API, as
  ChatCardScope::$api since 2.6); `ChatCards::composerScope()` takes it. The 2.6 `composerActions` of `GET
  conversations/{uuid}` passes `api: true` too. Backwards compatible (a new optional constructor argument).
- **FR-CLK-008**: no schema change, no new host interface; two new configuration options (`client_api.host_entries`,
  `client_api.link_previews`, default false). The dock's pinned link change and removal use the same locked path as the
  keyed writes (Q8); the link is read again with a locking read under the lock. Counts stay plain reads (a locking count
  deadlocks first adds in neighbouring empty index ranges on MySQL/MariaDB, audit ZOX-v-M1); known cap-only limit: with
  an inheritance-mapped user the cap may be passed by at most the number of concurrent writers (see CONCURRENCY.md). Stateless services (FrankenPHP worker mode, kernel reset false).

## Out of scope

- The Links panel's search and provider filter (`GET conversations/{uuid}/links` stays the 2.12 page).
- The sidebar's host sections, items and actions: `ChatSidebarSectionProviderInterface::sections()` receives only the
  viewer (no context, no API flag), so a client API route would list another tenant's sections. See Q6.
- Running a host entry on the server: the host's pages run in the browser with the web session.

## Open questions (built with the recommendation)

- **Q1 Host entries switch** (owner, the host application): menu slot providers were never asked through the client API, and both kinds
  of providers may have been written for the web (the person's open organization from the web session). Recommended: the
  new route behind `client_api.host_entries`, **off by default**, as `client_api.card_actions` in 2.30; the host turns it
  on after checking its providers with `ChatComposerScope::$api` / `$contextKey`. The 2.6 `composerActions` of `GET
  conversations/{uuid}` stay as they are (public since 2.6; labels only, the host page checks again).
- **Q2 How a client opens a host entry** (CLIENTS): the host pages are web pages of the host's origin. A composer action
  page reports the chosen card by dispatching `nowo-chat:insert-card` in the page; only the dock or an embedded web view
  that listens for it receives it. Recommended: the client opens `path` on the host's web origin (the origin of the
  conversation's `webUrl`) in an embedded web view that bridges `nowo-chat:insert-card` into its draft (the card is then
  sent with the 2.6 `cards` write field); a client without such a view hides composer actions and opens menu entries in
  the browser. ChatKit does not answer an absolute URL: it does not know the web origin when the API has another host.
- **Q3 Selection menu entries** (CLIENTS): `target: selection` slots receive the selected text inside the browser only
  (`nowo-chat:slot-payload`), never in a URL. Recommended: leave them out of the client API.
- **Q4 Previews and the context** (owner): `ChatLinkPreviewProviderInterface::previews()` receives the viewer only, not
  the request's context, so a preview of a link of another tenant the person may open is answered in any context (the
  2.4 message rows already do the same). It is the person's own access, never another person's. Recommended: keep
  (parity); a context-aware optional interface can follow if the host application wants previews scoped to the context.
- **Q5 Remote previews while writing** (owner): a client could want the link card (page title, image) of any URL while
  writing, as unfurls show after the send. That would be a new server-side fetch of URLs a person types before sending.
  Recommended: no; link cards stay a send-time feature through the unfurl fetcher and its SSRF guard.
- **Q6 Sidebar host sections and actions** (owner, the host application): deferred (see Out of scope). Recommended: a later release
  with a context-aware section provider interface (optional, the context and `api` flag), then a read-only client route.
- **Q7 Keys on pinned link writes** (CLIENTS): required, as every client write since 2.5 (a double tap adds one link; a
  retry after a lost answer never re-adds a link removed meanwhile on another device).
- **Q8 The dock's own pinned link writes** (owner): decided in this release (audit ZOX): the dock's PATCH / DELETE use the
  same locked path as the client API (the link read again under the conversation's lock; gone meanwhile: `404`).
- **Q9 Link previews switch** (owner, the host application; audit ZOX): the host's link preview provider was written for the dock,
  where it runs inside the web request; through the client API it runs in a stateless token request and gets only the
  person and the URLs. Recommended (built): `client_api.link_previews`, **off by default**, as `client_api.host_entries`;
  a provider that throws answers no previews instead of `500`. Alternative for later: an optional context-aware provider
  interface (`previewsIn($viewer, $urls, $contextKey, $api)`) that would let the route turn itself on.
- **Q10 PATCH without `title`** (CLIENTS): the dock's PATCH replaces both fields, so a `title` left out removes it.
  Recommended (built): keep the dock's behaviour and document it (send the current title to keep it).
