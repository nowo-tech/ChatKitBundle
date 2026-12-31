# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model and mitigations](#threat-model-and-mitigations)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Logging](#logging)
- [Dependencies](#dependencies)
- [Permissions and exposure](#permissions-and-exposure)
- [Host responsibilities (residual risks)](#host-responsibilities-residual-risks)
- [AI security audit](#ai-security-audit)
  - [Look-alike channel keys (house rule LQ)](#look-alike-channel-keys-house-rule-lq)
  - [Motion batch (Appendix HW, 2026-11-07)](#motion-batch-appendix-hw-2026-11-07)
  - [1.21 host options (Appendix GZ, 2026-11-06)](#121-host-options-appendix-gz-2026-11-06)
- [Reporting a vulnerability](#reporting-a-vulnerability)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)

## Scope

This document is the security analysis of **ChatKitBundle** (`nowo-tech/chat-kit-bundle`): what it accepts, what can go
wrong and how the bundle prevents it, plus what the host application must do. The short reporting policy lives in
[`.github/SECURITY.md`](../.github/SECURITY.md).

**Covered:** the bundle's PHP code (controllers, voter, services, Doctrine entities and repositories, realtime, Web
Push and digest dispatch, link previews, GDPR helpers, purge command, DI defaults), its Twig views, the TypeScript dock
and the Flex recipe. **Not covered:** the host's users, authentication, firewall, Mercure hub, Messenger transports,
mailer and push stack, and the host's implementations of the contracts (they decide who exists and who may talk to
whom).

## Attack surface

| Input | Where | Who |
| --- | --- | --- |
| JSON API `/chat/api/*` (GET + POST / PATCH / DELETE) | `ChatApiController` | Signed-in users only (401 otherwise) |
| 2.4 client API `<prefix>/chat/v1/*` (Bearer; GET + `POST …/read`) | `ChatClientApiController`, `ChatClientApiGuard` | Off without `client_api.principal_resolver`. Every request is checked in this order: per-IP budget, the host's token resolver, reachability, per-token and per-person budgets, scope `chat:read`, then the context checked by the host's policy. No session, cookie or CSRF (the Bearer token is no ambient credential). Same access rules as the web UI (`ChatVoter::decide()`). Unknown, foreign and out-of-context uuids answer 404. Bodies are tokens, never HTML; references are filtered per reader (neutral placeholder); link previews are per reader. Refusals dispatch `ChatClientApiDeniedEvent` (ids only). |
| 2.5 client API writes `POST …/messages`, `POST …/thread`, `PUT`/`DELETE …/reactions/{emoji}`, `PATCH`/`DELETE …/messages/{messageUuid}` | `ChatClientApiController`, `ChatClientApiGuard`, `ChatService` | Off unless `client_api.writes: true` (404). Same guard as the reads, plus scope `chat:read` **and** `chat:write` (granted only by the host's resolver), a per-token write budget and the person's action (and send) budgets shared with the dock. The conversation is found through the context policy (404 otherwise), then the web UI's voter decides (`SEND`, `THREAD`, `REACT`, `EDIT`, `DELETE`; 403 `read_only` / `edit_forbidden` / `delete_forbidden`). Writes go through `ChatService` (mentions, references and link cards validated for the author, as in the dock). Body: `text` only, any other field refused (no silent drop). `Idempotency-Key` required, scoped to the token and conversation (hash), 24 h. `ChatClientApiWriteEvent` (ids only, never the text or the token; dispatched again on replays with `replayed: true`; listeners must not throw). Scopes are checked before the write, action and send budgets (ZCG-L2); the emoji must be accepted UTF-8 before it is hashed (ZCG-L1). Answers are tokens, never HTML. |
| 2.4.1 client API logout `POST <prefix>/chat/v1/logout` | `ChatClientApiController::logout()`, `ChatClientApiGuard::logout()` | POST only. Per-IP budget, Bearer token, the host's resolver, a per-token logout budget on its own key (ZCB-L1), then the host's optional `ChatClientTokenRevokerInterface` revokes the presented token only. `204` without body for every token (valid, revoked, expired, unknown): no oracle; `401` only without a usable Bearer token (absent, blank, > 4096 bytes). No scope/context/reachability check (a token may always be given up). A revoker failure propagates (never a false success). `ChatClientLoggedOutEvent` (token id, user public id, `revoked`, IP prefix) after the revocation; never the token. Without a revoker: client-side sign-out only (`me.features.serverLogout: false`). |
| 2.16 card actions `GET …/cards/{type}/{id}/actions/{action}/options`, `POST …/cards/{type}/{id}/actions/{action}` | `ChatCardActionsController`, `ChatCardActions`, host `ChatCardActionHandlerInterface` | Signed-in members only; off without a handler for the type (404). POST: `X-CSRF-TOKEN` (`nowo_chat`), the action rate limit and a required `Idempotency-Key` (a double submit runs once). Deny by default: the conversation must be readable (404 as unknown), the message must belong to it (byte-exact uuids) and hold the card, the card rendered **for this person** must offer the action with that kind, and the host's `isAllowed()` must say yes (throws = no). A `select` value is checked again against the host's current options. Body `{}` or `{value}` only (≤ 1 KB). Errors carry codes, never host messages; handler failures are logged by class name. |
| 2.16 bot cards (`ChatBotCardsInterface`) | PHP only (no route) | Host code. Messages have no author (`kind: card`) and a stored bot snapshot; nobody can edit, delete or impersonate them, and the bot's card types are refused to people (`card_not_allowed`). Thread roots and updated messages must be in the given conversation (byte-exact); updates run under the conversation lock with an optional revision check (`card_conflict`). |
| Full-page chat `/chat/`, `/chat/{uuid}` (GET + form POST) | `ChatPageController`, `ChatPageMessageType` | Signed-in users only (403 otherwise) |
| Message bodies (Markdown, ≤ 4000 characters), reactions, support context (path + label) | API / page | Conversation members |
| Host-written refusal text (`ChatChannelOpeningEvent::deny()`) | `/chat/api/channel` → the asking user's dock, as text | Deployer's code |
| Link-preview URLs (`url[]`, ≤ 10 per request) | `/chat/api/link-previews` → host `ChatLinkPreviewProviderInterface` | Signed-in users |
| Realtime: private Mercure topic, subscriber JWT | `MercureChatRealtime`, `/chat/api/realtime` | The user's own topic only |
| Messenger messages `DeliverChatPushMessage`, `SendChatDigestMessage` (ids only) | Push / Digest dispatchers | Async workers |
| Configuration (`nowo_chat_kit`), Flex recipe | DI extension | Deployer |
| CLI `nowo:chat:purge` | `ChatPurgeCommand` | Operator |
| 2.51 kept content (`ChatHeldContentInterface`) | PHP only: no route, client API or agent tool; no access check | Host code |
| 1.37 message search: `q`, `conversation`, `from`, `after`, `before`, `link`, `cursor` (≤ 200 characters of text, rate limited) | `ChatSearchController` (`/chat/search`, `/chat/api/search`), `ChatMessageSearchProvider` (SearchKit) | Signed-in users; rows filtered in SQL to what each may read, re-checked per row; forbidden and unknown values answer the same; plain-text excerpts (escaped on the page, text in JSON and the palette) |
| CLI `nowo:chat:search-index` (DDL) | `ChatSearchIndexCommand` | Operator |
| Browser storage (`nowo-chat*` keys), BroadcastChannel | TypeScript dock | Same browser, same origin |

## Threat model and mitigations

| Threat | Mitigation |
| --- | --- |
| **Unauthenticated access** | Every API and page action requires a signed-in `ChatUserInterface` user the policy says is reachable (401 / 403). No access policy or directory ships: the container fails closed until the application provides them. |
| **Authorization / IDOR** | Conversations and messages are looked up by UUID, messages scoped to their conversation, then checked with `ChatVoter` (VIEW, SEND, MODERATE, RESOLVE, EDIT, DELETE, REACT). Unknown or foreign → **404**, never 403 (no existence oracle). |
| **Stale access after revocation** | `ChatAccess::canView()` is the single read rule for the voter, both conversation lists and the email digest — participant rows left behind by a channel the user left or a lost agent role grant nothing. Access answers are memoized on the request object only (no cross-request cache, also in FrankenPHP workers). Realtime recipient lists are cached ≤ 30 s; `ChatRecipients::forget()` drops them at once. |
| **CSRF** | API mutations require the `X-CSRF-TOKEN` header (token id `nowo_chat`); the page form uses Symfony Form CSRF (`nowo_chat_page`) and is re-checked with `isCsrfTokenValid()`, so it fails closed even when the application disables form CSRF. When the server refuses the dock's token (403 `invalid_csrf`, the session lost the token, for example after a new sign-in), the dock fetches the session's current token once (`GET /api/csrf`) and sends the write again (since 1.26); only when that fails does it stop its heartbeat, send no later dock write (heartbeat, messages, read cursor, typing) and ask for a reload (1.22.1). The chat page and preferences forms keep their own requests (Appendix IG, Pass (good) / Info). Keep `nowo_chat` a session token: see [Host responsibilities](#host-responsibilities-residual-risks). |
| **XSS** | `ChatMarkdownRenderer` escapes everything first (`ENT_QUOTES`), then adds a closed set of tags; autolinks are http(s) only with `rel="noopener noreferrer nofollow ugc"`; C0 / DEL control, private-use and bidi characters are stripped from every message. The dock fills text with `textContent`; only the server-rendered message HTML is inserted as HTML (`innerHTML` / `|raw`). `bodyHtml` must only ever come from the renderer. |
| **Context-menu hijack (1.33, UiKit 2.54)** | The message menu and its context menu are a view of what the server allows: each item's endpoint re-checks (send, edit, delete, pin; the new `POST …/messages/{messageUuid}/link` needs the CSRF header, a same-origin request (`Sec-Fetch-Site: same-origin` when sent, else an `Origin` of this host when sent, else `403 cross_origin`) and the VIEW voter, and answers a root-relative path, never a URL built from `Host`). Message bodies never carry UiKit's `data-nowo-ui-context-menu*` / `data-nowo-ui-card` attributes: `ChatMarkdownRenderer::stripAttributes()` (tags read like the HTML tokenizer: `/`, quotes and whitespace as separators; then, failing closed, any occurrence of the two names left anywhere, including comments, declarations and raw-text elements the reader does not model, is renamed `data-removed-…`) removes them from the render and from every message the presenter returns (stored or application HTML, reference cards, bot lines) and the dock strips them again in the browser, so a message cannot make a right-click open another element's kebab items. UiKit's runtime builds its items with `textContent` and only forwards clicks to the kebab. |
| **Phishing of agents** | The support "Reported from" context comes from the reporter's browser: only root-relative paths of the application are kept (no absolute, `//host` or `/\host` URLs), control / bidi characters are removed from the label. |
| **Injection** | Doctrine query builder / parameters only; no raw SQL with user input; no shell, no `eval`, no `unserialize`. JSON bodies are decoded with depth 16 and `JSON_THROW_ON_ERROR`, capped at 32 KB. |
| **Links (1.19)** | Pinned links and link cards accept absolute `https:` URLs only (`http:` with `links.allow_http`), without user information, whitespace or control characters; normalised and percent-encoded server-side; titles ≤ 120 characters; rendered escaped with `target="_blank" rel="noopener noreferrer nofollow ugc"`. Members only (404 otherwise); changes need write access plus `ChatAccess::canManageLinks()`; `linkUuid` is scoped to its conversation. Known limits, by design: **title spoofing** (audit FZ-I1) — a free-text title may read "Microsoft Teams" on any host; the provider icon and label come from the hostname only, and the card meta line, the Links panel and the chip tooltip (the URL) always show the real host. **Internal hosts** (FZ-I2) — `localhost`, loopback and private (RFC 1918) addresses are accepted as clickable links, since nothing is ever fetched server-side; a host that wants a deny-list can enforce it in its own API layer. **Panel search** (FZ-I6) — `LOWER(url) LIKE '%…%'` is not index-assisted; it is scoped to one conversation's links, capped at 80 characters, bound and rate limited. |
| **SSRF** | The bundle makes no outbound HTTP call. Link-preview URLs go to the host provider, which must resolve its **own routes only** (no remote fetch) and check them for the viewer. |
| **Information leaks** | Error responses carry stable codes, never exception text. Every JSON response (errors included) is `Cache-Control: no-store, private`. Web Push bodies carry a generic "New message" unless `push_preview: true`. Deleted messages blank body and HTML. |
| **Realtime eavesdropping** | Mercure updates are `private`, on per-user topics; the subscriber JWT is limited to the caller's topic, subscribe-only, 15 minutes. |
| **Abuse / DoS** | Sliding-window rate limits per user: send, actions, typing, reads, buzz (per conversation and per minute); 4000-character bodies; edit / delete window 15 minutes; paging limits on every list; purge in bounded batches. |
| **Tampered async messages** | Messenger messages carry ids only; handlers are registered with `sign: true` and re-check reachability, settings, mute, read state and open tabs at delivery. |
| **Shared devices** | Chat browser storage is cleared on logout links / forms and when the API answers 401 or is redirected (a firewall sending the expired session to its login page). |
| **Secrets in typed cards (2.6, spec 259)** | A card is stored as `#[…](type:id)`: neutral title, opaque host id, never a value, key, vault title or link. The secret value never reaches ChatKit: the create / reveal dialogs are host pages, the *Save to vault* selection is handed to the dialog in the browser (`nowo-chat:slot-payload`, never a URL or a request), and the before-send detector runs in the browser. For `isSecret()` cards the title is never in `body`, `body_html` (an empty slot), `search_text` (`#…`), edit history, export, the hub (`full` and `ids`), push, digest, conversation previews or `lastMessage.preview` ("🔑 Shared a secret"), or events (`ChatCardSharedEvent` carries ids). In the browser, *Reply*, *Quote*, *Copy text*, the list preview, the pins bar and the screen-reader announcement read a secret card as the generic line, never its title or facts (audit ZCI-M2, ZCI-L2). Tested by SC-001 (`ChatCardsApiTest`: no table, push payload or hub payload holds a card title or a host sentinel). **2.29:** a secret type may replace the generic line with its own (`ChatCardPreviewLineInterface`). The method gets the language only, never a card id, reader or conversation; the line is cut to 80 characters of plain text without control or bidi characters, is never read as Markdown, is escaped in `data-card-line`, and falls back to "🔑 Shared a secret" (never to the title) when it is empty or throws (`ChatCardPreviewLineTest`). |
| **Card sharing and rendering (2.6)** | `canShare()` is asked per card on send, outside any lock; one refusal refuses the whole message (`card_not_allowed`), so an unshareable card never becomes plain text with its id. Cards are rendered per reader and per request (scope: person, conversation, context, API flag), memoised for the request only; ids the provider did not answer, answers that are not `ChatCard`s, and provider exceptions all mean "hidden" / "deny" (logged with the provider class only). Edits keep the cards as sent; forwards of messages with cards are refused. Card texts are clipped plain text without control or bidi characters, escaped in HTML; action URLs are same-origin paths only (`//host`, schemes and backslashes are refused at construction). |
| **Host slots (2.6)** | Composer action, menu slot and card dialog URLs are same-origin paths; the dock adds only `conversation`, `message` and `card=type:id` (references, never values). The slot routes (`GET …/slots`, `GET …/cards/{type}/{id}`) need VIEW on the conversation (404 otherwise) and are rate limited at the reference search rate (the slots route in its own bucket); the card route answers 404 for anything the caller may not see. Composer actions are offered only to someone who may write. The insert-card event is accepted only for a composer whose action opened the dialog, while that dialog is open, for a known card type and a well-formed id; the server checks `canShare()` again on send, with the scope the author writes from (the client API flag and context). A menu slot's selection is handed to its own dialog only, never after that dialog closed. |
| **Attachments: quarantine (2.7, spec 259)** | A file is a draft only its uploader sees until the host's scanner says clean; there is no fail-open path (an exception or `Retry` is retried with a backoff, then `failed`; `Unscannable` is blocked unless `scan.unscannable: allow`). Only clean drafts can be sent, checked under the conversation's lock. Verdicts are compare-and-set on a per-lease token. StorageKit's own download route answers 404 for every chat file (`readable()` returns `[]`), and its HTTP upload route refuses the chat context (the context carries StorageKit's `SquareImageContextInterface` marker, audit ZCO-L1), so only ChatKit writes and serves chat files. Tested by SC-002 (`ChatAttachmentsApiTest`, the client API test and the race tests). |
| **Attachments: downloads (2.7)** | URLs are signed per reader (HMAC-SHA256 with a key derived from `kernel.secret` by HKDF, info `nowo_chat_kit.files`; `hash_equals`), expire after 5 minutes and, on the web, need the reader's session (`download.bind_session`, Q-259-5 A; with `false` they become bearer links for their lifetime that carry the reader's public id in `v=` and reach access logs — audit ZCO-L3, keep `true` unless a non-session client needs it); client API URLs bind the token id and the context and the request carries the Bearer token too. Every request re-checks reachability, membership (VIEW), the message (not deleted), the clean state and the download budget; every refusal is the same empty 404 with `no-store`. StorageKit serves the bytes in the chat context with `nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cross-Origin-Resource-Policy: same-origin`, `no-referrer` and `Content-Disposition: attachment` (audio and video may play inline); a redirect profile answers a 302 to a bucket URL pre-signed for 60 seconds. File names are text everywhere (never a path or a URL part). |
| **Attachments: uploads (2.7)** | The server decides the type: ext-fileinfo magic **and** the extension's allow-list must agree (`415 type_mismatch`), the stored type comes from the allow-list, code and `.html` sources are stored as `text/plain`, SVG / HTML pages / executables are in no default group, office files are recognised by their first ZIP / OLE header and never decompressed, an upload with `Content-Encoding` is refused. Names are NFC, without control, format (bidi, zero-width) or separator characters, at most 255 bytes. Uploads are rate limited per person (count per minute and KiB per hour; StorageKit does not limit its generic ports), capped by size, per message and per person (drafts). The bytes travel before any lock; a failed unit expires the stored copy. |
| **Attachments: who may attach (2.7, FR-010)** | Optional host port `ChatAttachmentPolicyInterface` (`attachments.policy`): when set, attaching is denied unless it allows, asked on every upload and again on every send carrying files (a permission withdrawn in between refuses the send), with the person, the conversation and the client API context; a failing port denies (logged with its class only); the refusal is the same `403 attachments_not_allowed` everywhere. Without it, whoever may write may attach. Moderation is `block()` only (no per-file removal by moderators, owner decision 2026-11-26). API downloads always need the Bearer token besides the signature (owner decision 2026-11-26): a leaked API URL alone is useless. |
| **Secret hand-off (2.7, D-20261126-11)** | The one deliberate exception to "a host dialog never receives the draft" (2.6): when the person chooses *Send as a secret*, the dock dispatches `nowo-chat:secret-handoff` with `{text, conversation, kind}` **in the browser** — never to the server, a URL, logs or analytics — then clears the draft and purges its stored copy, and sends nothing. It needs two host opt-ins checked at that moment: `web_ui.dock.secret_handoff: true` and a listener that answers `nowo-chat:secret-handoff-probe`. Any script on the page could listen to the event; the host page is trusted (the same trust as its dialog that receives the secret). Without the opt-ins the dock behaves as in 2.6. |
| **Channel discovery and join (2.21, spec 010)** | *Explore channels* lists public, unarchived channels of the person's scopes (in the token's context) and the channels they are a member of; a private channel is never listed to a non-member, moderators included. Joining answers the same `404 not_found` for private, archived, unknown, out-of-scope and look-alike keys (never `403`), so channels cannot be probed; on the client API each such 404 is audited (`ChatClientApiDeniedEvent`). The search folds look-alike spellings (case, accents, separators, homoglyphs), so a name spelt with a Cyrillic letter cannot hide from a search for its Latin form. Joins spend the action budget (web) or the per-token write budget (client API). **No host veto on a self-join (audit ZMH-I2):** anyone whose `scopesOf()` holds the channel's scope and who is reachable (`isReachable()`) may join a public channel; there is no per-channel host decision. Keep a channel private (or narrow `scopesOf()`) to control who enters. A replayed join answers the membership now (`409 not_member` after a leave). `membersCount` examines at most 1000 candidates per channel (ZMH-L1). A discovery source's cursor is client-supplied: hosts validate it and never read a scope, user or tenant from it (ZMH-I1). |
| **Private channels and imported direct conversations (2.47)** | A moderator who is not a member of a private channel may not add members (themselves included) or make it public; an imported direct conversation (`kind = imported_direct`) is private and locked (its members may only leave), unknown (404) to everyone else, never an import target, never re-staffed by a re-import; hide, unhide and discard go through the host port only, a discard turns its import mapping into a tombstone and cannot be undone. Only person rules count on an imported direct conversation (a group rule grants nothing), and its `name_key` is `-direct-<uuid>`, so a name clash never reveals one (residual: a channel imported from a direct conversation before 2.47 keeps holding its name until the host marks it with `markImportedDirect()`). By design, a moderator who is not a member of a regular private channel still sees its name, description and members (not its messages). |
| **Explorable scopes and the public rule (2.22, spec 010)** | Hosts narrow where public channels are found and joined (`ChatChannelExplorePolicyInterface::explorableScopesOf()`, intersected with `scopesOf()`) without touching membership, and decide where a channel may be public (`ChatChannelVisibilityPolicyInterface::allowsPublic()`, asked on create, on *make public* — again under the channel row lock — and on import with no actor). A public channel outside the explorable scopes is the same `404 not_found` as an unknown one for join and look-up (not even its name leaks to a non-member; audited with `ChatClientApiDeniedEvent` on the client API only, like an unknown one); `visibility_forbidden` is audited with `ChatChannelDeniedEvent`, also when the rule changes before the channel lock. **A failing port denies** (ZMI-L1): an exception from `explorableScopesOf()` means no explorable scope, from `allowsPublic()` means private only; the policy and exception classes are logged, never the message. Unarchiving a public channel where the person may no longer make it public brings it back private (ZMI-I4). **Decorators** of the `channels.policy` service must implement and forward both optional interfaces, or the gates fall back to the 2.21 behaviour (ZMI-I5). Residual existence signals (ZMI-I3, pre-existing, scope members only): a look-alike name of a channel the person cannot see answers `409 name_taken` without `similarTo`; the host-only `ChatChannelsInterface::channelsOf($scope)` has no viewer and ignores explorable scopes — never expose it to a person-facing tool (use `explore()`). Existing public channels are not made private automatically: run your own clean-up or rely on the import. Without the interfaces the 2.21 behaviour holds (no host veto on a self-join). |
| **Finding people and opening a direct (2.28, spec 013)** | `GET contacts` lists only people the caller may write to now (`ChatAccess::canOpenDirect()`); in a context only those the host's `ChatContextDirectoryInterface` answers, and an existing conversation never adds a row. Without that port both routes answer 404 in a context (fail closed), and a host without a context policy offers neither until it sets `client_api.contacts: true`: an upgrade gives no existing token a new power. `POST direct` checks access and, for a new pair, `canOpenDirectInContext()` **before** anything is written, on a replay too. A malformed or unknown id, oneself, a refused person, a person outside the context and a look-alike id (byte-for-byte check) answer one audited `404 not_found`, without a trace. `GET contacts` answers an e-mail only on rows whose names cannot be told apart; one person listed twice is one row. A second account given the name of somebody else therefore shows both addresses to whoever may write to both. `POST direct` answers no e-mail for a conversation it creates or finds empty: `subtitle` is empty until the first message, on every client API route. From then on it is the other person's e-mail, as since 2.4. The candidates read per request are bounded (101) and searches have their own budget per person (60 a minute), besides the per-IP and per-token ones. Opening publishes nothing; the empty conversation is left out of both people's lists, and no contact row names it. Accepted residuals: the `200` of `POST direct` tells its caller that the pair's conversation existed (an audited write towards that person), and nothing removes empty conversations (one per pair at most). |
| **Card actions and read markers through the client API (2.30, spec 015)** | One authorisation path with the dock: the conversation through `ChatClientVisibility` (`ChatVoter::VIEW` for the token's person, then the host's context policy), the message matched byte for byte in it, then the dock's own services (`ChatCardActions`, `ChatMessageActions`, `ChatThreads`) and voter (`MARK_UNREAD`). Unknown, foreign and out-of-context ids are one audited `404`, and so is a card the reader may not see: it answers exactly like a card the message does not hold (client API and web dock), so a guessed `type`/`id` tells nothing; `403` is kept for a visible card that does not offer the action or that the host refuses. Card actions are off until `client_api.card_actions: true` (handlers written for the web may rely on the session), need `client_api.writes` and `chat:write`, and the host's handler gets the dock's scope plus the request's context and `api: true` (`contextKey` is `null` without a context policy and a token not bound to one: a tenant-scoped handler must refuse then, never fall back to a session's organization); until a token may act, no card it reads lists a `post` / `select` action. The `Idempotency-Key` is stored with the client prefix, scoped to the token and the conversation (the dock refuses that prefix). A refusal (`403` / `422`) carries the card as the caller may see it now, never more than the message body shows them; a `404` carries nothing. Accepted, as on the web: an action is offered in a channel the person may read but not write when the host's handler allows it. |
| **Search through the client API (2.31, spec 016)** | `GET search/messages` runs the web's message search itself (`ChatMessageSearch`: the permission filter in SQL, retention window, kinds, deleted rows, the per-row `ChatAccess::canView()` check and the text the viewer sees, so reference titles they may not open and the old text of an edit are never found) and narrows every row with the client API's rule (`ChatClientVisibility`: `ChatVoter::VIEW` for the token's person, then the host's context policy), asked once per conversation of the call: a client finds a subset of what the person finds on the web. Typed cards in the excerpts are rendered with the API scope and the request's context only (no web-scope render on the API path, as audit ZCI-L3 asked); the database matches the viewer-neutral search text, which holds no card title, so the text check never depends on a card. Unknown, forbidden and out-of-context filters (conversation, author) answer the same empty page, byte for byte, as a filter that matches nothing; there is no count or total. Before any message is read, the SQL scope is narrowed to the channels, direct conversations and own tickets the context includes (audit ZOS-L1: the newest 2,000 direct conversations and tickets; older ones are not searched through the client API), and a conversation filter outside it is answered. So a word found only in another context answers the same bytes as one found nowhere, with every filter, and neither the cursor nor the timing depends on those messages. What remains: a support agent reads every ticket, so tickets are narrowed row by row; for an agent's token bound to a context, an empty page with a cursor, the cursor's id and the timing can show that tickets of other contexts match (at least 5 × `limit`), never one the agent cannot read on the web. The cursor is the installation's message id (`s1.<id>`): two cursors show roughly how many messages everyone wrote in between. Each request reads at most five batches of `limit` rows; narrowing costs time that grows with the person's number of conversations, not with the query. Budget: the person's web search key (`limits.searches_per_minute`) shared by the web and every token, plus the token and IP budgets; it is spent only after the scope and context checks and only while search is on (audit ZOS-I1). The query text is never logged or put in an event by ChatKit; `q` is in the URL, so hosts keep the query string of `search/messages` and `/chat/api/search` out of access logs, proxies and the router's request log (ZOS-I3). `GET conversations?q=` filters only rows the list already shows in the context. |
| **Message tools through the client API (2.32, spec 017)** | Every route resolves the conversation through `ChatClientVisibility` (`ChatVoter::VIEW` for the token's person, then the host's context policy) and the message byte for byte in it before the dock's own rule: `ChatVoter::INFO` (own messages unless a moderator), `ChatVoter::HISTORY` (`403 history_forbidden` only to a person who already reads the message), `ChatVoter::SAVE`, `ChatAccess::canPin()`. Message info answers exactly `ChatMessageActions::info()`: the current recipients without the author, a requester never sees the agent roster, read times only reciprocal and never older than the reader's last opt-in. Previous texts are rendered with the API scope and the request's context and list no card action. The Saved list asks the same visibility for every conversation, so rows of a conversation the person left, lost or that the context leaves out are hidden (never deleted, as on the web). `GET links/resolve` only resolves a uuid found in the link, after the same visibility check, and only when the link is the message's own `webUrl` for this caller or ChatKit's page path; everything else is the audited 404, so it is no oracle for message ids. Writes need `chat:write`, `client_api.writes` and an `Idempotency-Key` scoped to the token and the conversation. |
| **The person through the client API (2.34, spec 019)** | Every route acts on the token's person only: none takes a person id, quick reply ids of another person are the audited 404, and the settings row is found by the person's reference (REQ-SEC-006: a look-alike's row is never read or written). Values, lengths and counts are the dock's entities' own. Status visibility is the web's: the change goes to the person's reachable direct contacts (an `invisible` person is offline to them, without text; ids-only events never carry the text), reciprocal presence unchanged. Typing goes to the readers of one conversation that is visible in the request's context (else the audited 404) and writable by the caller (`ChatVoter::SEND`; a read-only one drops the ping, `sent: false`), never elsewhere; its budget is the dock's (shared key) and it spends no write budget, so it cannot starve sends; over it the ping is dropped before any read. "Close all read" and buzz act only in the request's context; buzz keeps the dock's direct-only rule and budgets (a replay spends none). Writes need `chat:write`, `client_api.writes` and an `Idempotency-Key` scoped to the token, the context and the route (typing excepted). Settings are global per person, as in the dock: a context-bound token is not a tenant boundary for the person-wide state (status, automatic reply, settings, quick replies, sidebar keys), which is the same in every context, as on the web. A token without `chat:write` gets `403 insufficient_scope`. |
| **Links and composer through the client API (2.35, spec 020)** | Pinned links follow the dock's rule (write access and `ChatAccess::canManageLinks()`, `403 links_forbidden`), every conversation is checked in the request's context (audited 404), and the dock's URL validation applies (https only by default, no credentials). ChatKit fetches no remote URL: link previews ask only the host's `ChatLinkPreviewProviderInterface` for the token's person, only with `client_api.link_previews` (off by default: the provider gets no context and no web session), at most 10 URLs under the shared rule `ChatLinkPreviewUrls::accepts()`, a provider failure answers no previews, and the unfurl fetcher is never reached. The host's composer actions and menu entries are listed only with `client_api.host_entries` (off by default), with `ChatComposerScope::$api` true so web-only providers can refuse; `selection` entries are left out (their payload never leaves the browser) and each host page checks the person again. Hosts keep the `link-previews` query string out of access logs. |
| **Own support tickets through the client API (2.36, spec 021)** | Only with `client_api.support` (off by default: the topic provider, the default-assignee directory and the ticket event listeners were written for the web session). Every route acts on the token's person's own support conversations only (requester compared byte for byte), shown in the request's context (audited 404 otherwise); being a support agent grants nothing through these routes. A requester may only reopen (`422 status` for any other status), never change a ticket's topic, and never reopen or continue a read-only ticket, checked again on the row read under the ticket's lock. The page `context` keeps a root-relative path and a short label only (the dock's rule). The general conversation routes keep the agents' web access: an agent's token lists and reads every ticket and every intake draft that holds a message (since 2.4) and writes in them (since 2.5), as in the web inbox; a long-lived agent token therefore reaches every ticket. |
| **Agents' inbox through the client API (2.37, spec 022)** | Only with `client_api.support` and `client_api.support_agents` (both off by default) and a token holding `chat:support` besides `chat:read` / `chat:write` (`403 insufficient_scope`, checked before any budget of a change). `chat:support` gates these inbox routes only: it does not narrow the general routes, where a support agent's `chat:read` token lists, reads and searches every ticket and intake draft holding a message (since 2.4) and a `chat:write` token posts in them (since 2.5), as the agent does on the web; with `client_api.agent_tickets_need_support` on (off in 2.x, the default in 3.0) other people's tickets and drafts need `chat:support` on every client API route (one check in `ChatClientVisibility`, which every route resolving a conversation asks, and the agent branch of the lists), otherwise treat every token of a support agent as a support credential. The realtime subscriber token is the person's own topic, as the web's, for any `chat:read` token: ticket events an agent receives there are not narrowed by the token's scopes, and with `realtime_events: full` they carry the bodies of new ticket messages; so `agent_tickets_need_support` requires `realtime_events: ids` (the container build fails otherwise, audit ZOZ-v-L1), and `ids` is recommended for every host whose support agents use the client API. With a context policy, one inbox request may ask the host's `includes()` up to about 3,000 times (list and two counters, up to 1,000 threads each): answer it from request-local or cached data. Only for a support agent (the web's `isSupportAgent()` for the token's person on every request; anybody else: the audited 404 on every route). Every ticket goes through `ChatVoter::VIEW` and the host's context policy (`includes()` per ticket uuid): the inbox, its counters and the requester's other tickets leave out what the context does not show, and a route by such a uuid is the audited 404; counters in a context, and the list's and the counters' `capped`, are computed only over tickets it shows (the threads are read in batches up to 1,000 per list or counter, so a context's tickets are found behind other contexts' newer ones), the requester's ticket count is null there. Ticket numbers are global: the gaps between the numbers an agent sees show how many tickets other contexts opened. No route takes a requester's public id. An assignee must be the directory's exact match (no look-alike), reachable and a support agent (one `422 assignee`); since 2.37 the dock's assign and `ChatSupportInboxInterface::assign()` refuse an unreachable agent too, and the dock's assign a non-string or empty assignee. The rows carry the requester's name and e-mail and the ticket's page context, as the web's inbox; nothing else of the requester. Every change is the web's (`ChatSupportTickets`, decided on the row read again under its lock), with an `Idempotency-Key` scoped to the token, the context, the route and the ticket; the ticket events carry `ChatSupportScope` (`api: true`, the context) so web-session listeners can tell. |
| **Client feature policy (2.38, spec 023)** | Optional host port `ChatClientFeaturePolicyInterface` (`client_api.feature_policy`; the default allows everything). Asked once per client API request after the token, the account, the scopes and the context; the answer is kept on the request's call only (a map keyed by the Request object, emptied by `kernel.reset` and at the request boundary: never across requests in worker mode). It only narrows: a route whose feature it does not allow answers `403 feature_unavailable` (audited); while it restricts anything, a route the bundle's map does not know is refused (fail closed; a test checks the map covers every route); a policy that throws refuses the request (`403 feature_unavailable`, audit reason `feature_policy_failed`, logged with the policy class and the exception, never the token). A conversation of a kind it does not allow, and another person's support conversation without `supportInbox`, are left out of every list and count and answer `403 feature_unavailable` by uuid only when the caller could read them without the policy (unknown, foreign and out-of-context uuids stay the audited 404: no oracle). Every client API route resolving a conversation asks one rule (`ChatClientVisibility`); attachments, typed cards in a body, realtime with narrowed kinds and `realtime_events: full`, the agents' inbox, search, mentions, saved messages, forward and notification previews are covered. The web dock, the PHP ports and host MCP tools are not: a host that restricts a person there applies its own rule. |
| **Forward through the client API (2.33, spec 018)** | Forward takes content out of one conversation, so both sides are checked in the request's context before the dock's forwarder runs: the source conversation through `ChatClientVisibility` and the message byte for byte in it, then `ChatVoter::FORWARD` (a text message, not deleted, from a ticket only with `from_support`); every target conversation through `ChatClientVisibility`, every person through `ChatClientPeople::writable()` (the `POST direct` rule, the host's context directory in a context). Anything else is the audited 404 without an index, so it is no oracle for ids of other contexts. The forwarder then applies the dock's rules unchanged (SEND there, tickets for agents only, `ChatMessageForwardingEvent`, `ChatForwardPolicyInterface`): one refusal refuses the whole forward (`403 forward_forbidden` with the index of a target the caller could already see). Files and typed cards are never forwarded, so no file reference or signed URL reaches the target's members; #references keep the dock's rule (resolved per reader, neutral title for what the forwarder may not open). The copy names its source only to readers who may read it now, in the request's context. Under the unit's locks the source is read again (deleted meanwhile: 404) and owned target channels too (archived meanwhile: 403). Writes need `chat:write`, `client_api.writes`, `message_menu.forward` and an `Idempotency-Key` scoped to the token, the context and the source conversation; the send budget is spent once per target. |
| **Channel delete and trash (2.40, spec 025)** | Deny by default through `ChatChannelVoter` (`DELETE`: the channel's admins and the moderators of its scope (of a private channel only as members of it, else `404`), never an importing or undeletable channel; `RESTORE`: the same people, only for a channel in the trash; a channel in the trash grants nothing else). The name typed again is checked on the server too (`422 name_mismatch`), so a forged request or an MCP tool must name the channel. Rights, the import state and the undeletable mark are read again under the channel's lock. A channel in the trash answers the same `404 not_found` as an unknown one on every web and client API route, and leaves every list, count, search, mention, saved list and realtime recipient list; *Deleted channels* lists only what the caller may restore, and a restore answers `404` for every refusal (no probing). Undeletable channels: `channels.undeletable_names` and `ChatChannelDeletePolicyInterface`, which fails closed (2.43: also its batch form `ChatChannelBatchDeletePolicyInterface`, asked lazily, at most once per host `ChatChannelsInterface::channelsFor()` list, with call-scoped marks (a re-entrant call during the batch answers undeletable); an exception or an answer that is not a list of strings marks the whole list, uuids not asked are ignored). The `deleted` / `restored` / `purged` events carry counts and flags only, no content; who deleted is not stored on the row. The purge removes the messages, their files (StorageKit objects after the commit) and every row that hangs on them; until then the person's export and erasure include them. |
| **Host links in Channel settings (2.46)** | `ChatChannelSettingsLinksInterface` decides per viewer (deny by default: an empty list); the host page checks the person again. `ChatHostLink` validates in its constructor: the URL is a same-origin path in printable ASCII (one leading `/`, never `//`, a backslash, a scheme, whitespace or a control character), the icon a key `^[a-z0-9-]{1,64}$`, the label plain text without control or bidirectional characters. The JSON escapes markup; the dock sets the label with `textContent`, checks URL and icon again, and never opens links in a new window. Asked only after the channel is visible to the viewer (an invisible channel is the same `404` and the host is not asked). Fail closed: a provider that throws shows none of its links, a stray element is dropped; logs carry classes only, never the exception message. At most 10 links. |
| **Worker-mode state leaks** | No per-request data in shared services (see [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)); Igor audit in `release-check`. |

## Secrets and cryptography

The bundle ships no secret and stores none. It signs nothing itself: Mercure JWTs are created by the host's hub
configuration (`HubInterface` / token factory), Messenger signing uses the host's key, Web Push VAPID keys belong to the
host's push sender. Keep them in environment variables or the Symfony secrets vault. Identifiers exposed to clients are
UUIDs (no sequential ids in URLs).

**Runtime settings (2.14, REQ-RUNTIME-004).** None of the runtime settings is a secret, so none is stored encrypted and
none is logged as a secret would be; the only signing key ChatKit uses is the framework's `kernel.secret` (env-only).
Settings that act as security controls or wiring (`links.allow_http`, `attachments.scan.unscannable`,
`attachments.download.bind_session`, `client_api.*`, `runtime_settings.*`, the rate limiters, among others) are env-only:
no provider can change them. Every value from a provider is validated in the bundle (`ChatKitConfig` clamps numbers; the
retention fails closed). The three links that may come from the database (`push_url`, `push_icon`,
`web_ui.channels_url`) are guarded by `LinkUrlPolicy`: only a same-site path, or an https URL on an env-only
`runtime_settings.allowed_hosts` entry (port 443, no user info, not a private, loopback or link-local IP literal), is
used; a refused value is logged by setting name only. ChatKit never fetches these URLs (no SSRF surface: no DNS check
and no redirects to follow); the guard stops an administrator who can edit settings from sending people, or a
notification click, to a host of their choice or to script. A stored `javascript:`, `data:`, `vbscript:`, `blob:` or
`file:` link, one with control characters or one over 2048 characters is refused the same way (warning, configured link
applies). The configured links are trusted and used as configured, as in 2.13.

**Who can edit the runtime settings.** With `runtime_settings.source: instance_settings`, ChatKit adds no access check
of its own: the `chat_kit` section is editable by whoever NowoInstanceSettingsBundle lets in, that is
`nowo_instance_settings.security.access_roles` (default `ROLE_ADMIN`), or `security.area_roles.chat_kit`, which
replaces it for this section; the `_portability` import writes the section too, for users who may open it. The section
controls the **purge window**: a valid but shorter `retention_days` (down to 30 days) deletes older messages at the
next `nowo:chat:purge`; failing closed protects only against invalid values. Recommended:
`area_roles: { chat_kit: [ROLE_SUPER_ADMIN], _portability: [ROLE_SUPER_ADMIN] }` (or the narrowest role your
application has). With a host provider, the same question applies to whatever store it reads.

## Logging

The bundle logs **no message content and no personal data**: failed hub publishes (`ChatPublisher`: the event type and the
exception, never the payload), and `nowo:chat:purge` start / end with counts, and on failure the exception class and message (no message content). Host senders should follow the same rule.

1.28 (`doctrine.user_reference: string` only, REQ-OBS-001): when a user column folds behind a passed schema check, the
bundle logs one **warning** per column and user in the request (`StringReferenceSchemaGuard`) and refuses the write that
would follow with `ChatUserLookAlikeException`. Both carry the column name (`nowo_chat_participant.user_id`) and a
**keyed hash** of the user reference — the first 16 hex digits of HMAC-SHA256 under `kernel.secret` — never the reference
itself, which in that mode is host-defined and often an e-mail address or a username. The hash is stable in one
installation, so log lines can be correlated; reading a reference back needs the secret (hash a known reference with
`StringReferenceSchemaGuard::hashOf()` to find its lines).

Which references the bundle treats as possibly one key to a folding column (`ChatUserReferences::mayFold()`, used only
to avoid a write that could clash, never to merge two users): equal after compatibility decomposition (NFKD), removal
of combining marks, Unicode case folding and removal of trailing spaces — `bob` / `Bob` / `BÓB` / `ｂｏｂ` / `bob `, and
`straße` / `STRASSE`. Its limits: it does not fold what some collations still equate, such as `ß` / `s`
(`utf8mb4_general_ci`), `Æ` / `AE` or zero-width characters; without the intl extension (`Normalizer`) it folds only case
and trailing spaces. Pairs it misses are only partly covered: once a read by user meets the look-alike's row, the
read degrades and the write into that column is refused as above, but the two writes that have no read before them —
a new direct conversation (`ChatService::create()`) and one message's mention rows (`ChatMentions::sync()`) — still
write both rows in one flush, clash on the unique key and close the entity manager, exactly as in 1.27.x. Only the
binary NO PAD collation of UPGRADING ("String user references") removes every such pair.

## Dependencies

`composer audit` runs in CI (`Composer audit (Critical/High)` step) and before each release; Dependabot keeps
dependencies current. Security fixes are released as patch versions of the supported line (see
[`.github/SECURITY.md`](../.github/SECURITY.md)).

## Permissions and exposure

| Exposure | Restriction |
| --- | --- |
| `/chat/api/*`, `/chat/`, `/chat/{uuid}` | Behind the host's session firewall; the bundle re-checks the user on every request |
| Support inbox endpoint, resolve / reopen | Support agents only (policy); others get 404 |
| Contacts endpoint | Exactly what `ChatDirectoryInterface::contactsFor()` returns (it may include e-mail addresses — decide in the directory) |
| Mercure topics | `/nowo-chat/users/<public id>`, private |

## Host responsibilities (residual risks)

- **2.51 legal hold.** `ChatPurgeHoldInterface` decides what ChatKit's purges and deletes keep. ChatKit never shows a
  user that a hold exists: a held delete gives the same tombstone, events, counters and error codes as any other. Your own
  screens and answers must not tell either, nor may your own SQL: expired messages that are kept sit in conversations
  whose `channel_key` starts with `chat-kit.held:`. `ChatHeldContentInterface` returns content its author deleted or
  that expired, without any access check: call it only from your legal export, behind your own
  permission and audit log. Kept texts are stored in clear in `nowo_chat_message_held`, and kept files in your attachment
  storage, so limit who reads both. ChatKit logs ids and counts only. `ChatPersonalData::export()` never says that something
  is kept; `countsForAuthor()` and `countsForGuest()` say it to you only, so do not merge them into the export by habit.
  A hold service that is not wired to the port fails the container build instead of holding nothing. One that is missing
  altogether stops `nowo:chat:purge` while anything a hold kept is stored; before that nothing tells ChatKit that there was a
  hold, so set an alert on `"holds": false` in its log. Never schedule `--without-holds`: it deletes what was kept.

- **2.25 import facade.** `ChatImportInterface` is host code only (no route, no MCP tool) and asks your
  `ChatImportPolicyInterface::mayImport()` on every call: answer from current data (never cache). The import trusts the
  external ids, display names and times you pass (it validates their format, cuts names and bodies, sanitises the
  Markdown like a send, turns card and reference tokens into plain text, and keeps a mention only for the people you list
  as `mentionable` and ChatKit finds in the scope and reachable). Map authors and reactors to users yourself: an author you
  map is shown as that person. Guest authors are personal data: use `ChatGuestAuthorsInterface::find()`,
  `ChatPersonalData::exportGuest()` and `eraseGuest()` for their requests.
  2.39: a target channel (`targetChannelUuid`) is authorised by ChatKit on every call, under the channel's lock, for
  the run's actor (never for a console run without one): in the scope and reachable, an admin of the channel or the
  scope's moderator, the channel not archived, and a member when it is private (a moderator who is not a member of a
  private channel is refused, the same as a non-member). The target keeps its name, description, visibility, admins
  and archive state; members join only with `addMembers`, as `member`. Without a target, a name another channel of
  the scope holds is refused (`channel_conflict`, the holder's uuid only when the actor may choose it), and a public
  channel is never created next to a private one of the same name. Your `mayImport()` still decides whether the run may
  import at all.

- **2.38 client feature policy and sidebar sections.** Your `ChatClientFeaturePolicyInterface` decides from current
  data per request (a permission removed a second ago is refused now) and must not read the security token: the client
  API has no session, so the token is null there. The same holds for `ChatSidebarSectionProviderInterface`: its sections
  feed `GET person` (`options.sidebarKeys`) and `PATCH person/sidebar` on the client API, so decide from the viewer
  (`ChatUserInterface`) with a user-based check (for example your access decision manager with a token built for that
  user, or your own permission service), never with `isGranted()` on the request's token, which would see an anonymous
  user and hide (or, with a lenient rule, show) sections wrongly.

- **2.4 client API.** Your `ChatClientPrincipalResolverInterface` is the authentication of the client API. It must:
  - compare tokens in constant time (look them up by hash);
  - refuse expired and revoked tokens, and tokens of other client families, on every call (never cache);
  - return a stable, non-secret `tokenId`.

  Give the path a stateless firewall and no credentialed CORS. Share the rate-limiter cache pool across workers. With
  `ChatClientContextPolicyInterface`, `allows()` must answer from current membership data (it is asked for bound tokens
  too; a bound token without a policy is refused). The hub topic is per person, not per context, so a context policy
  requires `realtime_events: ids` (the build fails otherwise), and so does 2.37's `client_api.agent_tickets_need_support`
  (the topic is not narrowed by the token's scopes either: with `full`, an agent's chat token would receive ticket
  bodies). Use `ids` whenever support agents use the client API. Configure `trusted_proxies` for the per-IP budget.
  `realtime_events: ids` keeps every message body, author and display name off the hub, and the status text of every
  **other** person; the person's own status text and preferences (`my_status`, `prefs`) still go to their own topic,
  so the hub operator can read them (audit ZBWv-I1).

  **2.5 writes.** Keep `client_api.writes` off until your token approval can grant `chat:write` explicitly; the resolver
  must return `chat:write` only for tokens the person approved for writing (existing read tokens stay read-only). Audit
  `ChatClientApiWriteEvent` (deduplicate on `replayed`; a listener that throws turns a committed write into a 500).

  **2.6 typed cards and slots.** Your card providers decide everything about a card: answer `canShare()` from live
  data (deny by default), leave out of `render()` every id the reader may not even know about, and never put a secret,
  a decryption key or a link that holds one in a card id, title, fact or action URL. `render()` must have no side
  effect (it runs on every read, push and digest). A `previewLine()` (2.29) reaches lock screens and e-mails: answer a fixed
  translated text per type, never a title or anything kept from `render()`. Your dialog pages are ordinary pages of your application: check
  the person and the conversation again (they get only ids in the URL), protect their forms with CSRF, and never read
  the composer. A one-time secret's key stays server-side (the host application: DoctrineEncrypt, bound to the conversation, released
  by the *Reveal* page after a live membership check).

  **2.4.1 logout.** Your optional `ChatClientTokenRevokerInterface` (`client_api.token_revoker`) backs
  `POST <prefix>/chat/v1/logout`. It must revoke the presented token only (never the person's other tokens, devices
  or sessions, never a token of another client family), be idempotent (already revoked, expired or unknown: no-op),
  commit in its own write unit and let failures propagate. The route answers `204` for every token the resolver does
  not accept, so it is no token oracle (only a still-valid token can get the per-token `429`); it runs the per-IP
  budget and a per-token logout budget on its own key, which read traffic cannot spend (audit ZCB-L1), and dispatches
  `ChatClientLoggedOutEvent` (token id and user public id, never the token). Without a revoker, logout only clears the
  client side and the token stays valid until it expires (`me.features.serverLogout: false`): configure one when your
  tokens live long. A token your resolver refuses is not revoked by logout: refuse only for reasons of the token, or
  revoke a person's client tokens when you disable the account (audit ZCB-I2). Concurrent logouts may dispatch the
  event twice for one token (ZCB-I4).

- **Mercure:** strong publisher secret, **no anonymous subscribers** in production, HTTPS. The subscriber JWT travels as
  an `authorization` query parameter — prefer the hub cookie when same-site, or scrub hub / proxy access logs.
- **Messenger:** asynchronous, secured transports for `DeliverChatPushMessage` and `SendChatDigestMessage`; stable signing
  key; failure transport (see [USAGE.md](USAGE.md#messenger-retries-and-failures)).
- **Shared storage:** rate limiters and the `cache_pool` (presence, recipients, digest markers) must be shared by every
  worker / replica (e.g. Redis), or limits and presence only hold per process.
- **Contracts:** the policy, directory and channel provider decide reachability and membership — keep `canUse()` and
  `members()` consistent; call `ChatRecipients::forget()` when revoking access to a known conversation for an immediate
  effect.
- **Link previews:** resolve only your own routes, authorize per viewer, never fetch remote URLs.
- **1.37 message search: support agents search every ticket** (owner decision 2026-11-19), the same rule as the
  conversation page and the agent inbox (`ChatAccessPolicyInterface::isSupportAgent()`), not only the tickets assigned
  to them. Keep the agent list as small as the support work needs.
- **1.37 message search: never found through hidden text.** The database matches a viewer-neutral search text
  (`search_text`: `#reference` tokens as a neutral `#…`, no link URLs, no mention ids), never the stored Markdown, so
  no row is found through a reference title, a link URL or a mention id (audits VA-1, VA2-1, VA3-6). The answer (rows
  and `next`) is the same whether or not a conversation holds a hidden `#reference` title, including against padding
  with code spans or link URLs (byte-compared tests on MySQL, MariaDB and PostgreSQL). A page that is not full carries
  a cursor only when the search stopped after five reads of candidates the per-row checks dropped. Accepted loss: reference titles are not searchable.
  Rows written before 1.37 are never found until `nowo:chat:search-backfill` has filled them.
- **SearchKit palette.** ChatKit registers its provider only with revalidated recents
  (`nowo_search_kit.recent.revalidate: true`, or recents off), so no message excerpt stays in the browser (audit VA-3);
  the palette has its own search budget per user and relies on SearchKit's input debounce.
- **Client API `webUrl` (2.18):** `ChatWebUrlResolverInterface` is asked only for conversations, messages and threads
  the caller may open in the request's context; everything else answers the same `404` as an unknown uuid and never
  reaches it. Only absolute `https:` / `http:` URLs with a host and no user info, whitespace or control characters (at
  most 2048 bytes) are emitted; since 2.18.1 (audit ZKA-L1) also no backslash anywhere, no Unicode control, format or
  separator character anywhere (`[\p{C}\p{Z}]`: bidi overrides such as U+202E, U+2028, U+0085, zero-width spaces), and
  an ASCII host only (give internationalised hosts in punycode, `xn--…`; a homoglyph host such as Cyrillic `аррӏе.com`
  is dropped). A `@` after the host (path, query, fragment: `https://good.example/#@evil.example`) is accepted because
  it cannot change the host; one before it is user info and refused. A failing resolver is logged by class name only. Do not put a bearer signature in the
  URL: the page it opens must check access itself. Deleted messages expose `deletedReason` (`author` | `moderator`)
  only; the moderator is never identified, as in the web UI.
- **Profile pictures (1.16):** `ChatAvatarUrlResolverInterface` must return stable URLs that your application checks when
  the browser fetches them. They travel in Mercure events and stay in the page, so a URL that carries a bearer
  signature (a pre-signed storage link) is unsupported: anyone who sees the payload can use it until it expires, and the
  dock shows initials once it does. The bundle emits only `https://` URLs without user info and same-origin `/` paths
  (`AvatarUrlPolicy`), resolves people after its access filters, and sets `referrerpolicy="same-origin"`. Allow the
  picture origins in your `img-src` CSP.
- **Digest and push senders:** escape `ChatDigestItem` fields in email templates; keep VAPID keys secret; set HTTP / SMTP
  timeouts.
- **Browser:** a Content-Security-Policy on pages with the dock is recommended (the bundle needs no inline script; its
  assets load from the `nowo_chat_kit` package).
- **Retention:** schedule `nowo:chat:purge` (cron / Scheduler).
- **Legal hold (2.51):** the host's `ChatPurgeHoldInterface` may keep data past the retention and past a person's own
  delete; `ChatPersonalData::export()` does not list it (`ChatHeldContentInterface::countsForAuthor()` tells the host how much there
  is), `erase()` deletes it. Tell your data subjects what your law asks.
- **Read times (1.35, personal data):** message info stores when a person's read receipt reached a message
  (`nowo_chat_read_mark`). It does so only with `message_menu.message_info.enabled` and `read_times`, only for people
  who keep the reciprocal **Share read times** preference on, and only in conversations up to `per_person_max_members`
  people.
  - Document the purpose and the legal basis in your privacy notice.
  - Turning the preference off deletes the person's stored read times.
  - `nowo:chat:purge` removes read times older than the retention.
  - `ChatPersonalData::export()` / `erase()` cover them, together with the saved messages.
  - Read info is shown on one's own messages only (moderators: every message) unless you turn `own_messages_only`
    off.
- **Saved messages (1.35):** a saved row never reveals a message the user may no longer read. The Saved list checks
  access on every read, and rows of a lost conversation are hidden, not served.
- **Forward (1.36):** a forward is all or nothing, and every target is checked before anything is written (SEND,
  tickets for agents only, the host's event and port). The copy mentions nobody. The marker names the source
  conversation only to readers who may read it. Support tickets are never forwarded out unless `forward.from_support`
  is on. A `#reference` the forwarder may not open is copied without its title (`#[…](type:id)`).
  - **GDPR residuals of forwards (document them in your privacy notice):** a forward is a new message of the
    forwarder. It keeps the copied text when the source is deleted, purged or its author erased (only the link to the
    source goes, and the marker turns neutral), it is listed in the forwarder's export (not the source author's), and
    an erasure of the source's author does not rewrite it. Mentions in it are already plain names.
  - A direct conversation that a forward opened is removed again when the forward then fails without writing
    anything. If another request wrote into it meanwhile, it stays.
    The other person may have opened it in the meantime (it was listed for them, and the realtime "conversation"
    event that announced it is not retracted). If they had not written yet, it disappears from their list; a message
    they did write keeps it (the check runs under the conversation's row lock).
- **Edit history (1.36, personal data):** previous texts are stored only with `message_menu.edit_history.enabled`, go
  with the message (delete, purge, erasure) and are read only by the author, moderators and whom
  `ChatHistoryPolicyInterface` allows. They are rendered for the reader at read time, never as the stored Markdown,
  so a `#reference` title shows only to whoever may open it. Erasing a user also scrubs their mention tokens from
  other people's previous texts. The export lists the previous
  texts of the user's own messages.
- **Threads (1.36):** `nowo_chat_thread_read` keeps who follows a thread and how far they read it. It goes with the
  root (purge) and with the user (erasure), and the export lists it.
- **Idempotency keys (1.36):** `nowo_chat_idempotency` keeps, per user, the key, a hash of the request and the uuids
  of what it created, for a day (`nowo:chat:purge`). No message text is stored there.
- **No state change on GET:** `GET /chat/{uuid}` only renders the conversation. The read cursor moves through the
  CSRF-protected `POST /api/conversations/{uuid}/read` (`X-CSRF-TOKEN` header) that the page script sends on load, or
  through the page's CSRF-protected message POST when JavaScript is off.
- **CSRF token id `nowo_chat` stays a session token (1.26.1 docs, the host application finding).** Do **not** list `nowo_chat`
  (nor `nowo_chat_page`) in `framework.csrf_protection.stateless_token_ids`. Symfony's `SameOriginCsrfTokenManager`
  keeps the double-submit state of stateless ids in the session, and signing in regenerates the session: every chat
  request after sign-in is then refused (log: "double-submit info was used in a previous request but is now missing"),
  and a token refresh cannot repair it. With a session token, the
  1.26 recovery (`GET /api/csrf` for the session's current token, then one retry of the refused write) is the supported
  path after a sign-in in another tab. Form CSRF stays on in either case.
- **2.16 card actions and bot cards.** `ChatCardActionHandlerInterface::isAllowed()` is the permission check: answer
  from your own access rules for `$scope->viewerPublicId` and the item, never from membership of the conversation
  alone, and offer `post` / `select` actions in `render()` only to readers who may use them. `handle()` must be
  idempotent (set a state rather than toggle) and must re-check what the value means (the value is one of the options
  you listed a moment ago, not a proof that the assignee is still valid). The `Idempotency-Key` is atomic with
  `handle()` only when `handle()` writes on ChatKit's connection; on any other connection (or a remote call) a crash
  between your commit and ChatKit's lets a retry run it again, so `handle()` must be idempotent (audit ZJK-3). Bot-only card types are honoured only in a card message of the bot that lists them, and automatic replies cannot
  hold cards at all (audit ZJK-1: an automatic reply was posted under the person's name without `canShare()`, since
  2.6). Bot names and avatars come from your
  configuration or your `ChatBotIdentityProviderInterface`: do not let tenants pick a name that imitates a person (the
  **Bot** badge is always shown).
- **Dock form types:** `ChatDockSearchType`, `ChatDockComposerType` and `ChatDockEditType` only render the dock markup;
  they are never submitted as HTML forms (the script posts JSON with the `X-CSRF-TOKEN` header, checked fail-closed by
  the API). Form CSRF is never turned off (REQ-SEC-005): the dock types use the API token id `nowo_chat`, and the
  full-page `ChatPageMessageType` uses `nowo_chat_page`.
- **2.18.1 channel rows before the first message (audit ZKC-I5).** The first page of the client API's conversation list
  creates the missing conversation rows of every channel `channelsFor()` offers the caller, before the token's context
  filter runs. A context-bound token can therefore cause rows to be created for channels outside its context. These rows
  hold no message and no participant, the same rows would be created by the person's next web list, and the context
  filter still hides them from the call. If your `ChatChannelOpeningEvent` listeners have side effects, keep them
  idempotent and free of context-specific work. Since 2.19 a listener that throws never fails the list (audit ZKC-L3;
  only the exception class is logged), and refused channels no longer count toward the 100-creation cap (ZKC-L1/L2).

## AI security audit

| Field | Value |
| --- | --- |
| Date | 2026-10-16 |
| Method | Independent AI static review (Claude Code agent) against BUNDLES_SECURITY_ANALYSIS.md §1 / REQ-SEC-004 |
| First result | Overall **Medium**, **Pass (conditional)** — no Critical / High |
| Re-audit | Overall **Low**, **Pass (good)**; CHAT-SEC-11 (Low) page CSRF with form CSRF disabled → **fixed** (`isCsrfTokenValid()`); CHAT-SEC-12 (Low) storage kept after a login redirect → **fixed** (redirected responses = session lost); CHAT-SEC-13 (Info) doc accuracy and C0 control characters → **fixed** |
| Findings | CHAT-SEC-01 (Medium) revoked-access previews → **fixed** (`ChatAccess::canView()` on lists and digest); CHAT-SEC-02 (Medium) outdated security doc → **fixed** (this document); CHAT-SEC-03 (Low) push body text → **fixed** (`push_preview`, default off); CHAT-SEC-04 (Low) off-site support context → **fixed** (root-relative paths only, label sanitised); CHAT-SEC-05 (Low) 30 s recipient cache → **mitigated** (`ChatRecipients::forget()`, documented); CHAT-SEC-10 (Info) storage after session timeout → **fixed** (cleared on 401); CHAT-SEC-06 / 07 / 08 / 09 (Info) → documented above as host responsibilities / accepted |
| Recorded in | `BUNDLES_SECURITY_ANALYSIS.md` (monorepo security report) |

### Look-alike channel keys (house rule LQ)

Affected: **1.0.0 to 1.26.3** (fixed in the next release), on **MySQL and MariaDB** only, when the host's
`ChatChannelProviderInterface` uses channel keys that differ only in case or accents (any default `*_ai_ci` /
`*_unicode_ci` / `*_general_ci` collation: MySQL 8.0 / 8.4 `utf8mb4_0900_ai_ci`, MariaDB 11 `utf8mb4_uca1400_ai_ci`) or
only in trailing spaces (PAD SPACE collations: MariaDB's defaults, MySQL `utf8mb4_unicode_ci` / `utf8mb4_general_ci`,
for example through a `default_table_options` collation). PostgreSQL and SQLite were never affected, nor were keys that
cannot collide (`project:<uuid>` with canonical lowercase UUIDs). Severity **Low**: the keys come from the host, not
from end users, and message access never depended on it.

Impact: the first of two look-alike channels to be opened took the conversation; members of the other channel were
handed it by `openChannel()` (a participant row and the conversation summary with the other channel's label, subtitle,
icon and last activity time) and their own channel could never be created. They could not read or post its messages:
`ChatAccess::canView()`, the voter, realtime recipients, push and digest all check the provider for the stored key.

Fix: `===` re-check in `ChatConversationRepository::findChannel()` / `findListForUser()` and in the mention inbox
queries; the `ChatChannelKey` rule refuses (never normalises) padded keys and control or format characters at
`ChatAccess::channel()`, `ChatService::openChannel()` and `ChatConversation::channel()`; `ChannelKeyCollationListener`
maps `channel_key` to `utf8mb4_0900_bin` (MySQL 8.0+), `utf8mb4_nopad_bin` (MariaDB) or `utf8mb4_bin` (MySQL 5.7). Hosts
run the `ALTER TABLE` in [UPGRADING.md](UPGRADING.md#exact-channel-keys-house-rule-lq). Proven on MySQL 8.4 and
MariaDB 11.8 by `ChatChannelLookalikeTest`.

### Motion batch (Appendix HW, 2026-11-07)

Batch audit Appendix HW (2026-11-07), at `e212d9d`: Pass (good). No token or draft lost. HW-L5 and HW-L6 fixed at `0a68345`; delta audit: **Pass (good)**.

### 1.21 host options (Appendix GZ, 2026-11-06)

Audited at `30389b4` as Pass (good) / Low; delta at `1f8ce2d` Pass (conditional) / Medium; fixes re-verified at `46c026b`:
**Pass (good) / Low**, no open Critical, High or Medium.

- `ChatChannelOpeningEvent` / `channel_denied`: authorisation (`canUseChannel`, CSRF) runs first, so a stranger gets the
  same 404 as for an unknown key and no listener runs. `ChatService::openChannel()` is the only place the bundle creates a
  channel conversation. The host's reason reaches only the person who asked; the dock prints it through `textContent`, and
  only for the code `channel_denied`, so `message` in any other error body is never shown. A reason that is not valid UTF-8
  is scrubbed.
- The event and the create share one transaction. A listener that locks its own row with `SELECT … FOR UPDATE` as its
  first read, on the same connection, holds an exact limit until the commit.
- A denial when the channel exists by then opens that channel: the person already passed `canUse()`. The event is not an
  access check and does not run for a channel already in use. A provider's `find()` must return the canonical key, or null,
  because `scope` is plain text taken from that key.
- `web_ui.assets` and `web_ui.page.full_height` print or omit fixed tags and a fixed class, with no input from the request.
- The fill rule uses `:has()` on the page's parent: layout only, and only with the option on.
- `src/public` re-exports existing functions; nothing new is reachable.

Open residual (Low): a lock that is not the first read gives a stale count on MySQL's repeatable read, so a limit is exact
only with the lock first; a limit spanning several plans needs the host's own lock. Accepted: Doctrine lifecycle events do
not fire for a new channel row; the same person opening one channel twice at the same moment can get one error, and a
retry works; a database deadlock gives an error with nothing written. Creating a channel needs savepoints: MySQL, MariaDB,
PostgreSQL and SQLite have them, DB2 does not.

## Reporting a vulnerability

Report security issues **privately**:

1. Do **not** open a public GitHub issue for security-sensitive bugs.
2. Use [GitHub Security Advisories](https://github.com/nowo-tech/ChatKitBundle/security/advisories) or email **hectorfranco@nowo.tech**.
3. Include steps to reproduce, affected versions, and impact.
4. We will acknowledge and coordinate disclosure after a fix is available.

See also [`.github/SECURITY.md`](../.github/SECURITY.md) for supported versions and reporting policy.

## Release security checklist (12.4.1)

Before each release, the maintainer confirms each item (note in the release PR or tag message is sufficient).

| Item | Check |
| --- | --- |
| `docs/SECURITY.md` and `.github/SECURITY.md` up to date | ☐ |
| `.env` / secrets in `.gitignore`; no credentials in the repository | ☐ |
| Flex recipe / published config contains no secrets | ☐ |
| Input validated and output escaped (Markdown renderer, `textContent`, support context) | ☐ |
| Authorization on every endpoint (signed-in user, voter, 404 for foreign UUIDs) | ☐ |
| CSRF on all session-authenticated mutations (fail-closed) | ☐ |
| Mercure subscriber tokens scoped to the current user's topic | ☐ |
| `composer audit` run; known issues reviewed | ☐ |
| Logs contain no message content or secrets | ☐ |
| Limits / DoS: rate limits, body and JSON caps, paging, bounded purge | ☐ |
| AI security audit (REQ-SEC-004) passed — latest grade in `BUNDLES_SECURITY_ANALYSIS.md` | ☐ |
