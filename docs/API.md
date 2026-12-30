# Client API v1

Since **2.4.0**. A versioned, stateless JSON API for native clients (the desktop client, phase BD-2). In 2.4 it is read-only,
except for the reader's own read marks and, since **2.4.1**, logout (the host revokes the client's own token). Since
**2.5.0** (the desktop client BD-3) it also writes: send, thread replies, reactions, and edit and delete of one's own message
(scope `chat:write`, off until `client_api.writes`; see [Writes](#writes-25)). The machine-readable reference is [`openapi/chat-client-v1.yaml`](openapi/chat-client-v1.yaml);
a test keeps it in step with the routes.

This API is not the dock's JSON API. The dock's API (`<chat prefix>/api/...`) is internal UI JSON: it uses the session and
CSRF, it is unversioned, and native clients must not use it.

## Table of contents

- [Turning it on](#turning-it-on)
- [Authentication](#authentication)
- [Tenant (context)](#tenant-context)
- [Routes](#routes)
- [Message bodies](#message-bodies)
- [Writes (2.5)](#writes-25)
  - [Request body](#request-body)
  - [Idempotency-Key](#idempotency-key)
  - [Write budgets](#write-budgets)
- [Logout](#logout)
- [Realtime](#realtime)
- [Limits](#limits)
- [Errors](#errors)
- [Worker mode and concurrency](#worker-mode-and-concurrency)
- [Attachments (2.7)](#attachments-27)
- [Notification previews and the desktop heartbeat (2.11)](#notification-previews-and-the-desktop-heartbeat-211)
  - [`GET notifications/preview/{messageUuid}?level=none|sender|text`](#get-notificationspreviewmessageuuidlevelnonesendertext)
  - [`POST presence/desktop` `{notifications: true|false}`](#post-presencedesktop-notifications-truefalse)
  - [Web Push without text](#web-push-without-text)
- [Files, previews and link cards (2.12)](#files-previews-and-link-cards-212)
- [Mute, members, references and mentions (2.13)](#mute-members-references-and-mentions-213)
- [Close and reopen (2.18)](#close-and-reopen-218)
- [Web links and deleted messages (2.18)](#web-links-and-deleted-messages-218)
- [ChatKit-owned channels (2.19)](#chatkit-owned-channels-219)
  - [Explore and join (2.21)](#explore-and-join-221)
- [Message origin (2.20)](#message-origin-220)
- [Contacts and direct conversations (2.28)](#contacts-and-direct-conversations-228)
  - [`GET contacts?q=&limit=`](#get-contactsqlimit)
  - [`POST direct` `{"userUuid": "…"}`](#post-direct-useruuid-)
  - [In the host application](#in-the-host-application)
- [Card actions and read markers (2.30)](#card-actions-and-read-markers-230)
  - [Turning card actions on](#turning-card-actions-on)
  - [One card's current state](#one-cards-current-state)
  - [Running an action](#running-an-action)
  - [Mark unread and thread read](#mark-unread-and-thread-read)
- [Search (2.31)](#search-231)
  - [`GET search/messages`](#get-searchmessages)
  - [Conversations and people](#conversations-and-people)
  - [What a search never tells](#what-a-search-never-tells)
- [Message tools (2.32)](#message-tools-232)
  - [Message info](#message-info)
  - [Edit history](#edit-history)
  - [Save for later](#save-for-later)
  - [Pins](#pins)
  - [Links](#links)
  - [Events and concurrency](#events-and-concurrency)
- [Forward (2.33)](#forward-233)
  - [`GET forward-targets?q=`](#get-forward-targetsq)
  - [`POST conversations/{uuid}/messages/{messageUuid}/forward`](#post-conversationsuuidmessagesmessageuuidforward)
- [The person (2.34)](#the-person-234)
  - [`GET person`](#get-person)
  - [`PUT person/status` `{status, text?, emoji?, clearAfter?}`](#put-personstatus-status-text-emoji-clearafter)
  - [`PUT person/auto-reply` `{enabled, text, when, from?, until?, mentions}`](#put-personauto-reply-enabled-text-when-from-until-mentions)
  - [`PATCH person/settings` `{<key>: <value>, …}`](#patch-personsettings-key-value-)
  - [`PATCH person/sidebar` `{collapsed?, mode?}`](#patch-personsidebar-collapsed-mode)
  - [Quick replies](#quick-replies)
  - [`POST conversations/close-read`](#post-conversationsclose-read)
  - [`POST conversations/{uuid}/typing`](#post-conversationsuuidtyping)
  - [`POST conversations/{uuid}/buzz`](#post-conversationsuuidbuzz)
  - [Concurrency](#concurrency)
- [Links and composer (2.35)](#links-and-composer-235)
  - [Pinned links](#pinned-links)
  - [Link previews while writing](#link-previews-while-writing)
  - [Composer actions and menu entries](#composer-actions-and-menu-entries)
- [Own tickets (2.36)](#own-tickets-236)
  - [`GET support/topics`](#get-supporttopics)
  - [`GET support/tickets`](#get-supporttickets)
  - [`POST support` `{context?}`](#post-support-context)
  - [`POST support/{uuid}/topic` `{topic}`](#post-supportuuidtopic-topic)
  - [`POST support/{uuid}/resume` `{draftUuid?}`](#post-supportuuidresume-draftuuid)
  - [`POST support/{uuid}/status` `{status: "open"}`](#post-supportuuidstatus-status-open)
  - [Concurrency](#concurrency-1)
- [Agents' inbox (2.37)](#agents-inbox-237)
  - [`GET support/inbox?status=&topic=&q=&limit=`](#get-supportinboxstatustopicqlimit)
  - [`GET support/inbox/{uuid}`](#get-supportinboxuuid)
  - [`GET support/agents`](#get-supportagents)
  - [`POST support/inbox/{uuid}/status` `{status}`](#post-supportinboxuuidstatus-status)
  - [`POST support/inbox/{uuid}/assign` `{assignee}`](#post-supportinboxuuidassign-assignee)
  - [`POST support/inbox/{uuid}/topic` `{topic}`](#post-supportinboxuuidtopic-topic)
  - [Concurrency](#concurrency-2)
- [Client feature policy (2.38)](#client-feature-policy-238)
  - [The support only mode](#the-support-only-mode)
  - [Routes and features](#routes-and-features)
- [Channel errors and imports (2.39)](#channel-errors-and-imports-239)
- [Channel delete and trash (2.40)](#channel-delete-and-trash-240)
- [Also send to the conversation (2.42)](#also-send-to-the-conversation-242)
- [Import history: merge, replace and snapshots (2.45)](#import-history-merge-replace-and-snapshots-245)
- [Implementing the ports (the host application)](#implementing-the-ports-the-host-application)

## Turning it on

The API is **off** until the host names a principal resolver (deny by default). While it is off, the route import adds
no route.

```yaml
# config/packages/nowo_chat_kit.yaml
nowo_chat_kit:
    profiles:
        default:
            client_api:
                principal_resolver: App\Chat\ClientTokens          # ChatClientPrincipalResolverInterface
                context_policy: App\Chat\ClientContexts             # optional, ChatClientContextPolicyInterface
                token_revoker: App\Chat\ClientTokenRevoker          # optional (2.4.1), ChatClientTokenRevokerInterface
                writes: true                                        # optional (2.5): the write routes, for chat:write tokens
                contacts: true                                      # 2.28: search people; a host with a context_policy needs its port instead
                prefix: /api                                        # the API answers at /api/chat/v1
                context_header: X-App-Context
```

```yaml
# config/routes/nowo_chat_kit_client_api.yaml
nowo_chat_kit_client_api:
    resource: .
    type: nowo_chat_kit_client_api
```

Give the path a **stateless** firewall of its own. The API never reads the session, but a session firewall in front of
it would still start one. Use the container parameter so the pattern follows `client_api.prefix`:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        chat_client_api:
            pattern: ^%nowo_chat_kit.client_api.v1_path_prefix%/
            stateless: true
            security: false   # ChatKit authenticates the Bearer token itself, through your resolver
```

Do not enable credentialed CORS on this path. Native clients do not need CORS.

## Authentication

- Clients send `Authorization: Bearer <token>`, and nothing else. Cookies, sessions and CSRF tokens are ignored, so a
  signed-in browser session gets `401`.
- ChatKit issues and stores no token. The host's `ChatClientPrincipalResolverInterface::resolve()` is asked on
  **every** request. It returns a `ChatClientPrincipal` (the chat user, the token's scopes, a stable non-secret token id
  and, optionally, the context the token is bound to), or `null` for any token that is not a valid chat token now.
  `null` covers unknown, expired and revoked tokens, and tokens of another client family.
- Scope `chat:read` covers every read route, read marks included (Q-BD-8).
- Scope `chat:write` (2.5) opens the [write routes](#writes-25), together with `chat:read`, and only while the host turned
  them on (`client_api.writes: true`). ChatKit grants no scope: a token holds `chat:write` only when the host's resolver
  says so, so tokens approved for reading stay read-only.
- Scope `chat:support` (2.37) opens the [agents' inbox](#agents-inbox-237), together with `chat:read` (and `chat:write`
  for an agent's changes), only while the host turned on `client_api.support_agents` and only for a support agent.
  Grant it only to tokens approved for answering support.
- A disabled or anonymised account (the resolver returns `null`, or `ChatAccessPolicyInterface::isReachable()` is
  false) gets `401 invalid_token`: the client signs out (audit reason `account_inactive`).
- 2.9: a **permission lost after pairing** (valid token, active account, but the person may not use the chat now: a plan
  without the chat, a capabilities provider that denies the `chat` module) is not `null`: the resolver throws
  `Nowo\ChatKitBundle\ClientApi\ChatModuleForbiddenException` (with the token id, and the person's chat public id when
  known). Every route then answers `403` with
  `{ok: false, error: "module_forbidden", message: "Chat is not available for this account.", module: "chat"}`,
  `Cache-Control: no-store, private` and no `WWW-Authenticate`. The client keeps its token, refreshes what the person may
  use and hides the chat. The token's per-token budget is spent first (429 once spent), and the refusal is audited with
  reason `module_forbidden`. A resolver throws it only after it validated the token, so an unknown or revoked token is
  still `401` (no oracle). `POST logout` still signs such a token out: `204`, the token is revoked through the revoker
  (and `ChatClientLoggedOutEvent` dispatched when the exception names the token and the person), so it does not work
  again when the chat reopens. The `ok` key is ChatKit's house
  shape; `error`, `message` and `module` match TimeTrack's `module_forbidden`.

## Tenant (context)

The client names its tenant **explicitly on every request**, in the context header (`client_api.context_header`,
default `X-Chat-Context`; the host application uses `X-App-Context`). A key is 1–128 characters of `[A-Za-z0-9._:-]`, for example
`personal` or `org:<uuid>`.

- With a `context_policy`, the header is required, unless the token is bound to a context. `allows()` re-checks the
  person's membership on every request. `includes()` decides which conversations belong to the context: the others are
  left out of lists, and asking for one directly answers `404`.
- With a token bound to a context (`ChatClientPrincipal::$contextKey`), the header may be left out. If it is sent, it
  must name the same context.
- Membership is re-checked on every request for bound tokens too: `allows()` must still answer `true` for the bound
  context (audit ZBW-L3).
- **Only the policy filters conversations by context** (`includes()`). A token bound to a context while no
  `context_policy` is configured is therefore refused (`403 context_forbidden`, event reason `context_unverifiable`).
  ChatKit fails closed rather than serve every context to a token approved for one (audit ZBW-L1).
- Without a policy and without a bound context, a request that names a context is refused (`403 context_forbidden`).
  Nothing could check it. Without a policy, unbound tokens and no header, the API serves the person's whole chat:
  this is the host-without-tenants case.
- A `context_policy` requires `realtime_events: ids`, otherwise the container build fails (see [Realtime](#realtime)).
  So does 2.37's `client_api.agent_tickets_need_support`.
- The API never writes the person's web context (a "current organization" stored on the server).
- 2.24: the same policy can narrow the **web** chat lists (session API, dock and page) to the context the person chose
  in the host's header, through the optional `client_api.web_context_resolver`
  ([USAGE.md](USAGE.md#chatwebcontextresolverinterface-optional-224)). The client API is not affected by it.
  2.27: the session API then also answers the unread messages the web context hides in the person's other contexts
  (`hiddenUnreadMessages`, `hiddenUnreadContexts`) and `outsideContext` on a conversation opened outside it
  ([USAGE.md](USAGE.md#unread-in-other-contexts-and-the-switch-offer-227)); the client API answers are unchanged.
- The checked context is a request attribute (`ChatClientCall::ATTRIBUTE`, `_nowo_chat_client`). Host ports that need
  it can read it from the current request. It is never stored in a service.

## Routes

All paths are under `<prefix>/chat/v1`. All responses are sent with `Cache-Control: no-store, private`.

| Method and path | Answer |
|---|---|
| `GET me` | `{apiVersion, user, scopes, context, contexts, features, limits}`; 2.26: `preferences.sidebar` (`{collapsed, mode}`) only with `web_ui.sidebar.state_storage: person` |
| `GET conversations?archived=&closed=&cursor=&limit=&q=` (`closed` 2.18, same as `archived`; `q` 2.31) | `{conversations, nextCursor, unreadTotal, unreadTotalCapped}` |
| `GET conversations/{uuid}` | `{conversation}`, with `membersCount`, `permissions` and (2.6) `composerActions` |
| `GET conversations/{uuid}/messages?before=&after=&limit=` | `{messages, hasMore, readUpTo}` (oldest first) |
| `GET conversations/{uuid}/messages/{messageUuid}` | `{message}` |
| `GET conversations/{uuid}/messages/{messageUuid}/thread?before=&after=` | `{root, replies, hasMore, replyCount, readUpTo, following, webUrl}` (`webUrl` 2.18). Needs `message_menu.threads.enabled` (404 otherwise); a reply's uuid opens its root's thread |
| `POST conversations/{uuid}/read` `{messageId}` | `{ok, readUpTo}` |
| `GET realtime` | `{enabled, hubUrl, token, topic, expiresAt, events}` |
| `POST logout` (2.4.1) | `204`, no body. See [Logout](#logout) |
| `POST conversations/{uuid}/messages` `{text, cards?}` (2.5; `cards` 2.6) | `201 {message, replayed}` (`200` for a replay). See [Writes](#writes-25) |
| `POST conversations/{uuid}/messages/{messageUuid}/thread` `{text, cards?, attachments?}` (2.5; `cards` 2.6; `attachments` read since 2.14.1) | `201 {message, root, replayed}` (`200` for a replay) |
| `PUT` / `DELETE conversations/{uuid}/messages/{messageUuid}/reactions/{emoji}` (2.5) | `200 {reactions, replayed}` |
| `PATCH conversations/{uuid}/messages/{messageUuid}` `{text}` (2.5) | `200 {message, replayed}` |
| `DELETE conversations/{uuid}/messages/{messageUuid}` (2.5) | `200 {message, replayed}` (the tombstone) |
| `GET notifications/preview/{messageUuid}?level=none\|sender\|text` (2.11) | `{ok, level, messageUuid, conversationUuid, sender, place, text, attachments}`. See [Notification previews](#notification-previews-and-the-desktop-heartbeat-211) |
| `POST presence/desktop` `{notifications}` (2.11) | `{ok, notifications, ttlSeconds, intervalSeconds}` |
| `GET conversations/{uuid}/files?kind=&cursor=&limit=` (2.12) | `{files, nextCursor}`. See [Files, previews and link cards](#files-previews-and-link-cards-212) |
| `GET conversations/{uuid}/links?before=&limit=` (2.12) | `{links, hasMore, next}` |
| `GET conversations/{uuid}/unfurls?messages=<uuid,…>` (2.12; ≤ 50 uuids, 2.15) | `{unfurls: {messageUuid: [card]}, states: {messageUuid: [{url, status, reason?}]}}` |
| `DELETE conversations/{uuid}/messages/{messageUuid}/unfurls` (2.12, `chat:write`) | `{ok: true}` |
| `POST` / `DELETE conversations/{uuid}/mute` `{minutes?}` (2.13, `chat:write`) | `{ok, mutedUntil}`. See [Mute, members, references and mentions](#mute-members-references-and-mentions-213) |
| `GET conversations/{uuid}/members?q=` (2.13) | `{ok, members}` |
| `POST` / `DELETE conversations/{uuid}/close` (2.18, `chat:write`) | `{ok, closed}`. See [Close and reopen](#close-and-reopen-218) |
| `GET conversations/{uuid}/references?type=&q=` (2.13) | `{ok, types, references}` |
| `GET mentions?unread=&cursor=&limit=` (2.13) | `{ok, mentions, nextCursor}` (newest first) |
| `GET contacts?q=&limit=` (2.28) | `{contacts, truncated}`. See [Contacts and direct conversations](#contacts-and-direct-conversations-228) |
| `POST direct` `{userUuid}` (2.28, `chat:write`) | `201 {conversation}` when created, `200` when it existed |
| `POST conversations/{uuid}/messages/{messageUuid}/unread` (2.30) | `{ok, readUpTo}`. See [Card actions and read markers](#card-actions-and-read-markers-230) |
| `POST conversations/{uuid}/messages/{messageUuid}/thread/read` `{messageId}` (2.30) | `{ok, readUpTo}` (the thread cursor) |
| `GET conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}` (2.30) | `{card}` (the card's `reference` token) |
| `GET …/cards/{type}/{id}/actions/{action}/options` (2.30) | `{options, truncated}` |
| `POST …/cards/{type}/{id}/actions/{action}` `{value?}` (2.30, `chat:write`) | `{ok, notice, replayed, card}` |
| `GET search/messages?q=&conversation=&from=&after=&before=&link=&cursor=&limit=` (2.31) | `{messages, nextCursor}` (newest first). See [Search](#search-231) |
| `GET conversations/{uuid}/messages/{messageUuid}/info` (2.32) | `{mode, memberCount, readCount, readTimes, readers, editedAt, edits?}`. See [Message tools](#message-tools-232) |
| `GET conversations/{uuid}/messages/{messageUuid}/revisions` (2.32) | `{revisions: [{editedAt, body}]}` |
| `PUT` / `DELETE conversations/{uuid}/messages/{messageUuid}/save` (2.32, `chat:write`) | `{saved, replayed}` |
| `GET saved?cursor=` (2.32) | `{items: [{savedAt, conversation, message}], nextCursor}` (newest save first) |
| `GET conversations/{uuid}/pins` (2.32) | `{pins, canPin}` (latest pin first) |
| `POST` / `DELETE conversations/{uuid}/messages/{messageUuid}/pin` (2.32, `chat:write`) | `{pins, canPin, replayed}` |
| `GET conversations/{uuid}/messages/{messageUuid}/link` (2.32) | `{webUrl, path}` |
| `GET links/resolve?url=` (2.32) | `{conversation: {uuid, kind, title}, message}` |
| `GET person` (2.34) | `{status, autoReply, settings, sidebar, options}`. See [The person](#the-person-234) |
| `PUT person/status` `{status, text?, emoji?, clearAfter?}` (2.34, `chat:write`) | `{status, replayed}` |
| `PUT person/auto-reply` `{enabled, text, when, from?, until?, mentions}` (2.34, `chat:write`) | `{autoReply, replayed}` |
| `PATCH person/settings` `{<key>: <value>, …}` (2.34, `chat:write`) | `{settings, replayed}` |
| `PATCH person/sidebar` `{collapsed?, mode?}` (2.34, `chat:write`) | `{sidebar, replayed}` |
| `GET person/quick-replies` (2.34) | `{quickReplies}` |
| `POST person/quick-replies` `{title, body}` (2.34, `chat:write`) | `201 {quickReply, replayed}` |
| `PATCH` / `DELETE person/quick-replies/{id}` (2.34, `chat:write`) | `{quickReply, replayed}` / `{deleted, replayed}` |
| `POST conversations/close-read` (2.34, `chat:write`) | `{closed, replayed}` |
| `POST conversations/{uuid}/typing` (2.34, `chat:write`, no key) | `{ok, sent}` |
| `POST conversations/{uuid}/buzz` (2.34, `chat:write`) | `201 {message, replayed}` |
| `GET conversations/{uuid}/pinned-links` (2.35) | `{links, canManage, max}`. See [Links and composer](#links-and-composer-235) |
| `POST conversations/{uuid}/pinned-links` `{url, title?}` (2.35, `chat:write`) | `201 {link, links, canManage, max, replayed}` |
| `PATCH` / `DELETE conversations/{uuid}/pinned-links/{linkUuid}` (2.35, `chat:write`) | `{link, links, canManage, max, replayed}` / `{links, canManage, max, replayed}` |
| `GET link-previews?url=&url=` (2.35) | `{previews: {url: {title, subtitle, badge}}}` |
| `GET conversations/{uuid}/host-entries` (2.35, `client_api.host_entries`) | `{composerActions, menuSlots}` |
| `GET support/topics` (2.36, `client_api.support`) | `{topics, resumeAfterDays}`. See [Own tickets](#own-tickets-236) |
| `GET support/tickets` (2.36, `client_api.support`) | `{tickets}` (the person's own) |
| `POST support` `{context?}` (2.36, `chat:write`) | `201` / `200 {conversation, intake, replayed}` |
| `POST support/{uuid}/topic` `{topic}` (2.36, `chat:write`) | `{conversation, messages, replayed}` |
| `POST support/{uuid}/resume` `{draftUuid?}` (2.36, `chat:write`) | `{conversation, replayed}` |
| `POST support/{uuid}/status` `{status: "open"}` (2.36, `chat:write`) | `{conversation, changed, replayed}` |
| `GET support/inbox?status=&topic=&q=&limit=` (2.37, `client_api.support_agents`, `chat:support`) | `{tickets, counts}`. See [Agents' inbox](#agents-inbox-237) |
| `GET support/inbox/{uuid}` (2.37, `chat:support`) | `{conversation, ticket, requester, requesterTickets, supportContext, otherTickets}` |
| `GET support/agents` (2.37, `chat:support`) | `{agents, truncated}` |
| `POST support/inbox/{uuid}/status` `{status}` (2.37, `chat:write` + `chat:support`) | `{conversation, ticket, changed, replayed}` |
| `POST support/inbox/{uuid}/assign` `{assignee}` (2.37, `chat:write` + `chat:support`) | `{conversation, ticket, changed, replayed}` |
| `POST support/inbox/{uuid}/topic` `{topic}` (2.37, `chat:write` + `chat:support`) | `{conversation, ticket, changed, messages, replayed}` |

How the routes behave:

- **Conversation list.** It is sorted by newest activity first. `limit` is 1–100, 50 by default. `nextCursor` is opaque:
  keep following it until it is `null`. A page may hold fewer rows than `limit`, or none at all, when the rows it scanned
  were not visible. `unreadTotal` comes on the first page only and leaves out muted conversations. It is counted over the
  200 most recent conversations. `unreadTotalCapped: true` means more than 200 exist, so show it as "200+" (exactly 200
  answer `false`, 2.4.1). Later pages answer
  `null` for both. 2.28: a direct conversation without a message is in nobody's list, until its first message.
- **Message pages.** Without a cursor you get the newest page. `before=<id>` returns older messages and `after=<id>` is a
  catch-up page. Never send both. `limit` is 1–100, 30 by default.
- **Read marks.** The read cursor is capped at the conversation's newest message and never moves back. Two devices never
  lose an update, because the cursor row is locked. Read marks count against the person's action budget.
- **Unknown, foreign or out-of-context uuids** all answer `404`, never `403`.

## Message bodies

Message bodies are never HTML (Q-BD-16). Each body is `{format: "tokens/1", blocks: [...]}`, built from the stored
Markdown by the dock renderer's own rules. Render every string as a text node.

- Blocks:
  - `paragraph` and `quote` carry `tokens`;
  - `list` carries `ordered` and `items` (one token list per item);
  - `code` carries `text`.
- Tokens:
  - `text` (`text`, and `marks` with `bold`, `italic` or `strike`);
  - `break`;
  - `code` (`text`);
  - `mention` (`userUuid`, `name`);
  - `link` (`url`, `text`, `card`, plus `provider` on link cards). The URL is always `http(s)` or `mailto`;
  - `reference`.
- **References are filtered per reader (R2).**
  - A card the reader may open is `visible: true`, with `refType`, `id`, `typeLabel`, `icon`, `title`, `subtitle`,
    `badge`, `tone` and `url`. `url` is `null` when it is not a safe link.
  - Anything else is `{type: "reference", visible: false, text: "Content not visible"}`, with no type, id or title.
  - **2.6 typed cards** (spec 259) keep this shape, so a 2.5 client shows a chip. A visible card also has
    `card: {state, facts, actions}`: `state` is `open` or `locked`; `facts` are at most 4 `{label, value}`; `actions`
    are at most 5 (2.17; 3 before) `{key, label, kind, url, dialog}` with `kind` `open`, `request_access` or `host` and a same-origin
    path in `url` (a web page of the host: open it in a webview or the browser). `url` of the reference is `null`.
    Cards are rendered for the reader with the API scope and the request's context. Read `card` only when
    `me.features.cards` is `true`; unknown keys must be ignored.
  - **2.16 action kinds `post` and `select`** (host application spec 275) have an empty `url`: they run through the web dock's
    card action route only (session and CSRF). Show them read-only, or open the item another way.
  - **2.17 (host application spec 275 FR-017):** `actions` stays a **flat**, ordered list (no slot or menu field). The web dock
    shows the first 3 inline (2 on a narrow card) and the rest in a "More" menu; a client renders its own overflow the
    same way (keep the order). `post` / `select` actions the host's handler refuses for the caller are already left out.
  - References inside code are never resolved, and their titles are never shown.
- Deleted messages have `body: null` and (2.18) `deletedReason` `author` or `moderator` (see
  [Web links and deleted messages](#web-links-and-deleted-messages-218)). Bot and system lines are one translated
  paragraph.
- **2.16 bot cards** have `kind: "card"`, `author.uuid: null`, `author.bot: true`, `author.botKey` (the configured bot)
  and the bot's name and avatar, plus `cardRevision` (1, then one more per in-place update; the update arrives as
  `message_updated`). They are never `mine` and cannot be edited or deleted. Their body is the card's reference token.
- `mentionAll` is `channel` or `here` when the message carries a group mention, and is absent otherwise.
- Each message has `reactions`, a list of `{emoji, count, mine}` (`mine`: the reader reacted). A thread root has
  `thread: {count, lastReplyAt}` and a reply has `threadRootUuid`. Timeline pages hold no thread replies (read them
  through `…/thread`), except, 2.42, replies also sent to the conversation (`threadBroadcast: true`, see
  [Also send to the conversation (2.42)](#also-send-to-the-conversation-242)).
- 2.25: in a channel imported from another chat, `placeholder: true` marks a thread root whose original message was not
  imported: its `body` has no text and its `author` is nobody (`uuid` null). Show your own text ("Original message not
  imported"). The key is absent on every other message. Imported guests also have `author.uuid` null, with the source
  in `author.name` ("Ana (Other chat)"): when grouping consecutive messages, compare `author.name` when `uuid` is null.
  `readUpTo` is never below the imported history (all of it is read).
- 2.39 (**`author.name` is now nullable** in v1): a channel or system line (`kind: system`: "created the channel", a
  rename, a visibility change …) has `author.name: null`; its text says who did it, if anyone. Show no author name, initials or avatar for it. The same
  holds for `lastMessage.authorName` of a conversation, which also adds `system: true` for such a line.
- `previews` lists the reader's link previews: at most 3 per message and 30 per response. The host's
  `ChatLinkPreviewProviderInterface` is asked 10 URLs at a time, and anything it answers that was not asked is dropped.
  Only links typed by the author count, in messages and thread replies: never the actions of a typed card, a reference or a
  link card (2.29: the dock does the same).
- `lastMessage.preview` in the conversation list is plain text for the reader. A reference the reader may not open reads
  "Content not visible". A typed card of a secret type reads "🔑 Shared a secret" or, since 2.29, the generic line of its type
  ("🚨 Issue alert"), never its title; notification previews do the same, in the reader's own language.

## Writes (2.5)

Since 2.5.0 (the desktop client BD-3) a client can write. **Off by default**: the routes answer `404` until the host sets
`client_api.writes: true`, and then only for tokens holding both `chat:read` and `chat:write`. `me.features` tells a
client what this server offers (`send`, `threadReply`, `reactions`, `editOwn`, `deleteOwn`; `threadReply` also needs
`message_menu.threads.enabled`), so Desktop feature-detects instead of guessing.

| Write | Route | Rule (same as the web UI) |
|---|---|---|
| Send | `POST conversations/{uuid}/messages` `{text}` | `ChatVoter::SEND`: read-only channels (`ChatChannel::$readOnly`, `ChatChannelWritePolicyInterface`), blocked direct messages (`canWriteDirect()`), closed tickets → `403 read_only` |
| Thread reply | `POST conversations/{uuid}/messages/{messageUuid}/thread` `{text}` | SEND, then `ChatVoter::THREAD` (a shown text message of the main timeline) → `422 not_threadable`. A reply's uuid replies in its root's thread. `404` while threads are off. 2.14.1: `attachments` as on send (2.7–2.14.0 dropped them). 2.42: a member a host reply-only channel lets reply without posting rights writes text only: `attachments` → `403 read_only` (not checked for a replayed key) |
| Reaction | `PUT` / `DELETE …/messages/{messageUuid}/reactions/{emoji}` | SEND, then `ChatVoter::REACT` (no line, buzz or tombstone) → `422 not_reactable`. The emoji is URL-encoded UTF-8 (at most 64 bytes) and must be in `me.reactions.accepted` → `422 invalid_reaction` (also for bytes that are not UTF-8; the router may answer `404` first) |
| Edit own | `PATCH …/messages/{messageUuid}` `{text}` | SEND, then `ChatVoter::EDIT`: own message, within `limits.editWindowSeconds` (15 min), not a buzz or tombstone → `403 edit_forbidden` |
| Delete own | `DELETE …/messages/{messageUuid}` | `ChatVoter::DELETE`: own message within the window → `403 delete_forbidden`. One's own message that is already deleted answers its tombstone again |

- **The web send, not a copy of it.** Every write goes through `ChatService` (the dock's own path): Markdown normalised,
  `@[Name](uuid)` mentions resolved against the conversation's members (with the `@channel` / `@here` policy and budget),
  `#[Title](type:id)` references validated for the author, link cards checked, support status moved, the author's read
  cursor and everyone's unread counters, closed lists reopened, realtime (`ids` events), Web Push, the digest, the search
  index, the links panel, and the events (`ChatMessageSentEvent`, `ChatMentionEvent`, `ChatThreadReplyEvent`,
  `ChatMessageEditedEvent`, `ChatMessageDeletedEvent`) — exactly as when the person writes in the dock.
- **Lookups first.** The conversation must be visible to the token's person **in the request's context** (the context
  policy's `includes()`), and the message must belong to it; anything else is `404` (audited), never `403`.
- **Answers** are the same `Message` rows as `GET …/messages/{messageUuid}` (tokens, never HTML). Reactions answer the
  message's `{emoji, count, mine}` after the change, never who reacted.
- **Scopes before budgets.** A token without `chat:read` + `chat:write` is refused right after the per-IP and per-token
  budgets, before it spends the write, action or send budget, so a read-only device can never use up the person's dock
  send budget (audit ZCG-L2).
- **Audit.** After each write (and each replay) `Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent` is dispatched with the
  `action` (`send`, `thread_reply`, `reaction_add`, `reaction_remove`, `edit`, `delete`), `tokenId`, `userPublicId`,
  `conversationUuid`, `messageUuid`, `replayed`, `contextKey` and the `/24`–`/64` `ipPrefix`: never the token, the text or
  the emoji. A replay dispatches it again with `replayed: true`: deduplicate audit rows on it. Listeners must not throw:
  the write is already committed, and an exception would turn it into a `500` (the client's retry then replays).

### Request body

A write body is a JSON object (at most 48 KB: a 4000-character text fits even fully `\uXXXX`-escaped) with **one field, `text`** (a string; Markdown as in the dock; at most
`limits.textMaxLength` = 4000 characters after trimming). Any other field answers `422 unsupported_field` and nothing is
written: a field is never silently dropped.

**Typed cards (2.6, spec 259).** When `me.features.cards` is `true`, a send or a thread reply may carry
`cards: [{type, id}]` (at most 10, each object with exactly `type` and `id`, the reference grammar) next to `text`;
`text` may then be empty. Each card is appended after the text as its own paragraph (`#[…](type:id)`), and the host is
asked whether the person may share it here, with the client API scope (`api: true` and the token's context key): one
refused card refuses the whole write (`422 card_not_allowed`, nothing written). More than 10 cards in the text are
refused before the host is asked. A malformed field is `422 invalid_cards`; a type that is not a card type is `422 card_not_allowed`. The
`Idempotency-Key` covers the cards too (another card list under the same key is `422 idempotency_mismatch`). An edit
(`PATCH`) takes `text` only (`cards` is `422 unsupported_field`): the message keeps its cards as sent. A message with
cards is never forwarded. `GET conversations/{uuid}` lists `composerActions` (`key`, `label`, `icon`, `slash`) of the
host for a person who may write there; their dialogs are web pages, so Desktop builds its own flow (BD-4).

**Forward compatibility with 2.6 (spec 259).** 2.6 adds typed card references (secret cards, later attachments) as a new
optional field next to `text` (for example `cards: [{type, id}]`), advertised by `me.features.cards: true`. Because 2.5
refuses unknown fields, a 2.6 client talking to a 2.5 server gets a clear `422 unsupported_field` instead of a message
sent without its card. Clients send the new field only when `me.features.cards` is `true`; `text` keeps its name and
meaning, and a body with `text` only stays valid in every later v1 version.

### Idempotency-Key

Every write needs an `Idempotency-Key` header: a client-generated id of **this write** (a UUID v4/v7 fits; 1–80
characters of `[A-Za-z0-9_.:-]`). Missing: `400 idempotency_key_required`; malformed: `400 idempotency_key_invalid`.

- **Deduplicated per token and conversation** (the stored key is `client:` + a hash of the token id, the conversation uuid
  and the key; the dock refuses keys starting with `client:`, so its own keys never meet these, audit ZCG-I5), for 24 hours (`nowo:chat:purge` removes older keys). Another device of the same person, or another conversation,
  never collides.
- **2.28 `POST direct`** has no conversation yet: its key is scoped to the token alone, and a replay repeats the first
  status (`201` or `200`) without a `replayed` field.
- **The same key and the same request** (route, message, text or emoji) answer what the first one wrote, with
  `replayed: true` (send and thread reply: `200` instead of `201`) and **nothing written again**. Two attempts racing each
  other write once: the key is claimed in the write's own transaction; the second waits and replays.
- **The same key with another request** answers `422 idempotency_mismatch`, nothing written.
- **When to reuse a key.** Retry with the same key after a timeout, a lost connection, a `5xx`, `409` or `429`. Never
  reuse a key for a new write. A `4xx` other than `409`/`429` wrote nothing: fix the request and use a new key.
- **The `personal` retry.** A client that retries once in the `personal` context after `403 context_forbidden` (its
  organization refused) may keep the key: the refusal happens before anything is written. The conversation must then be
  in `personal` (direct messages and support are), otherwise `404`.
- Reactions and deletes are idempotent by themselves as well: setting a reaction one has, removing one one does not have,
  or deleting an already deleted own message changes nothing and publishes nothing.

### Write budgets

Writes spend the per-IP and per-token budgets, a **per-token write budget** of their own
(`client_api.limits.writes_per_token_per_minute`, default 30) and the person's budgets shared with the web UI: the action
budget for every write, plus the **send budget** (`limits.send_per_minute`, same key as the dock) for messages and thread
replies. A spent budget answers `429 rate_limited` with `Retry-After`; nothing was written, so retry with the same key.

## Logout

Since 2.4.1, `POST <prefix>/chat/v1/logout` signs the client out. Only `POST` is routed; any other method answers `405`.

- **It revokes the presented token only**, through the host's `ChatClientTokenRevokerInterface::revoke($bearer,
  $request)` (`client_api.token_revoker`). Other tokens, devices and web sessions of the person are never touched. The
  resolver must accept the token first; a token the resolver refuses (another client family included) never reaches
  the revoker.
- **Always `204` with no body**, also when the token was already revoked, has expired or is unknown. These cases are
  never told apart (no oracle), so a client may retry a logout freely, for example after a timeout. The only other
  answers are `401 invalid_token` when there is no usable Bearer token (header absent, blank, or a token longer than
  4096 bytes: the shape of the header, never the token; audit ZCB-I3), and `429 rate_limited`.
- **The per-IP budget and a per-token logout budget apply.** Unknown tokens spend the per-IP budget only. A still-valid
  token can get `429` when its own logout budget is spent, which an unknown token never gets; this tells nothing that
  `GET me` would not (audit ZCB-I1). The per-token logout budget (`per_token_per_minute`) has a key of its own,
  separate from the token's budget on the other routes, so read traffic with the same token (a copied token, a client
  in a reload loop) can never keep its sign-out at `429` (audit ZCB-L1). On `429` the token is not revoked yet: retry
  after `Retry-After`. The person's own read and action budgets are not spent.
- **A token the resolver refuses is not revoked.** The answer is the same `204`. Resolvers should refuse only for
  reasons of the token itself (unknown, expired, revoked, another family), or the host revokes a person's client tokens
  when it disables the account; a token refused for an account, IP or context reason would otherwise survive a logout
  (audit ZCB-I2).
- **No scope, context or account check.** A token without `chat:read`, a bound token whose membership is gone or the
  token of an account that can no longer use the chat may always be given up. The context header is ignored.
- **A failed revocation is never a success.** If the revoker throws (database down, lock conflict) the error
  propagates (`5xx`, or `409` when the host maps it), no event is dispatched, and the client retries.
- After the revoker returned, `Nowo\ChatKitBundle\Event\ChatClientLoggedOutEvent` is dispatched for the host's audit log,
  with the `tokenId`, the `userPublicId`, `revoked` and the `/24` or `/64` `ipPrefix`. It never carries the token. A
  logout with a token the resolver does not accept dispatches nothing. Two concurrent logouts of one token can both
  revoke (idempotently) and dispatch the event twice: deduplicate on `tokenId` if needed (audit ZCB-I4).
- **Without a token revoker** the route still answers `204`, but nothing is revoked: the client only forgets its token,
  which stays valid until it expires or is revoked in the host's UI. `me.features.serverLogout` is `false` then (and the
  event has `revoked: false`), so a client can tell the person to revoke the device in the web UI. Hosts that issue
  long-lived tokens should configure a revoker. This fail-open default is deliberate (audit ZCB-I5: the build does not
  fail without a revoker).

## Realtime

`GET realtime` returns the hub URL and a 15-minute subscriber token for the caller's **own** private topic only
(`/nowo-chat/users/<publicId>`).

- The token comes from the host's `ChatRealtimeTransportInterface`. A host can implement it with its own adapter over its
  Mercure hub. ChatKit signs nothing itself, unless its own `MercureChatRealtime` is the transport, as it is for the web
  UI today.
- `enabled: false` means the client polls.
- Treat events as hints and re-fetch through the API.
- **The stream is per person, not per context.** The topic carries events of every conversation the person is in,
  whatever context the client shows. Clients ignore events of conversations they did not get from the API in the
  current context, and re-fetch through the API, which applies the context.
- The profile option `realtime_events: ids` (Q-BD-13) keeps message content off the hub. **Hosts that use contexts must
  set it**: a `context_policy` with `full` fails the container build (audit ZBW-L2). **The stream is not narrowed by
  the token's scopes either**: `GET realtime` gives any `chat:read` token the person's topic, so a support agent's
  chatting token receives the events of every ticket the agent is a recipient of. With `full` those events carry the
  bodies of new ticket messages. 2.37: `client_api.agent_tickets_need_support` with `full` fails the container build
  too (audit ZOZ-v-L1); without that switch, `ids` is recommended for every host that has support agents using the
  client API. The web dock works with both settings. In `ids` mode the hub carries:
  - `message` / `message_updated`: `{conversationUuid, messageUuid, messageId, deleted}`, plus `threadRootUuid` for a
    thread reply and (2.42) `threadBroadcast: true` for one also sent to the conversation (sent to every member, not
    only the thread's followers). A reaction change is a `message_updated` hint, and so (2.8) is a typed card the host changed after it
    was posted (a call that ended): re-read the message and its `card` is rendered for the caller.
  - `thread`: `{conversationUuid, rootUuid, replyCount, lastReplyAt}`.
  - `read`: `{conversationUuid, userUuid, messageId}`; `typing`: `{conversationUuid, userUuid}` (no display name).
  - `status`: `{userUuid, status}` (no status text or emoji).
  - `channel_deleted` (2.40): `{conversationUuid, channelUuid}`, then `list`: the channel was deleted (spec 025).
  - The person's own `my_status` and `prefs`, which go to their own topic only.

  No message body, reference, author, display name or status text of **another** person reaches the hub (audit
  ZBW-L4). The person's own status (`my_status`: status, text, emoji, expiry) and preferences (`prefs`) still reach the
  hub, on their own topic only, so the hub operator can see them (audit ZBWv-I1). The default `full` keeps the 2.3
  payloads.

## Limits

These budgets come on top of the person's own budgets, which are shared with the web UI:

| Budget | Default | Key |
|---|---|---|
| per IP (IPv6 per /64), checked before the token | 300/min | `client_api.limits.per_ip_per_minute` |
| per token (by the principal's token id) | 60/min | `client_api.limits.per_token_per_minute` |
| the person's reads | 600/min | `limits.reads_per_minute` |
| the person's actions (read marks; 2.5: every write; 2.28: `POST direct`) | 240/min | `limits.actions_per_minute` |
| per token, writes only (2.5) | 30/min | `client_api.limits.writes_per_token_per_minute` |
| the person's sends (2.5: messages and thread replies, shared with the dock; 2.33: one per forward target) | 30/min | `limits.send_per_minute` |
| the person's notification previews (2.11; instead of the read budget) | 60/min | `client_api.limits.previews_per_person_per_minute` |
| the person's searches of people (2.28 `GET contacts`; instead of the read budget) | 60/min | `client_api.limits.contacts_per_person_per_minute` |
| the person's message searches (2.31 `GET search/messages`; instead of the read budget, **shared with the web search page and its JSON endpoint**) | 30/min | `limits.searches_per_minute` |
| per token, the desktop heartbeat (2.11; instead of the read budget) | 5/min | `client_api.limits.presence_per_token_per_minute` |
| the person's typing pings (2.34; instead of the action and write budgets, **shared with the dock**; over it the ping is dropped, not refused) | 30/min | `limits.typing_per_minute` |
| the person's buzzes (2.34; on top of the action budget, shared with the dock): one per conversation per interval, and per minute | 15 s, 10/min | `limits.buzz_interval_seconds`, `limits.buzz_per_minute` |

When a budget is spent, the API answers `429 rate_limited` with `Retry-After`. Limiters live in the framework's
rate-limiter cache pool. Share it across workers (for example in Redis).

- **60 per token per minute is the budget the audit accepted.**
  - Clients poll the list (every 30 s while open, 120 s in the background).
  - They fetch messages only for the open conversation, with `after=`.
  - They batch catch-ups after a realtime hint or a wake-up instead of one call per event.
  - They honour `Retry-After`.
  - A host may raise the budget (the host application: up to 120) with `client_api.limits.per_token_per_minute`.
- **The per-IP budget reads `Request::getClientIp()`.** Behind a reverse proxy, configure `framework.trusted_proxies`
  and `trusted_headers` for the API path. Without them every client shares the proxy's bucket. With an over-broad
  trusted range a client could rotate `X-Forwarded-For` (the per-token budget still applies). Audit ZBW-I5.

## Errors

Errors have the shape `{ok: false, error: <code>, request_id}`. Since 2.11 every answer of the client API (errors included) carries an `X-Request-Id` header, and every error body the same id as `request_id`: an incoming `X-Request-Id` of 8–128 characters `[A-Za-z0-9._-]` is kept, otherwise a random one is made. A client can send its own, so ids are correlation hints, not unique keys: the host's proxy should set or overwrite the header. 2.12: when the host registers nowo-tech/correlation-contract's `CorrelationIdProviderInterface` service, its current id is used instead (the client's header is then ignored), so `request_id` is the id of the host's own logs. `429` always carries `Retry-After` (seconds).

| Status | Codes |
|---|---|
| 400 | `invalid_context`, `context_required`, `invalid_cursor`, `invalid_limit`, `invalid_json`; 2.5 writes: `idempotency_key_required`, `idempotency_key_invalid`; 2.32: `invalid_url` |
| 401 | `invalid_token` (with `WWW-Authenticate`) |
| 403 | `insufficient_scope` (with `WWW-Authenticate`; writes name `chat:read chat:write`), `context_forbidden`; 2.9: `module_forbidden` (the resolver threw `ChatModuleForbiddenException`: valid token, chat closed to the person; `message`, `module: chat`, no `WWW-Authenticate`); 2.5 writes: `read_only`, `edit_forbidden`, `delete_forbidden`; 2.32: `history_forbidden`, `pin_forbidden`; 2.33: `forward_forbidden` (with `target`, and `reason` when the host's veto gave one); 2.34: `read_only` (buzz); 2.38: `feature_unavailable` (the host's client feature policy does not allow it here; `feature` names the feature when there is one, see [Client feature policy](#client-feature-policy-238)) |
| 404 | `not_found` (2.5: also every write route while `client_api.writes` is off) |
| 405 | a method the route does not take (for example `POST …/reactions/{emoji}`) |
| 409 | `unavailable` / `conflict` with `code` `CONFLICT_001` / `CONFLICT_002` (lock conflicts, see [CONCURRENCY.md](CONCURRENCY.md)); a write answered `409` wrote nothing: retry with the same key |
| 422 | 2.36: `topic`, `status`, `read_only`, `invalid_draft`, `invalid_page_context`; `invalid_message_id`; 2.5 writes: `unsupported_field`, `invalid_text`, `empty_text`, `text_too_long`, `invalid_link`, `invalid_reaction`, `not_threadable`, (2.42) `invalid_broadcast`, `broadcast_not_allowed`, `not_reactable`, `idempotency_mismatch`; 2.6: `invalid_cards`, `card_not_allowed`; 2.32: `not_savable`, `too_many_saved`, `not_pinnable`, `too_many_pins`; 2.33: `invalid_targets`, `invalid_comment`, `has_attachments`; 2.34: `invalid_status`, `invalid_auto_reply`, `invalid_setting`, `invalid_sidebar_state`, `invalid_quick_reply`, `too_many_quick_replies`, `buzz_direct_only` |
| 429 | `rate_limited` (with `Retry-After`); 2.34: `buzz_too_soon` |

Every refusal from the second step onwards, 404s included (reason `not_found`, audit ZBW-I2), dispatches `Nowo\ChatKitBundle\Event\ChatClientApiDeniedEvent` for the host's
audit log. The event carries the `reason` (the code; `account_inactive` for a disabled or anonymised account, answered 401;
2.9: `module_forbidden` for a permission lost after pairing, answered 403; 2.38: `feature_unavailable`, and
`feature_policy_failed` when the host's client feature policy threw), the `tokenId`, the
`userPublicId` and the client's `/24` or `/64` `ipPrefix`. The reason `context_unverifiable` marks a bound token
refused for lack of a context policy. It never carries the token, the raw header or a full IP.

## Worker mode and concurrency

The API keeps no request, user, token or tenant data in services (FrankenPHP worker mode, kernel reset false):

- the principal is resolved per request, and logout asks the host's revoker per request;
- the call lives in the request attributes;
- reference cards are memoised for the request only.
- 2.38: the client feature policy's answer is kept for the request only (a map keyed by the Request object, emptied by
  `kernel.reset` and at the request boundary) and travels on the call.

`ChatClientApiWorkerTest` serves two people in two contexts for 500 rounds on one kernel. A reference grant flips every
round, a token is signed out with `POST logout` half-way, and the test checks that memory stays flat. Read marks use the same locked,
monotonic write as the web UI.

2.5 writes keep nothing either: the key, the text and the call are locals of the request, and every write is
`ChatService`'s own unit of work (the conversation's row lock first, the `Idempotency-Key` claimed as its first
statement). `ChatClientApiWritesTest` writes 120 times on one kernel (two people, two tokens); `ConcurrentWritersTest`
races two worker processes on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 (CI): duplicate sends under one key (one message
per key), concurrent reactions of one person (never two rows) and two senders (read cursors and unread counters never
set back). See [CONCURRENCY.md](CONCURRENCY.md).

## Attachments (2.7)

While `me.features.attachments` is true (the host turned `attachments.enabled` on), see
[openapi/chat-client-v1.yaml](openapi/chat-client-v1.yaml) (1.4.0):

- `me.limits.attachments`: `maxBytes` (the largest file accepted now), `maxPerMessage`, `kinds`, `extensions`.
- Messages carry `attachments`: the **clean** files only, each `{uuid, name, extension, mediaType, kind, size, state,
  urls: {original}, expiresAt}`. `name` is user content: render it as text. The URL is signed for this token and
  context and expires after 5 minutes; ask `GET attachments/{uuid}` again for a fresh one.
- `GET files/{uuid}/original?e&s` downloads: send the Bearer token (and the context header) too — always (owner
  decision 2026-11-26): download with `fetch()` and show a blob URL, never a bare `<img src>` / `<video src>`; the signature binds
  the token id and the context, and access is checked again. 302 to a bucket URL valid 60 seconds, or the bytes (206 for
  a single `Range`). Every refusal is an empty 404.
- Uploads (BD-4; `chat:write`, `client_api.writes`, `Idempotency-Key` per token and conversation):
  `POST conversations/{uuid}/attachments` (multipart `file`) answers a draft (`state: uploaded`); only its uploader
  sees it until the scan ends (`clean`, `blocked` or `failed`; poll `GET attachments/{uuid}` or
  `GET conversations/{uuid}/attachments/drafts`, or listen to the `attachment` realtime event: ids and the state, to the
  uploader only). Then `POST conversations/{uuid}/messages` with `attachments: [uuid…]` (the text may be empty).
  Refusals: `403 attachments_not_allowed` (the host's attach policy, on upload and on send),
  `400 invalid_file|empty_file|invalid_file_name|content_encoding_refused`, `409 attachment_not_ready`,
  `413 file_too_large`, `415 file_type_not_allowed|type_mismatch`, `422 attachment_invalid|too_many_attachments|
  too_many_pending|idempotency_mismatch`, `429 rate_limited`, `503 storage_unavailable`, (2.12) `507 storage_full` (the host's plan storage is full).
- `DELETE attachments/{uuid}` removes a draft or a file of the caller's own message (edit window); 204, idempotent.
- A message with files cannot be forwarded in v1.

## Notification previews and the desktop heartbeat (2.11)

Push and realtime hints name a message by its ids only; a client fetches what it may show from the server, which checks
access **now** and applies the host's maximum.

### `GET notifications/preview/{messageUuid}?level=none|sender|text`

```json
{ "ok": true, "level": "sender", "messageUuid": "…", "conversationUuid": "…",
  "sender": "Ana García", "place": { "type": "channel", "name": "ops" },
  "text": null, "attachments": 0 }
```

- **Levels.** `none` < `sender` < `text`. `none` (the default, and any unknown value: never `400`) answers ids only:
  `sender`, `place`, `text` null and `attachments` 0. `sender` adds the author's display name and the place
  (`{type: "channel", name}`, `{type: "direct"}`, `{type: "support"}`). `text` adds the text as the caller may read it —
  at most 100 characters (grapheme clusters, the 100th an ellipsis when cut), #references the caller may not open as
  the neutral "not visible" placeholder, `null` for a message of files only — and `attachments`, the number of files
  (never their names).
- **2.42: `threadBroadcast: true`** at every level on a thread reply also sent to the conversation (absent otherwise):
  a click may open the conversation or the thread. The root's excerpt and author are never in the preview.
- **The effective level.** `level` in the answer is the stricter of the requested level and the host's maximum for the
  conversation, from `Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface::maximumFor($viewer,
  $conversation, $contextKey)` (default: no maximum). A client asking `text` where the maximum is `none` gets no sender,
  place or text.
- **The person's own choice.** When the caller turned their "message preview" setting off (the dock's notification
  settings, the same one the Web Push body honours), `text` is capped at `sender`: never their message text on a lock
  screen. The app-level `push_preview` switch is for ChatKit's Web Push body only and does not cap desktop previews;
  the host's maximum governs them.
- **Fields a level does not allow are present with `null`** (`attachments`: `0`), never absent: the shape of the answer
  is the same at every level.
- **`404`** when the message is unknown or deleted, the caller may not read its conversation now (membership and access
  checked at request time), the conversation is outside the request's context, or it is muted for the caller now (a
  muted conversation never previews). The five cases are indistinguishable: the same status and body
  (`{ok: false, error: "not_found", request_id}`), the same headers and the same audit event (reason `not_found`). For
  every message that exists (deleted ones too) the conversation's access and context are checked, and the caller's
  participant row (the mute) is read in every case. The queries are not identical for an unknown uuid, which skips the
  conversation checks. Only a preview that is shown reads more (the host's maximum, the caller's preview choice, the
  files).
- Scope `chat:read`. It spends a budget of its own per person (`client_api.limits.previews_per_person_per_minute`,
  default 60) instead of the person's read budget; the per-IP and per-token budgets apply as on every route.
- The same rules are a service, `Nowo\ChatKitBundle\Contract\ChatNotificationPreviewsInterface`: `preview($viewer,
  $messageUuid, $level, $contextKey)` (null = not shown) for a host that builds a browser notification from an ids-only
  Web Push, and `canRead($viewer, $messageUuid)` (readable now; mute does not matter) for a host that links one of its
  objects to a message.

### `POST presence/desktop` `{notifications: true|false}`

A desktop client sends it every 60 s while its chat notifications are on and not paused, and `false` at once when the
person turns them off or pauses them, and on disconnect and sign-out. Answer: `{ok: true, notifications, ttlSeconds:
120, intervalSeconds: 60}`.

- **Only this heartbeat counts.** Other client API calls and a realtime subscription never mark the desktop as
  notifying. `Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface::canShowNotifications($user, $contextKey)` is
  true while the person's last heartbeat **of that context** said `true` less than 120 s ago.
- **`false` always applies at once**, also a second after a `true`: it is never throttled into a no-op, and it spends no
  heartbeat budget (only the per-IP and per-token budgets of every route), so Web Push resumes immediately. A repeated
  `true` within 30 s of the last write answers the same `200` without writing.
- **Per person and per context.** The marker is kept per person and per context key (the request's context: the
  context header, or a bound token's context). A heartbeat in one context never answers for another, so presence in one
  organization never suppresses pushes of another. A heartbeat **without** a context (a host without contexts) counts
  only when the question has no context either; it never counts for every context.
- **Web Push dedupe.** With `push_desktop_dedupe: true` ChatKit's own Web Push skips a person while
  `canShowNotifications($user, $contextKey)` is true, with the conversation's context from the host port
  `Nowo\ChatKitBundle\Contract\ChatConversationContextInterface::contextKeyOf($conversation)` (default: none). A
  conversation without a resolvable context is asked without one, so only a heartbeat without a context suppresses its
  push (conservative). A host with its own push sender asks the port the same way. The desktop client deduplicates by
  message uuid otherwise.
- **Storage.** The default implementation keeps one timestamp per person and context in `presence_cache_pool` (a
  service id of a PSR-6 / Symfony cache pool; default `cache_pool`), expiring after 120 s. Every FrankenPHP worker,
  Messenger consumer and replica must share it (for example a Redis pool); the container build fails when the id is
  not a service or not a PSR-6 pool. Replace the alias of the interface to keep it elsewhere, or listen to
  `Nowo\ChatKitBundle\Event\ChatDesktopPresenceEvent` (token id, person, flag and context; never the token).
- Scope `chat:read`. Body exactly `{notifications: <bool>}` (anything else `422 invalid_notifications`, after the
  authentication checks). A `true` spends a budget of its own per token (`client_api.limits.presence_per_token_per_minute`,
  default 5; one a minute is expected) instead of the person's read budget.

### Web Push without text

`push_payload: ids` makes ChatKit's Web Push payload `{v: 1, kind: "chat.message", id: <message uuid>, url, tag}` (an
opaque `tag`, no title, body, sender or file name); the receiver fetches the preview. The default `full` keeps the
title and body payload.

## Files, previews and link cards (2.12)

`me.features` says what the server offers: `previews`, `filesTab`, `unfurls`, (2.14) `links` and (2.15) `unfurlRemove`.

- **`links` (2.14).** True exactly when `GET conversations/{uuid}/links` answers: `links.enabled` and
  `attachments.files_tab` are on, whether attachments are on or off (links come from message text). Hide the links tab
  when it is false instead of probing for a 404. `filesTab` keeps its 2.12 meaning: `GET conversations/{uuid}/files`
  is offered (attachments on and `files_tab`).

- **`threadAttachments` (2.15.2).** True exactly when a thread reply's `attachments` are accepted: attachments are on and
  `threadReply` is true (threads and the client API's writes on). 2.14.0 silently ignored them; 2.14.1 and later accept
  them. Show the attach button in a thread composer only when it is true.

- **Previews.** A file may carry `urls.preview` and `preview: {mode, width, height}`. `mode: frame` is a page without
  scripts: show it in a web view or `<iframe sandbox="">` (empty sandbox, no referrer); `mode: image` is an image.
  Download it like the original (Bearer token and context header; the URL is bound to them); every refusal is an empty
  404. Never offered for drafts or files that are not clean.
- **Files and links.** `GET conversations/{uuid}/files` lists the clean files of messages that are not deleted, newest
  message first, each with signed `urls` (and `messageUuid`, `createdAt`); `kind` filters, follow `nextCursor` until
  null (`400 invalid_cursor` / `invalid_kind`). `GET conversations/{uuid}/links` lists the links written in messages
  (`before` = the previous page's `next`). Same context checks as every route.
- **Link cards.** `GET conversations/{uuid}/unfurls?messages=a,b` answers the cards of up to 50 messages: `{url, title,
  description, siteName, image: {url, width, height} | null}`. Render everything as text, open `url` only when it is
  http(s); `image.url` is a path of the host (download it with the token like any other host URL). The author removes
  a message's cards with `DELETE conversations/{uuid}/messages/{messageUuid}/unfurls` (`403 unfurl_forbidden` for
  anyone else); a `message_updated` hint follows new or removed cards.
- **2.15: when to stop asking.** The answer also has `states`: for each requested message, the state of each link that
  may get a card (the first `unfurls.max_per_message` plain links, in text order): `{url, status: "ready"}` (its card
  is in `unfurls`), `{url, status: "pending"}` (not fetched yet) or `{url, status: "none", reason: "refused" | "removed"}`.
  `none` is terminal: `refused` means the host's fetcher gave no card (or the message never gets one, for example a
  bot message), `removed` means the author removed the previews. Stop polling a message once none of its links is
  `pending`. A deleted message maps to `[]`; unknown uuids are absent.
- **2.15: at most 50 messages per call.** More than 50 distinct uuids in `messages` answer `400 too_many_messages`
  (2.12 to 2.14 silently answered the first 50). Split the list.
- **2.15: `me.features.unfurlRemove`.** True when *Remove preview* is offered (unfurls on, the client API's writes
  on, and the token holds `chat:write`); the DELETE route answers from the same two values. With writes off, a member of the conversation gets
  `403 feature_disabled` (a read token is enough) and anybody else the uniform 404; hide the action instead of
  probing.

## Mute, members, references and mentions (2.13)

The web UI's mute, member search and #reference search, and a mentions feed, for the desktop client. `me.features` says
what the server offers: `mute` (writes on), `members`, `references` (the host has reference providers), `mentions`.
Every route checks the conversation as the others do (ChatVoter::VIEW for the token's person, then the context policy's
`includes()`; anything else `404`), and none answers more than the web UI does.

| Route | Route name | Scope | Rule (same as the web UI) |
|---|---|---|---|
| `POST conversations/{uuid}/mute` `{minutes?}` | `nowo_chat_api_v1_mute` | `chat:write` | Mutes for the caller only: `minutes` 1–`limits.muteMaxMinutes` (525600), or until they unmute without it (`mutedUntil` `9999-12-31T23:59:59+00:00`). Another field: `422 unsupported_field`; a bad `minutes`: `422 invalid_mute` |
| `DELETE conversations/{uuid}/mute` | `nowo_chat_api_v1_mute` | `chat:write` | Unmutes (`mutedUntil: null`); unmuting a conversation one never joined writes nothing |
| `GET conversations/{uuid}/members?q=` | `nowo_chat_api_v1_members` | `chat:read` | The people who may read it now, without the caller, whose name contains `q` (at most 80 characters, case insensitive), sorted by name, at most `limits.membersMax` (20). Presence follows the caller's own presence setting |
| `GET conversations/{uuid}/references?type=&q=` | `nowo_chat_api_v1_references` | `chat:read` | Without `type`: the commands offered here. With `type` (a key, or `*`) and `q`: the items every person of the audience may open (the caller, and the other person of a direct conversation; a project channel keeps its project's items). Spends the person's reference budget (`limits.references_per_minute`, the web UI's key): `429` + `Retry-After`. `url` is a same-origin path or an `http(s)` URL, else `null`. `404` (no budget spent) while the host has no reference provider: `me.features.references` is `false` then |
| `GET mentions?unread=&cursor=&limit=` | `nowo_chat_api_v1_mentions` | `chat:read` | See below |

- **Mute is a write.** It needs `chat:write` and `client_api.writes` (`404` otherwise), and spends the per-token write
  budget and the person's action budget. It is idempotent by itself, so it takes no `Idempotency-Key`: a retry mutes
  again from now. One transaction under the conversation's row lock, as the web UI (REQ-RUNTIME-003): a lock conflict
  answers `409 CONFLICT_001` with `Retry-After` and wrote nothing. After the commit the caller's other tabs and
  devices get a `list` hint, and `ChatClientApiWriteEvent` is dispatched with the action `mute` or `unmute` (no message
  uuid). A muted conversation keeps its own unread count, leaves `unreadTotal`, gets no Web Push and is left out of
  group mentions (a direct @mention still counts).
- **Mentions feed.** The messages that mention the caller (their @mention, and a `@channel` / `@here` they received),
  newest first by mention time. Each row is `{id, unread, createdAt, readAt, conversation, message}`: `conversation` is
  the row of `GET conversations` (its `archived` and `mutedUntil` included) and `message` the row of the timeline
  (tokens, references and previews for the reader, signed file URLs). The rules are those of `GET conversations`: the
  conversations the person may read now that the request's context includes. Deleted messages are left out, and thread
  replies while threads are off. `?unread=1` lists unread mentions only. `limit` is 1–100, 30 by default; follow
  `nextCursor` until it is `null`. A page may hold fewer rows than `limit`, or none, when the rows it scanned were not
  visible; the cursor is the feed's own (`400 invalid_cursor` for a conversation cursor). Mentions are read when the
  conversation is read past them (`POST conversations/{uuid}/read`).
- Attachment metadata in message payloads (name, size, mime, signed link) exists since 2.7 (`attachments` on every
  message row); nothing was needed for it.

## Close and reopen (2.18)

`POST conversations/{uuid}/close` closes the conversation in the caller's own list and `DELETE` reopens it: the web
UI's `POST|DELETE conversations/{uuid}/archive`, through the same service (`ChatService::archive()`, the caller's
participant row only, under the conversation's lock). Nothing is deleted and the other members keep it open. List the
closed ones with `GET conversations?closed=1` (same as `archived=1`); each row has `archived`.

- Needs `chat:write` and `client_api.writes` (`404` otherwise); `me.features.close` says whether it is offered. It
  spends the per-token write budget and the person's action budget. Idempotent by itself: no `Idempotency-Key`.
- Same access as reading the conversation in the request's context: a foreign, out-of-context or unknown uuid answers
  the same `404` and writes nothing. A token without `chat:write`: `403 insufficient_scope`.
- After the commit the caller's other tabs and devices get a `list` hint, and `ChatClientApiWriteEvent` is dispatched
  with the action `close` or `reopen` (no message uuid).

## Web links and deleted messages (2.18)

For the desktop client's "Open in the browser" and its deleted-message placeholders.

- **`webUrl`** is an absolute `http(s)` URL into the host's web UI, or `null`:
  - each conversation row (`GET conversations`, `GET conversations/{uuid}`, the `conversation` of a mention): the
    conversation;
  - each message row (timeline, `GET …/messages/{messageUuid}`, thread pages, write answers, the `message` of a
    mention): the message (a thread reply points into its root's thread);
  - `thread.webUrl` on a thread root, and `webUrl` of `GET …/thread`: the thread panel (`null` while threads are off).

  The host builds it through `Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface` (the host application: its Messages page
  for that conversation, plus a message or thread anchor). It is only asked for what the caller may open in the
  request's context: anything else answers the same `404` as an unknown uuid and never reaches the resolver. The
  default resolver answers nothing, so every `webUrl` is `null` until the host aliases its own. A URL that is not
  absolute `https:` / `http:` with a host (or that carries credentials, whitespace or more than 2048 bytes) is dropped,
  and a resolver that throws gives `null` (logged by class name only). The page behind the URL checks access again.
- **`deletedReason`** on each message row and on `lastMessage` of a conversation row: `author` (the author deleted it),
  `moderator` (someone else removed it; the web UI reads "Removed by a moderator") or `null` (not deleted). It is the
  explicit form of `deleted` + `moderated`, which stay. The moderator is never named or identified, because the web UI
  never names them either: there is no `removedBy`.
- **`lastMessage.mine`** (since 2.4) is `true` when the caller wrote the last message, so a deleted one reads "You
  deleted this message" in the list, as in the web UI.

## ChatKit-owned channels (2.19)

Spec 010; routes keyed by the channel uuid (confirmed with the host application on 2026-12-15). They exist only when
`me.features.channelManagement` is `true` (`channels.enabled` and `client_api.writes`); otherwise **every route below
answers `404 not_found`**. `me.features.channelCreate` says whether the caller may create a channel in the request's
context now; when it is `false`, `POST channels` answers `403 create_forbidden`.

**Links both ways.** Every conversation row (`GET conversations`, `GET conversations/{uuid}`, the web JSON API too)
carries `channel`: `{uuid, visibility, archived, myRole}` for a ChatKit-owned channel, `null` for a host channel, a
direct or a support conversation. Every channel payload carries `conversationUuid`.

**Access on every request.** Each route checks the token's context (`contextOf(scope)` must equal it) and that the
caller may see the channel (a member, or public and in its scope) on every call, before the body is read. A channel the
caller cannot see (private, archived private, out of context, unknown uuid) answers the same audited **`404
not_found`**, never `403`, on every route: uuids cannot be probed. `403` only comes for a channel the caller can see
but may not change.

**A host sidebar (2.23, PHP only).** A host that draws the person's channels on every page load reads them with
`ChatChannelsInterface::channelRefsFor($user)`: a `list<ChatChannelRef>` with `key`, `uuid`, `conversationUuid`,
`name`, `visibility`, `archived`, `unread` (the conversation list's unread count) and `mentioned` (an unread message
mentions the person). The same channels as `channelsFor()` (archived ones included, group membership too), in a
constant number of queries whatever their number; no member count and no permissions (open the channel with `GET
channels/{uuid}` for those). There is no client API route for it: clients use `GET conversations`. Host code only:
it has no client context filter (every scope of the person); for a client bound to one context, keep the channels
whose scope `contextOf()` maps to that context.

| Route | Scope | Answer | Errors (besides `401`, `429`, `404 not_found`) |
|-------|-------|--------|---------|
| `GET channels/scopes` | `chat:read` | `{scopes: [{key, default, canCreate, canCreatePublic}]}` (only scopes of the context; `canCreatePublic` since 2.22) | — |
| `POST channels` (`Idempotency-Key` required) | `chat:write` | `201 {channel, replayed: false}`; replay `200 {…, replayed: true}` (2.19.1: `404` once the creator can no longer see the channel) | `400 idempotency_key_required` / `idempotency_key_invalid`, `403 insufficient_scope` / `create_forbidden` / `limit_reached` / `visibility_forbidden` (2.22), `409 name_taken` (`details.similarTo`) / `idempotency_conflict` (in flight), `422 idempotency_mismatch` (same key, other body) / `invalid_body` / `invalid_name` / `description_length` / `invalid_visibility` / `invalid_members` / `invalid_group` / `invalid_role` / `too_many_rules` / `scope_required` (`details.scopes`: the context's scopes only; `403 create_forbidden` when none of them allows a create) / `unknown_member` / `member_not_allowed` |
| `GET channels/{uuid}` | `chat:read` | `{channel}` | — |
| `PATCH channels/{uuid}` `{name?, description?, visibility?, version?}` | `chat:write` | `{channel}` | `403 insufficient_scope` / `manage_forbidden` / `visibility_forbidden` (2.22: to public where not allowed), `409 name_taken` (`details.similarTo`, 2.39: `details.archived` when an archived channel holds the name; both only when the actor can see that channel) / `channel_conflict` (stale `version`) / `archived` (2.19.1: unarchive first), `422 invalid_*` / `description_length` |
| `POST` / `DELETE channels/{uuid}/archive` | `chat:write` | `{channel}` (archive / unarchive for everyone) | `403 insufficient_scope` / `manage_forbidden` |
| `POST channels/{uuid}/leave` | `chat:write` | `{ok: true}` | `403 insufficient_scope` / `manage_forbidden` (no rule of their own), `409 last_admin`, `422 leave_through_group` |
| `GET channels/{uuid}/members?after=&limit=` | `chat:read` | `{rules: [ChannelRule], next}` | — |
| `POST channels/{uuid}/members` `{members: {people, groups}}` (`Idempotency-Key` required) | `chat:write` | `{added: [ChannelRule], unchanged: [ruleId], replayed}` (2.19.1: a replay writes nothing; `unchanged` lists the requested rules the channel holds now) | `400 idempotency_key_*`, `403 insufficient_scope` / `manage_forbidden`, `409 archived` / `idempotency_conflict`, `422 idempotency_mismatch` / `invalid_members` / `invalid_group` / `invalid_role` / `too_many_rules` / `unknown_member` / `member_not_allowed` |
| `DELETE channels/{uuid}/members/{ruleId}` | `chat:write` | `{ok: true}` (one's own rule: a leave) | `403 insufficient_scope` / `manage_forbidden`, `409 last_admin` |
| `POST channels/{uuid}/members/{ruleId}/role` `{role}` | `chat:write` | `{rule}` | `403 insufficient_scope` / `manage_forbidden`, `409 last_admin`, `422 invalid_role` / `not_a_person` |
| `GET channels/people?scope=\|channel=&q=` | `chat:read` | `{people: [{uuid, name, initials, avatarUrl}]}` (host-owned `peopleFor()`) | `403 manage_forbidden` (with `channel=`) |
| `GET channels/groups?scope=\|channel=&q=&parentType=&parentId=` | `chat:read` | `{groups: [ChatGroupView]}` (project, then its roles) | `403 manage_forbidden` (with `channel=`), `422 invalid_group` |

The writes spend the per-token write budget and the person's action budget. Shapes: `docs/openapi/chat-client-v1.yaml`.

**2.47 — imported direct conversations and moderators.** The `channel` object and the channel rows carry `kind`
(`channel` or `imported_direct`). On an `imported_direct` channel every write route above except `leave` (and the
removal of one's own rule) answers **`409 imported_direct_locked`** to a member, and `404 not_found` to anyone else,
moderators included; its `permissions` are all `false` but `leave`. A moderator who is not a member of a private
channel gets `403 manage_forbidden` on `POST channels/{uuid}/members` and on `PATCH channels/{uuid}` to `public`
(`permissions.addMembers` / `permissions.makePublic` are `false`).

### Explore and join (2.21)

Offered with the other channel routes (`me.features.channelExplore`, same value as `channelManagement`).

**2.22 — explorable scopes and the public rule.** When the host narrows the *explorable* scopes, `GET channels` lists
public channels only of those scopes (the caller's own channels are still listed whatever their scope), and
`POST channels/{key|uuid}/join` and `GET channels/{uuid}` answer the same audited `404 not_found` for a public channel
outside them that the caller is not a member of. When the host allows no public channel in a scope, `POST channels`
with `visibility: public` (the default) and `PATCH channels/{uuid}` to `public` answer **`403 visibility_forbidden`**;
`GET channels/scopes` says so per scope with `canCreatePublic`, and the `channel` object with `permissions.makePublic`.
Clients send `visibility: private` where `canCreatePublic` is `false`, and offer no *Make public* when `makePublic` is
`false`. Row fields and the join answer are unchanged. `DELETE channels/{uuid}/archive` (unarchive) of a public
channel where the caller may no longer make channels public answers the channel with `visibility: private`: it comes
back private.

**2.22.1 — the contract, point by point.**

1. **A PATCH is all or nothing.** `PATCH channels/{uuid}` that renames (or describes) the channel and also asks for
   `visibility: public` where the host allows no public channel answers `403 visibility_forbidden` and saves nothing:
   the name, the description and the visibility stay as they were, with no timeline line, no change event and the
   same `version`. The client keeps its edits and may resend them without `visibility` (or with `private`).
2. **`permissions.makePublic`** says whether the caller may set the visibility to `public` *now*. It is only
   meaningful on a private channel: `false` where the host allows no public channel in its scope. On a channel that
   is already public it is the same as `permissions.manage`, whatever the host rule: a PATCH that keeps the
   visibility it already has asks nothing and is never refused for it (making it private is always allowed to whoever
   may manage it).
3. **`visibility_forbidden` carries no `details`**: the body is `{ok: false, error: "visibility_forbidden",
   request_id}`. A `POST channels` without `visibility` is a public channel (the default), so in a scope where the
   host allows no public channel (`canCreatePublic: false`) it answers `403 visibility_forbidden` and creates nothing.
4. **Members keep their channels.** A member of a channel in a scope that is not one of their explorable scopes still
   finds it in `GET channels` (`joined: true`) and opens it with `GET channels/{uuid}` (`200`), and reads and writes
   in it as before. Only someone who is not a member gets the audited `404 not_found` (for `GET channels/{uuid}` and
   the join), and does not find the channel in `GET channels`.

| Route | Scope | Answer | Errors (besides `401`, `429`, `404 not_found`) |
|-------|-------|--------|---------|
| `GET channels?q=&cursor=&limit=` | `chat:read` | `{channels: [{key, name, description, membersCount, membersCountCapped, joined, canJoin, uuid, conversationUuid, visibility, archived}], nextCursor}` | `400 invalid_cursor` |
| `POST channels/{key\|uuid}/join` (`Idempotency-Key` required) | `chat:write` | `{conversation}` (the object of `GET conversations/{uuid}`) | `400 idempotency_key_required` / `idempotency_key_invalid`, `403 insufficient_scope`, `409 not_member` (a replay after leaving) / `idempotency_conflict`, `422 idempotency_mismatch` |

- **Which channels.** The public, unarchived ChatKit-owned channels of the caller's scopes in the request's context,
  plus the caller's own channels there, private and archived ones included (`joined: true`, `canJoin: false`). A
  private channel is never listed to someone who is not a member, moderators included. Host channels are listed only
  when the host implements the optional `ChatChannelDiscoveryInterface`: after ChatKit's, read only (`canJoin: false`,
  `uuid: null`).
- **No host veto.** Joining a public channel needs no admin and no host decision beyond the person's scopes
  (`scopesOf()`) and reachability (`isReachable()`): keep a channel private to control who enters.
- **Row fields (all part of the contract, always present).** `key`, `name`, `description` (or `null`),
  `membersCount`, `membersCountCapped`, `joined`, `canJoin`, and for a ChatKit-owned channel `uuid` (lower-case),
  `conversationUuid` (always set: the conversation to open once joined), `visibility` (`public` / `private`) and
  `archived` (`true` for an archived channel of the caller's). A host row (discovery port) has `uuid`,
  `conversationUuid` and `visibility` `null` and `archived: false`.
- **`canJoin` with `joined`.** When `joined` is `true`, `canJoin` is always `false`: clients ignore `canJoin` then and
  offer *Open*. When `joined` is `false`, `canJoin` says whether *Join* is offered.
- **Order, search, pages.** By the name's look-alike skeleton, then id. `q` (at most 100 characters) matches the name
  and the description on the same skeleton (case, accents, separators and homoglyphs folded: `design` finds a
  description written `dеsign` with a Cyrillic `е`). `limit` 1–50 (default 50). A page reads at most 500 channels, so
  it may hold fewer rows than `limit`, or none, with a `nextCursor`: follow it until it is `null`.
- **`membersCount`** counts the people who read the channel now (reachable, in its scope, groups resolved through the
  host). At most 1000 candidates are examined per channel (memoised for the request): when more are left,
  `membersCountCapped` is `true` and `membersCount` is a lower bound (show it as "1000+"). A host row's count is
  clamped to 1000 the same way. **`canJoin`** is the `channel.join` decision: public, unarchived, in one of the
  caller's scopes, not a member yet, reachable.
- **Join.** The channel is named by its uuid (lower-case, as listed; an upper-case uuid is not a channel and answers
  `404`) or by its URL-encoded key (`channel%3A<uuid>`); native clients should use the uuid. Already a member (in person or through a group): the same answer, nothing written. Private (not a member), archived,
  out of the context, unknown and look-alike keys (`CHANNEL:…`, a trailing space) answer the same audited `404
  not_found`, never `403`. A retry with the same `Idempotency-Key` (scoped to the token and the channel) replays and
  answers the state now: still a member, the same answer; left since the first join, `409 not_member` (send a new key
  to join again); two
  joins racing on the same channel are serialised on the channel row (a lock timeout answers `409 CONFLICT_001` with
  `Retry-After`, as every write). A join writes a "joined" system line, dispatches `ChatChannelChangedEvent` (`joined`,
  origin `client_api`) and `ChatClientApiWriteEvent` (`channel_join`, `replayed` on a replay or a no-op).

## Message origin (2.20)

A message written through an agent carries `origin` (e.g. `"mcp"`, set once when it was sent) and, after an edit made
through an agent, `editedOrigin`. Both are absent otherwise, so a 2.19 client sees no change. Both follow
`^[a-z][a-z0-9_-]{0,31}$`. Show them as a label ("via agent"); never base a decision on them: the server sets them from
the host's code, and the client API's own writes (`POST .../messages`, thread replies, `PATCH`) never set an origin.

## Contacts and direct conversations (2.28)

Find a person and open a direct conversation. Show the entry while `me.features.contacts` is `true`, and the action to
write to somebody new while `me.features.openDirect` is `true` (it also needs the writes on and `chat:write`). Both
depend on the context of the request: ask `me` again after switching. While a feature is `false` its route answers the
audited `404 not_found`; when that is depends on the host ([below](#in-the-host-application)).

### `GET contacts?q=&limit=`

```json
{
  "contacts": [
    {
      "uuid": "0198…", "name": "Luis", "initials": "L", "avatarUrl": null,
      "source": "group", "via": "Design", "email": null, "conversationUuid": null
    }
  ],
  "truncated": false
}
```

- Only people the caller may write to now, never the caller, in the host's order. `q` is trimmed and cut at 80 characters
  (empty: the host's default list). `limit` is 1–30 (`me.limits.contactsMax`), 20 by default; anything else is
  `400 invalid_limit`. There is no cursor.
- **In a context** the people, their `source` and their `via` come from the host's `ChatContextDirectoryInterface` only.
  An existing conversation never adds a person to the answer. Without a context they come from
  `ChatDirectoryInterface::contactsFor()`, as in the web picker.
- `email` is `null` unless another row of the same answer has the same name or a look-alike one (case, accents, spacing,
  homoglyphs and invisible characters are ignored).
- `conversationUuid` is the direct conversation with that person **once it holds a message**, when the caller may see it in
  this context. It is `null` for both people while the conversation is empty, the one who opened it included: `null` does not
  mean that none exists.
- `truncated` is `true` when more people match than were returned. The server reads at most 100 candidates of the host's
  directory per request, so it is also `true` when there are more candidates than that: ask for a longer search text.
- Each search spends the person's own budget for it (`client_api.limits.contacts_per_person_per_minute`, 60) instead of the
  read budget; over it, `429 rate_limited` with `Retry-After`. Wait until the person stops typing before searching.

### `POST direct` `{"userUuid": "…"}`

- Answers `{"conversation": {…}}`, the object of `GET conversations/{uuid}`: **201** when this request created the
  conversation, **200** when it existed. There is one conversation per pair: of two requests racing each other one answers
  `201` and the other `200`, with the same uuid. A `200` therefore tells the caller that somebody of the pair had opened it,
  also when it is empty.
- `conversation.subtitle` is `""` until the first message. After it, it is the other person's e-mail (when the host gives one),
  as on every route that answers a direct conversation.
- `Idempotency-Key` is required. A replay answers as the first time (same status) after checking access again; the same
  key for another person answers `422 idempotency_mismatch`. Replaying after the conversation was deleted answers `404`.
- **One `404 not_found`**, audited with `ChatClientApiDeniedEvent`, for a missing, malformed or unknown `userUuid`, the
  caller's own, a person the caller may not write to and a person outside the context. Nothing is written, and the key
  stays unused. With `client_api.writes` off the route is `404` too.
- Another field in the body answers `422 unsupported_field`; a body that is no JSON object `400 invalid_json`.
- A pair that already has a conversation follows the rule of `GET conversations/{uuid}`: it opens wherever the caller
  may see it, also where a new one could not be opened.
- **Nobody is told.** No message is sent, nothing is published and no push goes out. The empty conversation is in nobody's
  `GET conversations` until its first message, and `GET contacts` does not name it: keep the uuid of the answer. To get back
  to it, send `POST direct` again (with a new key): it answers the same conversation with `200`.
- Dispatches `ChatClientApiWriteEvent` (`open_direct`).

### In the host application

| Host | `GET contacts` and `POST direct` are offered |
|---|---|
| without a `context_policy` | with `client_api.contacts: true` (off by default) |
| with a `context_policy` | once `Nowo\ChatKitBundle\Contract\ChatContextDirectoryInterface` is aliased to its service ([USAGE.md](USAGE.md#chatcontextdirectoryinterface-optional-228)); nothing else to set |
| any, with `client_api.contacts: false` | never |

`POST direct` also needs `client_api.writes: true`.

## Card actions and read markers (2.30)

The first step of client parity with the web dock. Every route below calls the dock's own services and checks, for the
token's person: the conversation through `ChatVoter::VIEW` and the host's context policy, the message matched byte for
byte in it, then the same rule as the web. The token's scopes come on top. Unknown, foreign and out-of-context ids are one
audited `404 not_found`, as everywhere in this API.

### Turning card actions on

`client_api.card_actions` is **off by default**. A handler written for the web may rely on the web session or on the
organization open in it; turn the switch on once every `ChatCardActionHandlerInterface` works from the scope alone
(`ChatCardScope::$api` is `true` through the client API and `$contextKey` names the request's context; the viewer,
conversation, kind and channel are the ones the dock passes). **`$contextKey` may be `null`**: with no `context_policy` and
a token not bound to a context there is no request context. A handler that would fall back to "the organization open in
the session" gets no session through the API: a tenant-scoped handler must refuse (`isAllowed()` false) when
`$scope->api && $scope->contextKey === null`, instead of falling back.

`me.features.cardActions` is `true` only with the switch on, a handler, `client_api.writes` on and a token holding
`chat:write`. While it is `false`, **no card the client API answers lists a `post` or `select` action** (messages, threads,
mentions, writes and the card route alike); links (`open`, `request_access`, `host`) stay. While it is `true` the web's
rule applies: an action is listed when the host's handler allows it to the reader, as in the dock. In a read-only channel
too: the dock asks only that the person may read the conversation, the host's handler decides.

### One card's current state

`GET conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}` (`chat:read`, the read budget, `me.features.cards`)
answers `{"card": {…}}`: the card's `reference` token exactly as the message body holds it for the caller, rendered now in
the request's context. Fetch it after a `message_updated` hint, or before acting on an old card. A card the caller may not
see answers the audited `404`, exactly like a card the message does not hold (outside code), a deleted message, a bot or
system line, or a bot-only type outside its bot's message (the body shows such a card as the neutral placeholder, without
type or id). A card that became hidden: show the placeholder.

### Running an action

- `GET …/cards/{type}/{id}/actions/{action}/options` (`chat:read`, the read budget) answers the options of a `select`
  action after the checks of a run: `{"options": [{"value": "m-1", "label": "Ana"}], "truncated": false}`. At most 100
  options (values up to 64 characters, labels up to 80); `truncated` is `true` when the host offered more. `404` while
  `me.features.cardActions` is `false` for the token.
- `POST …/cards/{type}/{id}/actions/{action}` (`chat:write`, `Idempotency-Key` required) runs a `post` (empty body or `{}`)
  or a `select` (`{"value": "…"}`). It spends the person's action budget (shared with the dock) and the token's write
  budget. The key is scoped to the token and the conversation: a retry with the same key answers `replayed: true` without
  a second run; the same key for another request is `422 idempotency_mismatch`.
- The answer is `{"ok": true, "notice": "Resolved", "replayed": false, "card": {…}}`. `card` is the card **now** (on a
  replay too, not the one of the first call), or `null` when the message no longer shows it to the caller (no longer
  holds it, or the caller may no longer see it).
- Refusals keep the dock's codes: `403 card_action_forbidden` (a card the caller sees does not offer the action now, or
  the host refused it; a card the caller may not see is the `404` of a card the message does not hold, here and on the
  dock), `422 card_action_invalid_value` (not one of the options, a value for a `post`, a value that is
  not a string), `422 card_action_failed` (the host's handler failed; the key is released and a retry runs). A `403` or
  `422` carries `card`, so an old card corrects itself; a `404` carries none. `400 invalid_json` for a body that is no
  JSON object (or over 1 KB), `422 unsupported_field` for another field.
- `401` without a valid token, whatever the switch says; then `404` while the switch or the writes are off and
  `403 insufficient_scope` for a token without `chat:write`.
- Dispatches `ChatClientApiWriteEvent` (`card_action`, the card's message; never the card id, the action or the value),
  after a run and after a replay. The host's handler and `ChatCardUpdatesInterface::changed()` run as for the dock: every
  reader's card is signalled with `message_updated` (after a run that ran; a replay changed nothing and signals nothing).

### Mark unread and thread read

- `POST conversations/{uuid}/messages/{messageUuid}/unread` (`me.features.markUnread`) moves the caller's read cursor to
  just before the message, as the dock's "Mark unread from here": `{"ok": true, "readUpTo": 41}`. Not on the caller's own
  message or an imported one, and only with `message_menu.mark_unread` on; anything else is the audited `404`. The receipts
  other people see do not move.
- `POST conversations/{uuid}/messages/{messageUuid}/thread/read` `{"messageId": 57}` (`me.features.threadRead`) moves the
  caller's read cursor of the message's thread (a reply's uuid names its root's thread): never back, never past the newest
  reply. Answers `{"ok": true, "readUpTo": 57}`, the cursor after the call. `422 invalid_message_id` for a missing or
  non-integer `messageId`; `404` while threads are off.
- Both need `chat:read` only and work with `client_api.writes` off, as `POST conversations/{uuid}/read`: they change the
  reader's own state. They spend the person's action budget. The cursor rows are locked or moved in one guarded statement,
  so two devices at once never lose an update.

## Search (2.31)

Search messages, conversations and people **in the request's context**, with the web dock's own rules. Show the message
search while `me.features.search` is `true`; filter the conversation list while `me.features.conversationSearch` is
`true`; search people with `GET contacts` while `me.features.contacts` is `true`.

### `GET search/messages`

```json
{
  "messages": [
    {
      "uuid": "0198…", "threadRootUuid": null,
      "conversation": {"uuid": "0197…", "kind": "direct", "title": "Luis"},
      "author": {"name": "Luis", "publicId": "u-12"},
      "createdAt": "2026-12-22T10:11:12+00:00",
      "snippet": "The invoice for March is ready",
      "segments": [{"text": "The ", "mark": false}, {"text": "invoice", "mark": true}, {"text": " for March is ready", "mark": false}]
    }
  ],
  "nextCursor": "czEuNDI"
}
```

- **The web's search, narrowed.** The route runs the web's message search itself (`search.enabled`, spec 002): the same
  permission filter in SQL (direct conversations of the person, their own tickets or every ticket for a support agent,
  the channels the host lists and still allows now), the retention window, only `text` and `auto` messages, never a
  deleted one, the text the person sees (reference titles they may not open never match, the old text of an edited
  message is gone), and every row checked again. Then each conversation goes through the client API's rule: `ChatVoter::VIEW`
  for the token's person and the host's context policy. A client never finds a message the person cannot find on the
  web; in a context it finds the web's messages of that context only. Thread replies are found; `threadRootUuid` names
  their root.
- **Off:** while `search.enabled` is off the route answers the audited `404 not_found` and `me.features.search` is
  `false`. There is no separate switch: a host that wants no search in clients turns web search off.
- **Query.** `q` is required: `search.min_query_length` (2) to `search.max_query_length` (200) characters after trimming,
  else `400 query_too_short` / `query_too_long`. Words must all appear (prefixes match on MySQL, MariaDB and PostgreSQL full
  text; `%`, `_` and `!` are plain characters). Filters as on the web: `conversation` (a conversation uuid), `from` (`me` or
  a person's public id), `after` and `before` (`YYYY-MM-DD`, both days included; any other value is ignored, as on the web),
  `link=1` (only messages with a link).
- **Rows.** The web's JSON rows plus `segments`, the excerpt split with the searched words marked. Everything is plain
  text: escape it. Typed cards in the excerpt are rendered as in every client API answer (the API scope and the request's
  context), so a card the host shows on the web only is the neutral placeholder here. `author` is `null` for a removed author. `origin` only on a message written through an agent.
- **Pages.** `limit` 1–50 (default `search.page_size`, 20), else `400 invalid_limit`. Newest first. Follow `nextCursor`
  until it is `null`; it is opaque (`400 invalid_cursor` for anything else, a conversation or mentions cursor included). A
  page may hold fewer rows than `limit`, or none, with a cursor: the server reads at most five batches of `limit`
  candidates per request. Conversations outside the request's context are left out before any read (a support agent's
  tickets one by one, see below). There is no offset, no total and no count.
- **Budget.** The token's budget and the IP budget as every route, and instead of the read budget the person's search
  budget, **the same one as the web search** (`limits.searches_per_minute`, 30), spent only once the token's scope and
  the context are accepted and search is on: web tabs and every client of the person
  share it. Over it, `429 rate_limited` with `Retry-After`. Search when the person stops typing or presses Enter.
- **Audit.** A refusal dispatches `ChatClientApiDeniedEvent` (ids only), as on every route. A search dispatches no event,
  as the other reads; the query text is never logged, stored or sent in an event by ChatKit. `q` travels in the URL of a
  GET, so keep the query string of `search/messages` (and of the web's `/chat/api/search`) out of your access logs,
  proxies and Symfony's request log (the router logs `request_uri` at info level).

### Conversations and people

- **Conversations.** `GET conversations?q=` keeps the rows whose `title` or `subtitle` holds the text, ignoring case, as
  the dock's search box does with its list. `q` is trimmed, at most 100 characters (`400 query_too_long`), plain text.
  Paging, `nextCursor` and `unreadTotal` are those of the list without `q`: a page may hold fewer rows than `limit`, or
  none; follow `nextCursor`. Only conversations of the request's context are listed, so only they are found.
- **People.** `GET contacts?q=` (2.28, [above](#contacts-and-direct-conversations-228)) is the web picker's search of the
  people the caller may write to in the context. Nothing new in 2.31.

### What a search never tells

- A filter naming a conversation of another tenant or context, a conversation the person cannot read, an unknown uuid,
  a person who writes only in other contexts or nobody at all: the same `200` with the same empty page as a filter that
  matches nothing. No `404`, no `403`.
- What is searched is fixed before any message is read: the channels, direct conversations and own support tickets of
  the person that the request's context includes (the newest 2,000 direct conversations and tickets; older ones are
  not searched through the client API). Messages of the person's other contexts are never read, so a word found only
  there answers the same bytes as a word found nowhere, with every filter (`from`, `after`, `before`, `link`), and no
  cursor or timing depends on them.
- No count or total anywhere.
- `nextCursor` carries a message id (`s1.<id>`, base64url). It may point just past a message the page read but did not
  show (a row whose visible text lacks the words); that message is in the context. The id is the installation's message
  id: two cursors taken apart show roughly how many messages were written in between (by everyone).
- What remains for a **support agent**: the agent may read every ticket, so tickets are narrowed one by one, not before
  the read. For an agent's token bound to a context, an empty page with a cursor, the cursor's id and the response time
  can show that tickets of other contexts match the query and filters (at least 5 × `limit` of them). Never a ticket the
  agent cannot read on the web.
- Timing: each request reads at most five batches of `limit` candidate rows. Working out what is searched costs time
  that grows with the person's number of conversations, not with the query.

## Message tools (2.32)

What the web dock offers for one message: message info, edit history, save for later, pins, and links. Every route
calls the dock's own service and check for the token's person: the conversation through `ChatVoter::VIEW` and the host's
context policy, the message matched byte for byte in it, then the dock's rule. Unknown, foreign and out-of-context ids
are one audited `404 not_found`. Reads need `chat:read` and spend the read budget; writes need `chat:write`,
`client_api.writes` on (`404` otherwise) and an `Idempotency-Key`, and spend the person's action budget (shared with the
dock) and the token's write budget. Forward is [2.33](#forward-233).

| `me.features` | `true` when |
|---|---|
| `messageInfo` | `message_menu.message_info` is on (`GET …/info`) |
| `editHistory` | `message_menu.edit_history` is on (`GET …/revisions`, and `edits` in the info) |
| `saved` | `message_menu.save` is on (`GET saved`) |
| `save` | `saved`, `client_api.writes` on and the token holds `chat:write` (`PUT` / `DELETE …/save`) |
| `pins` | always (`GET conversations/{uuid}/pins`) |
| `pin` | `client_api.writes` on and the token holds `chat:write`; who may pin in a conversation: `canPin` of `GET …/pins` |
| `messageLinks` | always (`GET …/link`, `GET links/resolve`); `webUrl` needs the host's resolver |

### Message info

`GET conversations/{uuid}/messages/{messageUuid}/info` answers exactly the dock's message info:

```json
{
  "mode": "people", "memberCount": 2, "readCount": 1, "readTimes": true, "editedAt": null,
  "readers": [
    {"uuid": "u-12", "name": "Luis", "initials": "L", "avatarUrl": null, "read": true, "readAt": "2026-12-22T10:12:00+00:00"},
    {"uuid": "u-14", "name": "Bea", "initials": "B", "avatarUrl": null, "read": false, "readAt": null}
  ],
  "edits": [{"editedAt": "2026-12-22T10:15:00+00:00"}]
}
```

- **Who may ask.** The dock's rule (`ChatVoter::INFO`): `message_menu.message_info` on, a text message that is not
  deleted, the caller's own message (a moderator — a support agent outside direct conversations — any message), every
  message with `own_messages_only: false`. Anything else is the audited `404`, as on the web.
- **What it shows.** The same as the web, nothing more: the people who may read the conversation now, without the
  author; a ticket's requester sees only the agents who read the ticket, never the roster. Above
  `per_person_max_members` people only the counts (`mode: counts`, `readers: []`). `readAt` only when read times are on
  and both the caller and that reader share them (reciprocal), and never a time stored before the reader last turned
  sharing back on. `edits` only while edit history is on.

### Edit history

`GET conversations/{uuid}/messages/{messageUuid}/revisions` answers `{"revisions": [{"editedAt": "…", "body": {…}}]}`,
newest first (at most `message_menu.edit_history.max_revisions`). `body` is a message body of tokens (see
[Message bodies](#message-bodies)), rendered now for the caller with the client API's scope and the request's context:
a #reference they may not open is the neutral placeholder, and a card lists no `post` / `select` action. The web answers
`text` and `html`; the client API never answers HTML. The author, moderators and whom the host's
`ChatHistoryPolicyInterface` allows may read it; another reader of the message gets `403 history_forbidden`, as on the
web. `404` while edit history is off and for a deleted message.

### Save for later

- `PUT conversations/{uuid}/messages/{messageUuid}/save` saves, `DELETE` removes it from the caller's list. Both
  answer `{"saved": true|false, "replayed": false}` (`saved`: the state now). Idempotent: saving a saved message changes
  nothing; one person never has two rows for one message (unique key), even from two devices at once. The
  `Idempotency-Key` makes a retry after a lost answer a replay, so it never undoes a later change from another device.
- `PUT` follows the dock's rule (`ChatVoter::SAVE`: a text message of a conversation the caller may read; a line, a
  bot message or a tombstone is the audited `404`). `DELETE` takes any message of a visible conversation, deleted ones
  too. `422 too_many_saved` over `message_menu.save.max_per_user` (a soft cap). `404` while `message_menu.save` is off.
- `GET saved?cursor=` lists the caller's saved messages, newest save first, 30 per page:
  `{"items": [{"savedAt": "…", "conversation": {"uuid": "…", "kind": "channel", "title": "#Acme"}, "message": {…}}],
  "nextCursor": "YjEuNDI"}`. `message` is a message row as everywhere in this API. Follow `nextCursor` until it is
  `null`; a page may hold fewer rows, or none, with a cursor. Another list's cursor is `400 invalid_cursor`.
- **Lost access.** Only messages of conversations the caller may see **now, in the request's context** are listed;
  deleted messages never. A saved message of a conversation the person left or lost, or that the request's context
  leaves out, is hidden, not removed: it comes back when the access does (the web keeps it the same way). It cannot be
  removed through `DELETE …/save` meanwhile (`404`), as on the web.

### Pins

- `GET conversations/{uuid}/pins` answers `{"pins": [message, …], "canPin": true}`: the conversation's pinned messages,
  latest pin first (at most 50; deleted messages never). `canPin` is the dock's rule — both people of a direct
  conversation, the agents in a ticket, in a channel whom the host's `ChatPinPolicyInterface` allows (nobody without
  one) — and `false` for a token without `chat:write` or while writes are off.
- `POST conversations/{uuid}/messages/{messageUuid}/pin` pins, `DELETE` unpins; both answer `{pins, canPin, replayed}`.
  A pin posts the "pinned a message" line and every reader's pinned bar refreshes, as on the web. `403 pin_forbidden`
  for whom may not pin here; `422 not_pinnable` for a line, a bot message, a tombstone or a thread reply; `422
  too_many_pins` over `max_pins` (a soft cap). Idempotent: pinning a pinned message changes nothing, and two pins of one
  message at once post one line (the message is read again under the conversation's row lock).

### Links

- `GET conversations/{uuid}/messages/{messageUuid}/link` answers `{"webUrl": "https://…", "path": "/chat/…?message=…"}`
  for a message that is not deleted (`404` otherwise, as the dock's "Copy link"). `webUrl` is the same as the message
  row's ([Web links](#web-links-and-deleted-messages-218); `null` without the host's resolver). `path` is ChatKit's
  full-page chat at the message, root-relative (what the dock copies; `null` when the host did not import the page
  routes).
- `GET links/resolve?url=<link>` tells a client which message a chat link names, so it can open it natively:
  `{"conversation": {"uuid": "…", "kind": "direct", "title": "Luis"}, "message": {…}}`. A link resolves when it is the
  message's `webUrl` for this caller in this context (the exact string), or ChatKit's full-page chat path with
  `?message=<uuid>` (with any origin, or none). The link must contain the message uuid: the `message` query parameter is
  tried first, then up to four uuids found in it. Anything else — another kind of link, a message the caller may not
  read or outside the request's context, an unknown uuid — is the audited `404`: open the link in the browser then. A
  deleted message answers its tombstone (the conversation still opens). `400 invalid_url` without `url`, over 2048
  bytes or with control characters. Links to a conversation or a thread without a message are not resolved (open them in
  the browser). A link without any uuid answers the same `404` without the denial event.
- **Clients:** call `links/resolve` only for links from the chat's own origin or that carry `?message=<uuid>`; never send
  every link a person clicks (the URL goes to the server). The answer names a message the caller may read; it does not
  make the original URL trusted: keep opening that URL with the usual care, and open the resolved message natively.
- **Hosts:** the link travels in the query string; keep the `links/resolve` query string out of access logs (log the
  path only).

### Events and concurrency

Writes dispatch `ChatClientApiWriteEvent` `save`, `unsave`, `pin` or `unpin` (the message's ids; after a run and after a
replay); the dock's own events and realtime signals follow unchanged. Save is a savepoint insert on the unique
`(user, message)` key; pin and unpin read the message again under the conversation's row lock. Every key is claimed as
the first statement of the write's unit of work. See [CONCURRENCY.md](CONCURRENCY.md).

## Forward (2.33)

The dock's "Forward" (`message_menu.forward`): copy a text message to up to `message_menu.forward.max_targets`
conversations or people, with an optional comment. The client API calls the dock's own forwarder (`ChatForwarder`) with
the dock's rules, and adds the request's context on **both sides**: the source and every target must be in it. Forward
takes content out of one conversation, so the source is checked as a read and every target as a write.

| `me.features` | `true` when |
|---|---|
| `forward` | `message_menu.forward` is on, `client_api.writes` is on and the token holds `chat:write` (both routes) |

`me.limits.forwardMaxTargets` is the most targets of one forward (`message_menu.forward.max_targets`, 5 by default;
runtime settings may change it), present only while `forward` is `true`.

### `GET forward-targets?q=`

`{"targets": [{"conversationUuid": "…", "contactUuid": null, "kind": "channel", "title": "#Acme", "initials": "A", "avatarUrl": null}]}`:
where the caller may forward to now, in the request's context, at most 30 rows (the dock's picker):

- the caller's conversations (the 50 most recent, as the dock; 500 scanned in a context, then narrowed; a direct
  conversation without a message is left out, as in the conversation list) that are visible
  in the request's context and where the dock's rule allows a forward (`ChatForwarder::mayForwardInto()`: the caller may
  read and write there, so no read-only or archived channel, no blocked direct conversation, no closed ticket; a ticket
  only for a support agent);
- with `q` (at most 80 characters, case-insensitive, on the title as the caller sees it), also people for a direct
  conversation (`conversationUuid: null`, `contactUuid` set, `kind: "direct"`): only while `me.features.contacts` is
  `true` in this context, the people `GET contacts` would offer here and the dock's rule allows
  (`ChatForwarder::mayForwardTo()`), without the people already listed by their direct conversation (a person whose
  direct conversation holds no message yet is offered here; the forward writes into that conversation).

`chat:read` with the read budget; with a non-empty `q`, the person's contacts budget instead (as `GET contacts`). `404`
while `me.features.forward` is `false`. The list is a picker, not a promise: the forward checks every target again.

### `POST conversations/{uuid}/messages/{messageUuid}/forward`

```json
{"targets": [{"conversationUuid": "…"}, {"contactUuid": "u-14"}], "comment": "FYI"}
```

Header `Idempotency-Key`. `chat:write`, the person's send budget once per target (as the dock) plus the action and
write budgets. Answers `201` (a replay of the key `200`):

```json
{"messages": [{"conversation": {"uuid": "…", "kind": "channel", "title": "#Acme"}, "message": {…, "forwarded": {…}}}], "replayed": false}
```

one row per target, in the order sent (the same target twice is forwarded once); `message` is the copy as every message
row of this API. The comment, when given, is posted first in each target as the caller's own message and is not in the
answer (it arrives with the conversation's messages).

- **The source.** The conversation and the message as every message route (the conversation visible in the request's
  context, the message matched byte for byte in it), then the dock's rule (`ChatVoter::FORWARD`): forward on, a text
  message — not a line, a bot message, an import placeholder or a tombstone — and, from a support ticket, only with
  `message_menu.forward.from_support`. Anything else is the audited `404 not_found`.
- **Each target.** `{"conversationUuid": "…"}` — a conversation visible to the caller **in the request's context**; or
  `{"contactUuid": "<public id>"}` — a person the caller may write to in the request's context (the rule of `POST direct`:
  `me.features.contacts` `true` here, the host's `ChatContextDirectoryInterface` in a context; an existing direct
  conversation must be visible in the context). An unknown, foreign or out-of-context target is the audited `404
  not_found` (no index: the same answer as an unknown id). Then the dock's checks, unchanged: write rights there
  (`403 forward_forbidden` with `target`, the index of the refused target in `targets`), the host's
  `ChatMessageForwardingEvent` veto (`reason` when the listener gave one) and `ChatForwardPolicyInterface`.
- **All or nothing.** Every target is checked before anything is written, and every copy (and comment) is written in
  one unit of work: one refused target refuses the whole forward and nothing is written, as on the web. There is no
  partial success to report. A direct conversation opened for a person is removed again when the forward writes nothing.
- **What is copied.** The text, as the dock copies it: mentions become plain names (nobody is notified as mentioned),
  `@channel` / `@here` plain words, #reference tokens stay (each reader sees what they may open; a reference the
  forwarder may not open loses its title). The copy remembers its source; a reader sees the source named (the
  `forwarded` field of the row) only while they may read it.
- **Files and cards are never forwarded.** A message with files answers `422 has_attachments`; a message with typed
  cards `422 card_not_allowed` (the dock's rules since 2.6 and 2.7). No file reference, signed URL or card is copied, so
  a forward never gives the target's members access to the source's files.
- **Caps and codes.** `422 invalid_targets`: `targets` missing, not a list, empty, more than `forwardMaxTargets`, or
  an entry that is not exactly one of `{conversationUuid}` / `{contactUuid}` with a string. `422 invalid_comment`
  (not a string), `422 text_too_long` (the comment over `textMaxLength`), `invalid_link`, `card_not_allowed` (a typed
  card in the comment); `422 unsupported_field` for any other body field; `400 invalid_json` (a body over 48 KB or not
  a JSON object), `idempotency_key_required`, `idempotency_key_invalid`; `422 idempotency_mismatch` for a key reused
  with another body; `429 rate_limited`; `404` while `me.features.forward` is `false`.
- **Replays.** The key is scoped to the token, the request's context and the source conversation. A retry with the same
  key and body is checked again like a first request (lost access answers `404` or `403`), then answers the first
  forward's copies with `replayed: true` and writes nothing.
- **Races.** In the forward's unit of work, after the target conversations are locked, the source message is read again
  under a shared row lock: a source deleted meanwhile answers `404 not_found` and nothing is written (two forwards of
  one message never wait for each other). A ChatKit-owned target
  channel is read again under a shared lock on its channel row taken before the conversation locks (the house order:
  channel, then conversation): one archived meanwhile answers `403 forward_forbidden` with its index. Rights that the
  host decides (channel membership through its provider, blocks, ticket status) are checked before the unit, as for a
  send.

Writes dispatch one `ChatClientApiWriteEvent` `forward` per copy (the target conversation and the copy's uuid; after a
run and after a replay). The dock's own `ChatMessageForwardingEvent` (before) and `ChatMessageForwardedEvent` (after the
commit, not on a replay), realtime and Web Push follow unchanged.

## The person (2.34)

What the web dock lets a person change about themselves: their status, the automatic reply, quick replies, chat
settings, the sidebar state; plus typing, "Close all read" and buzz. Every route acts on **the token's person only**:
no route takes a person id, and nothing reads or writes another person's settings. Each one calls the dock's own entity
rules (`ChatUserSettings`, `ChatQuickReply`) with the dock's lengths, counts and allowed values, and the dock's realtime
signals follow unchanged (the person's other tabs and devices apply the change).

| `me.features` | `true` when |
|---|---|
| `person` | always (`GET person`) |
| `status`, `autoReply`, `settings` | `client_api.writes` on and the token holds `chat:write` (`PUT person/status`, `PUT person/auto-reply`, `PATCH person/settings`) |
| `quickReplies` | ChatKit's quick replies are in use (`GET person/quick-replies`) |
| `quickReplyWrite` | `quickReplies`, writes on and `chat:write` (`POST`, `PATCH`, `DELETE person/quick-replies…`) |
| `sidebarState` | `web_ui.sidebar.state_storage: person`, writes on and `chat:write` (`PATCH person/sidebar`) |
| `closeRead` | writes on and `chat:write` (`POST conversations/close-read`) |
| `typing` | writes on and `chat:write` (`POST conversations/{uuid}/typing`) |
| `buzz` | writes on and `chat:write` (`POST conversations/{uuid}/buzz`; who may buzz where: the dock's rule below) |

`me.limits` (always): `statusTextMaxLength` (80), `statusEmojiMaxLength` (16), `autoReplyMaxLength` (500),
`quickRepliesMax` (50), `quickReplyTitleMaxLength` (80), `quickReplyBodyMaxLength` (2000), `sidebarStateMaxKeys` (20),
`typingPerMinute` (`limits.typing_per_minute`).

**Writes.** Every write here needs `client_api.writes` (`404` otherwise) and `chat:write` (a token without it:
`403 insufficient_scope`, with `WWW-Authenticate`), spends the person's action
budget (shared with the dock) and the token's write budget, and takes an `Idempotency-Key` — except typing, which is
ephemeral (see below). The key is scoped to the token, the request's context and the route. A retry with the same key
and body writes nothing and answers the state **now** with `replayed: true` (a quick reply created by the first request:
that quick reply), so a retry after a lost answer never undoes a later change made on another device. `422
idempotency_mismatch` for a key reused with another body. Bodies are JSON objects of at most 32 KB (`400 invalid_json`
otherwise); any field the route does not know is `422 unsupported_field`. Each write dispatches
`ChatClientApiWriteEvent` (after a run and after a replay) with the action named below; the person's own state has no
conversation, so its `conversationUuid` is `""`.

**Global or per context.** The dock keeps one row of settings per person, not one per tenant: status, automatic reply,
chat settings, quick replies and the sidebar state are **the same in every context** (one person, one status), and a
change through the client API in one context is a change everywhere, as on the web. Only the routes that touch
conversations follow the request's context: "Close all read", typing and buzz act only on conversations visible in it.
A context-bound token is therefore **not a tenant boundary for the person-wide state** (status, automatic reply,
settings, quick replies, sidebar keys): a token bound to one context reads and changes the same state the person has
everywhere, exactly as the web dock does.

### `GET person`

```json
{
  "status": {"status": "busy", "text": "In a meeting", "emoji": "📅", "expiresAt": "2026-12-22T11:00:00+00:00"},
  "autoReply": {"enabled": false, "text": "", "when": "status", "from": null, "until": null, "mentions": false},
  "settings": {"sound": "pop", "sounds": {"message": "pop", "mention": "chime", "buzz": "buzz", "support": "ding"},
    "volume": 80, "backgroundOnly": false, "buzz": true, "buzzOpenWindow": true, "openOnMessage": false,
    "sendKey": "enter", "pushPreview": true, "presence": true, "push": false, "emailDigest": true, "shareReadTimes": true},
  "sidebar": {"collapsed": {"recent": true}, "mode": "recent"},
  "options": {"statuses": ["available", "busy", "away", "dnd", "invisible"], "clearAfter": ["never", "30m", "1h", "2h", "4h", "today", "week"],
    "autoReplyWhen": ["status", "range"], "sounds": ["none", "pop", "…"], "sendKeys": ["enter", "ctrl_enter"],
    "settingKeys": ["soundMessage", "…"], "sidebarModes": ["recent", "unread"],
    "sidebarKeys": ["recent", "conversations", "projects"]}
}
```

The caller's own state, as their dock shows it (a status that expired reads `available`, without text). `sidebar` is
`null` unless `web_ui.sidebar.state_storage: person`. `chat:read`, the read budget. 2.38: `options.sidebarKeys` lists
the section keys `PATCH person/sidebar` accepts for the person now (`recent`, `conversations` and the host's
collapsible sections, as the host's section providers give them for this person; `[]` without the sidebar).

### `PUT person/status` `{status, text?, emoji?, clearAfter?}`

The dock's status menu: `status` one of `options.statuses` (`dnd`: no sounds, buzz or push; `invisible`: offline to
everyone), `text` at most 80 characters, `emoji` at most 16 characters without letters, digits or spaces, `clearAfter`
one of `options.clearAfter` (`never` by default). Blank text or emoji clears it; a control character drops it, as the
dock. Answers `{status, replayed}`. `422 invalid_status` for anything else. Who sees it is the web's rule, unchanged:
the person's direct contacts get the change live (an `invisible` person is offline to them, without text); someone who
hides their own presence sees nobody's (reciprocal). The status is one per person (see above). Event `status`.

### `PUT person/auto-reply` `{enabled, text, when, from?, until?, mentions}`

The dock's automatic reply: `enabled` and `mentions` booleans, `text` Markdown of at most 500 characters (required when
`enabled`), `when` `status` (while away, busy or in do not disturb) or `range` (between `from` and `until`, ISO 8601,
`until` after `from`). Answers `{autoReply, replayed}`. `422 invalid_auto_reply` for anything else (the client API also
refuses a field of the wrong type and a date it cannot read, which the dock reads as empty); `422 card_not_allowed` for a
typed card in the text (as the dock since 2.16). Event `auto_reply`.

### `PATCH person/settings` `{<key>: <value>, …}`

One or more of the dock's chat settings (`options.settingKeys`): `soundMessage`, `soundMention`, `soundBuzz`,
`soundSupport` (one of `options.sounds`), `volume` (integer 0–100), `sendKey` (one of `options.sendKeys`), and the
booleans `soundBackgroundOnly`, `buzzEnabled`, `buzzOpenWindow`, `openOnMessage`, `pushPreview`, `presenceVisible`,
`emailDigest`, `shareReadTimes`. The dock changes one key per call; the client API takes several, **all or nothing**:
every key is checked before any is stored (`422 invalid_setting` names nothing and stores nothing). `push` is read-only
here (it needs the browser's subscription). Answers `{settings, replayed}`, every setting after the change. As on the
web, `presenceVisible: false` hides the person's online dot and, reciprocally, everyone else's from them;
`shareReadTimes: false` deletes their stored read times in the same unit of work. Event `settings`.

### `PATCH person/sidebar` `{collapsed?, mode?}`

The dock's sidebar state (`web_ui.sidebar.state_storage: person`; `404` otherwise): `collapsed` maps the key of a
section the person may fold now (the bundle's `recent` / `conversations` and the host's collapsible sections) to `true`
(folded) or `false` (open), at most 20 keys; `mode` is the list order, `recent` or `unread`. The keys sent are merged into
the stored state (two devices keep each other's keys), as the dock. 2.38: the stored folds of sections the person does
not see now (a section the host shows in another context only) are kept, after the visible ones; at 20 keys the folds of
hidden sections are dropped first. Answers `{sidebar: {collapsed, mode}, replayed}`.
`422 invalid_sidebar_state` for an unknown key, a non-boolean, too many keys or another mode. The sections themselves
(their items and host actions) are not part of this release. The order of the keys in `collapsed` is not part of the
contract (the stored JSON may come back in another order). Event `sidebar`.

### Quick replies

- `GET person/quick-replies`: `{"quickReplies": [{"id": 12, "title": "Thanks", "body": "Thank you!"}]}`, by title, at
  most 50. `chat:read`, the read budget. `404` without quick replies.
- `POST person/quick-replies` `{title, body}`: `201 {quickReply, replayed}` (`200` for a replay). Title 1–80 and text
  1–2000 characters, trimmed (`422 invalid_quick_reply`); at most 50 per person (`422 too_many_quick_replies`). Event
  `quick_reply_add`.
- `PATCH person/quick-replies/{id}` `{title, body}`: `{quickReply, replayed}`. Event `quick_reply_edit`.
- `DELETE person/quick-replies/{id}`: `{deleted: true, replayed}`. Event `quick_reply_remove`.
- Another person's id, or an unknown one, is the audited `404 not_found`. A replay of an add whose quick reply was
  removed since answers `quickReply: null`; a replay of an edit (same key and body) after the quick reply was deleted
  answers `404 not_found`.
- **Races.** Every client API write runs under a row lock on the person's settings row (`locked()`; the row is written
  with the defaults the first time, in its own short unit before the locked one, and a first write that loses that
  insert to another request uses that request's row): two adds through the client API at once are counted one after
  the other, so the cap holds between client API writers; the same key twice adds one quick reply; an edit and a delete
  of one quick reply never lose each other (an edit after the delete answers `404`). The dock's own quick reply form
  does not take that lock.

### `POST conversations/close-read`

The dock's "Close all read": closes, in the caller's own list only, every conversation **visible in the request's
context** that has no unread message, is not closed yet and is not a channel nobody wrote in (the dock's rule since
2.18.1). The candidates are the caller's 50 most recent conversations (500 scanned, then narrowed, in a context), as
the dock. Nothing is deleted; the others keep the conversations. Answers `{closed: <count>, replayed}` (a replay: the
first request's count). Conversations are closed under their row locks, by id. Event `close_read`, one per request
(`conversationUuid` `""`).

### `POST conversations/{uuid}/typing`

"Is typing", ephemeral and never stored: **no `Idempotency-Key`** (a lost ping needs no retry, and a repeated one only
shows the indicator a little longer). No body. Answers `{ok: true, sent: true|false}`.

- **Budget.** The person's typing budget, **shared with the dock** (`limits.typing_per_minute`, 30 per minute by
  default, the same key): every client and tab of the person together. Over it the ping is dropped and the answer is
  `200 {ok: true, sent: false}`, as the dock (no `429`; the per-IP and per-token budgets still answer `429`). Typing does
  not spend the person's action budget nor the token's write budget, so typing never starves a send.
- **Who gets it.** The conversation must be visible to the caller in the request's context (the audited `404`
  otherwise, checked only for a ping within the budget, as the dock). Where the caller may read but not write
  (`ChatVoter::SEND`, e.g. a channel's write policy) the ping is dropped: `200 {ok: true, sent: false}`, with no audited
  denial. A token without `chat:write`: `403 insufficient_scope`. The signal goes to the people who may read that
  conversation, never elsewhere: in `realtime_events: ids` it carries the conversation and the person only; with `full`
  events it also carries the person's display name (`userName`), as the dock's.
- No write event (nothing is written).

### `POST conversations/{uuid}/buzz`

The dock's buzz: a nudge stored as a `buzz` line in a **direct** conversation. The conversation must be visible in the
request's context (`404` otherwise), the caller must be allowed to write there (`403 read_only`), it must be direct
(`422 buzz_direct_only`), and the dock's buzz budgets apply, shared with the dock: one per conversation every
`limits.buzz_interval_seconds` and `limits.buzz_per_minute` in all (`429 buzz_too_soon`). Answers `201 {message,
replayed}` (`200` for a replay; a replay spends no buzz budget). What the other person's devices do (open, shake, sound)
follows their own settings, as on the web. Event `buzz` (the conversation and the line's uuid).

### Concurrency

Status, automatic reply, settings and sidebar writes read the person's settings row with a write lock in their unit of
work (`ChatUserSettingsRepository::locked()` and `mergeSidebarState()`). A person without a row yet gets one with the
defaults first, in its own short unit **before** the locked one; when another request wrote it first, that row is used.
The locked unit itself only ever locks an existing row (a locking read of a missing key followed by an insert deadlocks
two first writes on MySQL/MariaDB). So two devices changing different settings at once never lose either change. Quick replies lock the same row (above).
Every key is claimed as the first statement of the write's unit. See [CONCURRENCY.md](CONCURRENCY.md).

## Links and composer (2.35)

What the web dock offers around links and the composer: the pinned links of a conversation, the host's link previews
while writing, and the host's composer actions and message menu entries. Every route calls the dock's own service and
check for the token's person (the conversation through `ChatVoter::VIEW` and the host's context policy; unknown,
foreign and out-of-context ids are one audited `404 not_found`). Reads need `chat:read` and spend the read budget;
writes need `chat:write`, `client_api.writes` on (`404` otherwise), an `Idempotency-Key`, and spend the person's action
budget (shared with the dock) and the token's write budget. **ChatKit fetches no remote URL here**: pinned links are
validated and stored as typed, link previews come from the host's own provider (what it does is the host's); remote pages are only read by link
cards ([unfurls](#files-previews-and-link-cards-212)) after a message is sent.

| `me.features` | `true` when |
|---|---|
| `pinnedLinks` | `links.enabled` (`GET conversations/{uuid}/pinned-links`) |
| `pinnedLinkWrite` | `pinnedLinks`, `client_api.writes` on and the token holds `chat:write`; who may change them where: `canManage` |
| `linkPreviews` | `client_api.link_previews` on (off by default) and the host aliased a `ChatLinkPreviewProviderInterface` (`GET link-previews`) |
| `hostEntries` | `client_api.host_entries` on (off by default) and the host has a card type, composer action or menu slot provider (`GET conversations/{uuid}/host-entries`) |

`me.limits` (always): `linkUrlMaxLength` (2048), `linkTitleMaxLength` (120), `linkPreviewsMax` (10),
`linkPreviewUrlMaxLength` (500); with `links.enabled`: `pinnedLinksMax` (`links.max_pinned`, 20 by default).

### Pinned links

- `GET conversations/{uuid}/pinned-links` answers the dock's list, oldest first:

  ```json
  {
    "links": [{"uuid": "…", "url": "https://teams.microsoft.com/l/meetup-join/…", "title": "Daily stand-up",
      "label": "Daily stand-up", "host": "teams.microsoft.com",
      "provider": {"key": "teams", "label": "Microsoft Teams", "icon": "provider_teams", "fallbackIcon": "video"},
      "createdBy": {"uuid": "u-12", "name": "Ana"}, "createdAt": "2026-12-23T09:00:00+00:00", "updatedAt": null}],
    "canManage": true,
    "max": 20
  }
  ```

  `canManage` is the dock's rule — both people of a direct conversation, the agents in a ticket, in a channel every
  member who may write there (`links.channel_managers: members`) or whom the host's `ChatLinkPolicyInterface` allows
  (`admins`; else `ChatPinPolicyInterface`; else nobody) — and `false` for a token without `chat:write` or while writes
  are off. `404` while `links.enabled` is off.
- `POST conversations/{uuid}/pinned-links` `{url, title?}` pins a link: `201 {link, links, canManage, max, replayed}`
  (`200` for a replay). `PATCH conversations/{uuid}/pinned-links/{linkUuid}` `{url, title?}` changes one:
  `{link, links, canManage, max, replayed}`. A `PATCH` replaces both fields, as the dock: a `title` left out or `null`
  removes the title (send the current title to keep it). `DELETE …/{linkUuid}` removes one: `{links, canManage, max, replayed}`.
- **The dock's rules.** `403 links_forbidden` where the person may not manage the links; `422 invalid_link_url`
  (`https` only unless `links.allow_http`, no credentials in the URL, at most 2048 characters; `url` must be a string),
  `422 invalid_link_title` (at most 120 characters; a string or `null`), `422 too_many_links` over `links.max_pinned`.
  Another conversation's link or an unknown one is the audited `404`. Bodies are JSON objects of at most 16 KB (`400
  invalid_json`); any other field is `422 unsupported_field`.
- **Keys.** The key is scoped to the token, the request's context, the conversation and the route (and the link for
  `PATCH` / `DELETE`); the request hash covers the body. A retry with the same key and body writes nothing and answers the
  state **now** with `replayed: true` (an add: the link it created, `link: null` when removed since; a removal: replays
  even though the link is gone). `422 idempotency_mismatch` for a key reused with another body. A replay of a change whose
  link was removed since answers `404`.
- **Signals and events.** The dock's events (`ChatLinkAddedEvent`, `ChatLinkUpdatedEvent` when something changed,
  `ChatLinkRemovedEvent`) and its `links` realtime signal follow unchanged, so every open dock and client reloads the
  bar. Each write also dispatches `ChatClientApiWriteEvent` `pinned_link_add`, `pinned_link_edit` or `pinned_link_remove`
  (the conversation; never the URL or the title), after a run and after a replay.
- **Races.** Every keyed write claims its key as the first statement of its unit of work and then locks the
  conversation row, as the dock's writes do: an add counts the links again under the lock (the cap holds between every
  writer that adds, the dock included), a change or a removal reads the link again under the lock (removed meanwhile:
  `404`, nothing written, no event). See [CONCURRENCY.md](CONCURRENCY.md).

### Link previews while writing

`GET link-previews?url=<link>&url=<link>` (`url[]=` works too) answers the host's previews for the token's person:

```json
{"previews": {"https://beacon.test/projects/acme/issues/42": {"title": "Acme · 42", "subtitle": "Issue", "badge": "open"}}}
```

- **Turning it on.** `client_api.link_previews` is **off by default** (`404`, `me.features.linkPreviews: false`), and
  the route also answers `404` without a provider. The provider was written for the dock, where it runs inside the web
  request; here it runs in a stateless token request and gets only the person and the URLs (no context, no web session).
  Turn the route on after checking that it answers there. A provider that throws answers `{"previews": {}}` (logged
  with its class name), not `500`.
- Only the host's `ChatLinkPreviewProviderInterface` is asked, with the token's person: it resolves the host's own links
  and leaves out what the person may not open (the dock's per-viewer rule). ChatKit fetches nothing from the link.
- The shared URL rule (`ChatLinkPreviewUrls::accepts()`, the same for the dock): each value at most 500 bytes of valid
  UTF-8, `http(s)://…` or a root-relative path (`/…`, not `//…` or `/\…`), no control characters; other values are left
  out silently, as the dock. Duplicates count once. More than 10
  distinct values: `400 too_many_urls` (the dock cuts at 10). `previews` is always an object; a link without a preview is
  not in it.
- The provider receives the person, not the request's context: a link the person may open is previewed in every
  context, as in the 2.4 message rows.
- **Clients:** debounce while the person types and send only the links of the draft, at most 10; the URLs travel in the
  query string. **Hosts:** keep the `link-previews` query string out of access logs (log the path only).

### Composer actions and menu entries

`GET conversations/{uuid}/host-entries` answers what the host adds to this conversation for the caller:

```json
{
  "composerActions": [{"key": "secret", "label": "One-time secret", "icon": "lock", "slash": "secret",
    "path": "/host/secret?conversation=0193…"}],
  "menuSlots": [{"key": "report", "label": "Report", "icon": "flag", "target": "message", "cardTypes": [],
    "ownOnly": true, "path": "/host/report?conversation=0193…"}]
}
```

- **Turning it on.** `client_api.host_entries` is **off by default** (`404`, `me.features.hostEntries: false`).
  Providers written for the web may rely on the web session; the host turns the route on after checking its
  `ChatComposerActionProviderInterface` and `ChatMessageMenuSlotProviderInterface` services: through the client API
  `ChatComposerScope::$api` is `true` (new in 2.35) and `$contextKey` names the request's context (`null` without a
  context policy and a token not bound to one: a tenant-scoped provider must then offer nothing). The 2.6
  `composerActions` of `GET conversations/{uuid}` (key, label, icon, slash) do not depend on the switch.
- **The dock's lists.** The same providers, order, deduplication, limits (8 actions, 8 entries) and slash rules as the
  dock's `GET conversations/{uuid}/slots`. Composer actions only where the caller may write through this API (writes
  on, `chat:write`, `ChatVoter::SEND`). Menu entries with target `selection` are left out: the selected text reaches the
  host page only inside the browser (`nowo-chat:slot-payload`), never in a URL. The dock's slots budget applies (the
  person's reference budget under its own key, shared with the dock; `429 rate_limited`).
- **Opening an entry.** `path` is the host page, root-relative, with `conversation` set as the dock sets it. For a menu
  entry, add `message=<uuid>` (and `card=<type>:<id>` on a card). Open it on the host's web origin (for example the
  origin of the conversation's `webUrl`) in a browser or an embedded web view with the person's web session; the host
  page checks the person again, as on the web. A composer action page reports the chosen card by dispatching
  `nowo-chat:insert-card` `{type, id}` in the page: a client that embeds the page and receives that event adds the card
  to its draft and sends it with the `cards` write field (2.6); a client that cannot should hide composer actions.
  ChatKit answers no absolute URL: it does not know the web origin when the API has another host.

## Own tickets (2.36)

The person's own side of support, as the web dock's Support button offers it: open support (the active ticket, or the
intake draft), the topics, the person's own tickets, choose the draft's topic, continue an earlier ticket, reopen a
ticket. Every route calls the dock's own service (`ChatSupportTickets`, `ChatSupportPolicy`, `ChatSupportTopics`) for
the token's person, and every route is behind **`client_api.support`, off by default** (`404` and
`me.features.support: false` otherwise): the topic provider, the directory that resolves a topic's default assignee and
the host's listeners of the ticket events were only ever called from the web dock, so turn it on once they work without
the web session.

**Only the person's own tickets.** A route by uuid needs a support conversation whose requester is the token's person,
shown in the request's context (`ChatVoter::VIEW`, then the host's context policy with `kind: support`); another
person's ticket, an unknown or an out-of-context uuid is one audited `404 not_found`. These routes give a support agent
nothing more than any requester: through them an agent's token acts on the agent's own tickets only. The general
conversation routes keep the access agents have on the web: an agent's token lists and reads every ticket, and every
intake draft that holds a message (since 2.4), and writes in them (since 2.5). The agents' inbox, assignment and the
other statuses are 2.37 ([Agents' inbox](#agents-inbox-237)). Reads need `chat:read` and spend the read budget; writes need `chat:write` (`403 insufficient_scope`),
`client_api.writes` on (`404` otherwise), an `Idempotency-Key` (scoped to the token, the request's context, the route and
the conversation; the request hash covers the body), and spend the person's action budget (shared with the dock) and the
token's write budget. Bodies are a JSON object of at most 4 KB (`400 invalid_json`), unknown fields `422
unsupported_field`. A replay writes nothing, answers the state now with `replayed: true`; the same key with another body
is `422 idempotency_mismatch`. One `ChatClientApiWriteEvent` per write request (also a replay): `support_open`,
`support_topic`, `support_resume`, `support_status`.

| `me.features` | `true` when |
|---|---|
| `support` | `client_api.support` on (the read routes) |
| `supportWrite` | `support`, `client_api.writes` on and the token holds `chat:write` |

`me.limits` (always): `supportTicketsMax` (10, the dock's list), `supportContextUrlMaxLength` (500),
`supportContextLabelMaxLength` (120), `supportTopicKeyMaxLength` (64).

**A ticket row** is the dock's ticket block, plus `canReopen`:

```json
{
  "uuid": "…", "number": "SUP-000042", "topic": "billing", "topicLabel": "Billing", "topicEmoji": "💳",
  "status": "resolved", "statusLabel": "Resolved", "statusEmoji": "✅",
  "requester": {"uuid": "…", "name": "Ana"}, "assignee": {"uuid": "…", "name": "Agent Bea"},
  "createdAt": "2026-12-20T09:00:00+00:00", "lastMessageAt": "2026-12-21T10:00:00+00:00",
  "resolvedAt": "2026-12-21T10:00:00+00:00", "readOnly": false, "canReopen": true
}
```

`readOnly`: closed, or resolved longer ago than `support.close_after_days` (runtime settings): nobody writes in it and the
requester cannot reopen or continue it. `canReopen`: not open, not read-only, and the token may write through this API.

### `GET support/topics`

`{topics: [{key, label, icon, emoji}], resumeAfterDays}`: the topics a ticket opens with, in order (labels translated;
`emoji` empty with `support.emojis` off), and the idle days after which opening support asks "continue or new?"
(`support.resume_after_days`, runtime settings).

### `GET support/tickets`

`{tickets}`: the person's own tickets shown in the request's context, newest activity first, at most 10 (no cursor, as
the dock's list). There is no `owner` parameter. The context filters the person's 50 newest tickets before the cap, so
a context that shows only some of them still lists up to 10 of its own; older ones are not listed. The intake's
`tickets` follow the same rule. "Continue" (`prompt: resume`) and the ticket `POST support` opens are decided on the
person's newest ticket overall, as in the dock: when that ticket is not shown in the request's context, `POST support`
answers the audited `404` until it is resolved or idle. A host whose context policy splits support by context should
keep that in mind (the host application shows support in every context).

### `POST support` `{context?}`

Opens support, as the dock: the person's latest ticket while it is active and has had a message in the last
`resume_after_days`, otherwise the intake draft (created on first use, one per person). `context` `{url?, label?}`
(strings or null; `422 invalid_page_context` otherwise, not to be confused with the `400 invalid_context` of the context
header) records the page the request comes from, as the dock: the ticket keeps
a root-relative path (`/…`, at most 500 characters) and a label (at most 120); anything else is dropped. Without
`context` the stored one is kept. The conversation it would open must be shown in the request's context (checked before
anything is written; a new draft is checked as a support conversation), else the audited `404`.

Answers `201` when this request created the draft, `200` otherwise (also a replay):

```json
{
  "conversation": { "uuid": "…", "kind": "support", "ticket": {"number": null, …}, … },
  "intake": {
    "prompt": "resume",
    "topics": [{"key": "billing", "label": "Billing", "icon": "tabler:receipt", "emoji": "💳"}],
    "resume": { "uuid": "…", "number": "SUP-000041", … },
    "tickets": [ … ],
    "resumeAfterDays": 7
  },
  "replayed": false
}
```

`conversation` is the object of `GET conversations/{uuid}`. `intake` is the dock's panel of a draft (null for a ticket):
`prompt` `topic` (choose a topic) or `resume` ("continue `resume` or open a new ticket?": the latest ticket is resolved
or idle, not read-only and shown in this context); `tickets` the person's earlier tickets shown here. A person may write
in the draft (`POST conversations/{uuid}/messages`) before answering.

### `POST support/{uuid}/topic` `{topic}`

Chooses the topic of the person's draft: it becomes a ticket with the next number, the topic's default assignee, the
"ticket opened" line and the topic's automatic reply (SupportTicketCreatedEvent, SupportTicketAssignedEvent, realtime), as
on the web. `422 topic` for a missing or unknown key; a ticket (its topic is changed by agents) is the audited `404`.
Answers `{conversation, messages, replayed}`: `messages` are the lines this request posted, as the client API presents
messages (a replay: those of the first request that still exist). Two requests choosing a topic of one draft at once
open it once. The second one (with another key) gets one of two answers, depending on timing: the audited `404
not_found` when the first one had committed before the second one was checked (the draft is a ticket now: its topic is
the agents'), or `200` with `messages: []` and the ticket the first one opened when both were checked while it was still
a draft. Treat both as "already opened": read the conversation again.

### `POST support/{uuid}/resume` `{draftUuid?}`

Continues the person's ticket: the messages of the person's draft (`draftUuid`; any uuid that is not the person's own
draft shown here is ignored, as the dock ignores it; a value that is not a uuid is `422 invalid_draft`) move into it, the
ticket is open again and a "continued" line is posted (status events). `422 read_only` when the ticket is read-only. Answers
`{conversation, replayed}`.

### `POST support/{uuid}/status` `{status: "open"}`

Reopens the person's waiting or resolved ticket (the "ticket reopened" line, SupportTicketStatusChangedEvent,
SupportTicketReopenedEvent, ChatSupportStatusChangedEvent). A requester may only send `open`: anything else (or nothing)
is `422 status`, the dock's code. `422 read_only` when the ticket is read-only. Already open: nothing is written,
`changed: false`. Answers `{conversation, changed, replayed}`.

**Host ports.** The topic provider (`ChatSupportTopicProviderInterface::topics()`), the directory that resolves a topic's
default assignee (`ChatDirectoryInterface::findByPublicId()`) and the ticket event listeners get no API marker and no
request context, unlike the 2.30 card and 2.35 composer scopes: here they run in a stateless token request with no web
session. They must not read the web session or "the current organisation" from it (see UPGRADING). A scope for them
may come in a later minor.

### Concurrency

Every write claims its key as the first statement of its unit of work; ChatSupportTickets then locks the ticket's row,
reads it again under the lock (a locking read) and decides on that row, for the dock's routes too: a draft opened
meanwhile is not opened twice, a ticket an agent closed meanwhile is not reopened or continued (`422 read_only`), a
status already set is not set again. "Continue" then reads the draft again under a shared lock (ticket first, then
draft): a draft another request opened as a ticket meanwhile keeps its messages, and the ticket is continued as with no
draft. A new draft and its participant row are plain inserts with no locking read before
them. Two opens racing with different keys may each create a draft (the dock has no unique draft per person; the newest
one is used).

## Agents' inbox (2.37)

The support agents' side, as the web offers it: the inbox (`GET support/inbox` of the web, `ChatSupportInbox`), one
ticket with the requester's other tickets, the agents a ticket may be assigned to, and an agent's status, assignment and
topic changes (`ChatSupportTickets`, the web's lines, events and realtime updates). This is the widest power of the
client API: an agent reads and changes other people's conversations. So every route needs **both switches**,
`client_api.support` and **`client_api.support_agents`** (off by default; the build fails when it is on without
`client_api.support`), and **the token scope `chat:support`** on top of `chat:read` (reads) or `chat:read` + `chat:write`
(changes). **`chat:support` gates these inbox routes only** (the inbox and its filters, counters, the requester's
e-mail, the other tickets, the agents list, status, assignment and topic changes). It does **not** narrow the general
routes: an agent's token with `chat:read` lists, reads and searches every ticket and every intake draft holding a message
through `GET conversations` and its message routes (since 2.4), and with `chat:write` posts in them (since 2.5), as the
agent does on the web, while **`client_api.agent_tickets_need_support`** is off (the 2.x default; it becomes the default
in 3.0). Turn it on and other people's support conversations (tickets and intake drafts) need `chat:support` on every
client API route: a support agent's token without it is a requester like any other there (those conversations are left
out of its lists, counts, search, mentions and forwards, and their uuids answer the audited `404` on the conversation,
messages, threads, files, reactions, send and edit routes); the person's own tickets and every other conversation are
unchanged. The switch needs `realtime_events: ids` (the build fails with `full`): the realtime topic is the person's,
whatever the token's scopes, and only `ids` keeps the ticket bodies off it ([Realtime](#realtime)). With it off, treat every token of a support agent as a support credential. Grant `chat:support` only to
tokens approved for answering support.

**Who is an agent.** The web's check, `ChatAccessPolicyInterface::isSupportAgent()`, for the token's person on every
request. Not an agent: the audited `404 not_found` on every route (after the switches and the scopes). Order of the
answers: `401` (token), `403 insufficient_scope` (no `chat:support`, or no `chat:write` for a change; before any budget
of a change is spent), the context header checks, then `404` (a switch off, `client_api.writes` off for a change, not an
agent), then the ticket.

**Host cost of the context policy.** In a context, one `GET support/inbox` may ask `includes()` (with `VIEW` first) for
up to about 3,000 threads: up to 1,000 for the list and up to 1,000 for each of the two counters (open, waiting), plus
the requester's other tickets of `GET support/inbox/{uuid}`. Make `includes()` for `kind: support` answer from data
already loaded or cached for the request (one lookup per ticket uuid, no remote call per ticket); the read budget
bounds how often an agent can ask.

**Only tickets the context shows.** Every ticket goes through `ChatVoter::VIEW` (agents view every support conversation,
as on the web) and then the host's context policy (`includes()` with `kind: support` and the ticket's uuid): the inbox
leaves the others out, the counters do not count them, the requester's other tickets do not list them, and a route by
their uuid is the audited `404`. The web's inbox has no context: the client is stricter wherever the host's policy splits
support by context. A host with one support desk per organisation answers `includes()` per ticket uuid (the reference
carries no requester); the agent check itself has no context (an agent is an agent in every context, as on the web).

| `me.features` | `true` when |
|---|---|
| `supportInbox` | both switches on, the token holds `chat:support`, the person is a support agent now |
| `supportInboxWrite` | `supportInbox`, `client_api.writes` on and the token holds `chat:write` |

`me.limits` (always): `supportInboxPageMax` (50, the web's page), `supportInboxSearchMaxLength` (80),
`supportAgentsMax` (200), `supportAssigneeMaxLength` (190).

Changes need an `Idempotency-Key` (scoped to the token, the request's context, the route and the ticket; the request
hash covers the body) and spend the person's action budget (shared with the dock) and the token's write budget. Bodies
are a JSON object of at most 2 KB (`400 invalid_json`), unknown fields `422 unsupported_field`. A replay writes nothing
and answers the ticket now with `replayed: true`; the same key with another body is `422 idempotency_mismatch`. One
`ChatClientApiWriteEvent` per change request (also a replay): `support_agent_status`, `support_agent_assign`,
`support_agent_topic`.

**An inbox row**:

```json
{
  "conversation": { "uuid": "…", "kind": "support", "title": "Ana", "unread": 2, "lastMessage": { … }, … },
  "ticket": {
    "uuid": "…", "number": "SUP-000042", "topic": "billing", "topicLabel": "Billing", "status": "open",
    "requester": {"uuid": "…", "name": "Ana"}, "assignee": {"uuid": "…", "name": "Agent Bea"},
    "createdAt": "…", "lastMessageAt": "…", "resolvedAt": null, "readOnly": false, …
  },
  "requester": {"uuid": "…", "name": "Ana", "email": "ana@example.com"},
  "requesterTickets": 3,
  "supportContext": {"url": "/billing/invoices", "label": "Invoices"}
}
```

`conversation` is the object of `GET conversations` (an agent's title of a ticket is the requester's name). `ticket` is
the web's full ticket block. `requester` carries the e-mail, as the web's inbox row (and its search). `requesterTickets`
is the requester's ticket count, as on the web, without a context; **null in a request with a context** (it would count
tickets of other contexts). `supportContext` is the page the request came from (a root-relative path and a label), as
the web shows it to agents. Nothing else of the requester is exposed.

### `GET support/inbox?status=&topic=&q=&limit=`

`{tickets, capped, counts: {open, topics, capped}}`. `status`: `open` (default), `waiting`, `resolved`, `closed` (closed, or
resolved longer ago than `support.close_after_days`), `mine` (assigned to the caller), `unassigned` (open or waiting
without an assignee), `all`; anything else is `open`, as the web. `topic`: a topic key, or `none` for tickets without
one. `q`: matches the requester's name or e-mail (case-insensitive, cut to 80 characters). `limit` 1–50 (default 50;
`400 invalid_limit` otherwise). Newest activity first. The threads of the filter are read in batches of 200, newest
activity first, and the search and the context filter them, until the page is full or 1,000 threads were read in this
request (all contexts together; no cursor, as the web). So a context's tickets are found behind newer tickets of other
contexts, up to that bound; older ones stay reachable by uuid. `capped: true` when more tickets matched in the context
than the page holds (computed only over tickets the context shows; it never says that the bound was reached). Intake
drafts that hold a message are listed as on the web (`ticket.number` null). `counts`: without a context the web's
numbers (open tickets holding a message; open + waiting per topic, every configured topic listed); in a context counted
over the open and the waiting tickets it shows, at most 200 of each, read the same way (up to 1,000 threads per
status); `capped: true` when one of the two reached 200. Every number, `capped` included, counts only tickets the
context shows. Ticket numbers (`ticket.number`) are global, not per context: the gaps between the numbers an agent
sees show how many tickets were opened elsewhere (as on the web, and for a requester across their own tickets).

### `GET support/inbox/{uuid}`

An inbox row plus `otherTickets`: the requester's other tickets shown in the context (ticket blocks, at most 10, newest
activity first). A support conversation that is not shown, an empty intake draft, another kind or an unknown uuid is
the audited `404`. There is no route by a requester's public id (the web's `?owner=`): an agent reaches a person's
tickets only through a ticket the context shows.

### `GET support/agents`

`{agents: [{uuid, name}], truncated}`: the people a ticket may be assigned to: `ChatDirectoryInterface::supportAgents()`,
each kept when it has a public id, is reachable and `isSupportAgent()` accepts it, at most 200 (`truncated` when the
directory had more). The list has no context (as the web's agent check).

### `POST support/inbox/{uuid}/status` `{status}`

`open`, `waiting`, `resolved` or `closed` (anything else, or none: `422 status`), as an agent: an agent may reopen a
closed or read-only ticket, as on the web. The web's line ("… set the ticket to …") and events
(`SupportTicketStatusChangedEvent`; `SupportTicketReopenedEvent` back to open; `ChatSupportStatusChangedEvent` to or
from resolved). The status already set: nothing written, `changed: false`. An intake draft is the audited `404` (its
status is the requester's). Answers `{conversation, ticket, changed, replayed}`. Clients resolve and reopen through this
route (the dock's older `conversations/{uuid}/resolve` button is not offered).

### `POST support/inbox/{uuid}/assign` `{assignee}`

`assignee`: the public id of a support agent (1–190 visible characters), or `null` to unassign; the field is required.
The person must be the directory's exact match (no look-alike), reachable and a support agent: anything else is `422
assignee`, one answer for unknown, look-alike, inactive and "not an agent" (since 2.37 the dock's `support/{uuid}/assign`
has the same rules: a non-string or empty `assignee` is `422 assignee` there too, only `null` or no field unassigns).
The web's line and
`SupportTicketAssignedEvent`. The assignee already set: nothing written, `changed: false`. Answers `{conversation,
ticket, changed, replayed}`.

### `POST support/inbox/{uuid}/topic` `{topic}`

Changes a ticket's topic (`422 topic` for a missing or unknown key) and posts the web's "topic changed" line; no event,
as on the web. The topic already set: nothing written, `changed: false`. An intake draft is the audited `404` (its topic
is the requester's choice, 2.36). Answers `{conversation, ticket, changed, messages, replayed}`: `messages` the line
this request posted (a replay: the first request's line, while it exists).

**Host ports.** The five ticket events carry a new optional `scope` (`ChatSupportScope`): `api: true` and the request's
`contextKey` for a change made through the client API (2.36's routes included); null for any other change: a web
request, but also a PHP port (`ChatSupportInboxInterface`, `ChatMessagingInterface`), a console command or a Messenger
worker, so null never means that a web session exists. A listener that reads
"the current organisation" from the web session must use it, or do nothing, for `api: true`. The topic provider and the
directory keep their interfaces (no argument) and run without a web session here too.

### Concurrency

Every change claims its key as the first statement of its unit of work; `ChatSupportTickets` then locks the ticket's row
exclusively (`lockActivity()`), reads it again under that lock and decides on the fresh row, for the web's routes too
(the dock's status, assign and topic routes, and since 2.37 its resolve and reopen buttons: a ticket's button is a
status change with its line and events; the resolve button only resolves an open or waiting ticket, the reopen button
only reopens a resolved one): two
agents assigning one ticket assign it once, a close and a reopen at the same moment both apply in turn (the ticket ends
in the status of its last line), a status change never loses an assignment made a moment before, and a status, assignee
or topic already set writes nothing. The bot line is inserted after the row lock; no other locking read runs before it.

## Client feature policy (2.38)

Since **2.38.0** a host can narrow, per person and per context, which client API features and which conversation kinds
a person may use: `client_api.feature_policy` names a service implementing
`Nowo\ChatKitBundle\Contract\ChatClientFeaturePolicyInterface`. Without it (the default,
`AllowAllChatClientFeaturePolicy`) every feature and every kind is allowed, as before.

```php
interface ChatClientFeaturePolicyInterface
{
    public function featuresFor(ChatClientPrincipal $principal, ?string $contextKey): ChatClientFeatures;
}
```

`ChatClientFeatures` holds the features allowed (a list of `me.features` names, `ChatClientFeatures::FEATURES`; null:
every one) and the conversation kinds allowed (`direct`, `channel`, `support`; null: every one). `all()`, `none()` and
`supportOnly()` build the usual answers. The policy only narrows: a switch that is off, a scope the token lacks, the
web's access rules and the context policy still apply.

- **When**: once per request, after the token, the account, the budgets, the scopes and the context (so `401`, `403
  insufficient_scope` and the context errors come first). The answer is kept for that request only (cleared by
  `kernel.reset` and at the request boundary; FrankenPHP worker mode).
- **Fail closed**: when the policy throws, the request is refused with `403 feature_unavailable` (no `feature`), audit
  reason `feature_policy_failed`, and the exception is logged. The next request asks again.
- **Routes**: a route whose feature is not allowed answers `403 feature_unavailable` with `feature` (audited). While the
  policy restricts anything, a route that has no feature in the bundle's map is refused the same way.
- **Conversations**: a conversation whose kind is not allowed, and another person's support conversation while
  `supportInbox` is not allowed, are left out of every list and count (conversations, mentions, saved, search, forward
  targets, the support lists). A route naming one answers `403 feature_unavailable` when the caller could read it
  without the policy; an unknown, foreign or out-of-context uuid stays the audited `404`.
- **Bodies**: a send with `attachments` needs `attachments`, a thread reply with `attachments` needs
  `threadAttachments`, a body with `cards` needs `cards`. An inline card token in `text` (`#[label](type:id)` of a
  card type) is a typed card too: a send, a thread reply or an edit (`PATCH`) whose text holds one needs `cards`
  (`403 feature_unavailable`, nothing written).
- **Features tied to a kind**: `contacts` and `openDirect` need `direct`; `channelManagement`, `channelCreate` and
  `channelExplore` need `channel`; the support features need `support`. `supportWrite` and `supportInbox` need
  `support`, `supportInboxWrite` needs `supportInbox`, `threadAttachments` needs `attachments`. A name that is not a
  feature or a kind grants nothing.
- **`GET me`**: every flag is false when the policy does not allow it (`realtimeEvents` and `serverLogout` describe the
  server and stay); `readMarks` and `threads` are flags since 2.38 so a policy can name those routes;
  `conversationKinds` lists the kinds allowed.
- **Realtime**: the hub topic is the person's, for every kind (an agent's carries every ticket). While the policy
  restricts anything (narrowed kinds or any feature denied, for example `supportInbox`) and the profile uses
  `realtime_events: full`, `me.features.realtime` is false and `GET realtime` answers `403 feature_unavailable`. With
  `ids` (required with a context policy) realtime follows its feature; the client fetches through the API, which
  applies the policy.
- **Pages with narrowed kinds**: the list reads a window of rows and leaves out the kinds not allowed, so a page can be
  empty while `nextCursor` is set (keep paging until it is null), and `unreadTotal` counts the allowed conversations of
  that window (at most 200 rows), not every conversation.
- **Inside a message**: link previews and unfurls are part of the message row and follow the conversation, not the
  `linkPreviews` and `unfurls` flags: a client the policy denies them can still receive the previews stored on
  a message it may read (the flags gate their routes only).
- **Scope**: the client API only. The web dock, the PHP ports, the console and a host's own MCP tools are not concerned
  (ChatKit has no MCP server of its own); a host that needs the same rule there asks its policy itself.

### The support only mode

`ChatClientFeatures::supportOnly()`: the features `support`, `supportWrite` and `send` on the `support` kind.

- `GET me` answers 200 with `features.support`, `supportWrite` and `send` true (when the server offers them), every
  other flag false, `conversationKinds: ["support"]`.
- `GET conversations` lists the person's own tickets only (also for a support agent, also with `chat:support`).
- `GET conversations/{uuid}`, `…/messages` and `…/messages/{messageUuid}` answer for those tickets.
- `POST conversations/{uuid}/messages` sends in those tickets; anywhere else it answers `403 feature_unavailable` (the
  flag `send` is true, the send is still refused outside the person's own tickets).
- The support routes of the person's own tickets answer (`GET support/topics`, `GET support/tickets`, `POST support`,
  `…/topic`, `…/resume`, `…/status`).
- Every other route answers `403 feature_unavailable` with `feature`: thread replies (`threadReply`), attachments
  (`attachments`), read marks (`readMarks`), realtime, `GET person`, search, the agents' inbox, and so on. A host that
  wants one of them lists it in its own answer, for example `new ChatClientFeatures([...ChatClientFeatures::SUPPORT_ONLY,
  'readMarks', 'attachments'], ['support'])`. Such a feature stays limited to the support kind, because the kinds are
  still `[support]`: `attachments` never opens uploads or downloads in a direct or channel conversation the person is a
  member of (`POST …/attachments`, `GET` / `DELETE attachments/{uuid}` answer `403 feature_unavailable` there, and a
  signed download `files/{uuid}/{variant}` the empty `404` of every refused download), and `readMarks` never marks
  them read. It works in the person's own tickets only.
- Messages keep listing their files (name, size, kind); their download URLs answer `403 feature_unavailable` until the
  host allows `attachments`.

### Routes and features

| Feature | Routes |
|---|---|
| (always) | `GET me`, `GET conversations` (`q` needs `conversationSearch`), `GET conversations/{uuid}`, `…/messages`, `…/messages/{messageUuid}`, `POST logout` |
| `send` · `threadReply` · `reactions` · `editOwn` · `deleteOwn` | `POST …/messages` · `POST …/thread` · `PUT/DELETE …/reactions/{emoji}` · `PATCH …/messages/{messageUuid}` · `DELETE …/messages/{messageUuid}` |
| `readMarks` · `markUnread` · `threadRead` · `threads` | `POST …/read` · `POST …/unread` · `POST …/thread/read` · `GET …/thread` |
| `mute` · `close` · `members` · `references` · `mentions` · `realtime` | `…/mute` · `…/close` · `GET …/members` · `GET …/references` · `GET mentions` · `GET realtime` |
| `attachments` | `POST …/attachments`, `GET …/attachments/drafts`, `GET/DELETE attachments/{uuid}`, `GET files/{uuid}/{variant}` |
| `cards` · `cardActions` | `GET …/cards/{type}/{id}` · `…/actions/{action}` and `…/options` |
| `channelCreate` · `channelExplore` · `channelManagement` | `GET channels/scopes`, `POST channels` · `GET channels`, `POST channels/{key}/join` · the other `channels/…` routes |
| `contacts` · `openDirect` | `GET contacts` · `POST direct` |
| `filesTab` · `links` · `unfurls` · `unfurlRemove` | `GET …/files` · `GET …/links` · `GET …/unfurls` · `DELETE …/messages/{messageUuid}/unfurls` |
| `forward` | `GET forward-targets`, `POST …/forward` |
| `pinnedLinks` · `pinnedLinkWrite` · `linkPreviews` · `hostEntries` | `GET …/pinned-links` · its writes · `GET link-previews` · `GET …/host-entries` |
| `messageInfo` · `editHistory` · `save` · `saved` · `pins` · `pin` · `messageLinks` | `GET …/info` · `GET …/revisions` · `PUT/DELETE …/save` · `GET saved` · `GET …/pins` · `POST/DELETE …/pin` · `GET …/link`, `GET links/resolve` |
| `notificationPreviews` · `desktopPresence` | `GET notifications/preview/{messageUuid}` · `POST presence/desktop` |
| `person` · `status` · `autoReply` · `settings` · `sidebarState` · `quickReplies` · `quickReplyWrite` | `GET person` · `PUT person/status` · `PUT person/auto-reply` · `PATCH person/settings` · `PATCH person/sidebar` · `GET person/quick-replies` · its writes |
| `closeRead` · `typing` · `buzz` | `POST conversations/close-read` · `POST …/typing` · `POST …/buzz` |
| `search` | `GET search/messages` |
| `support` · `supportWrite` | `GET support/topics`, `GET support/tickets` · `POST support`, `POST support/{uuid}/topic`, `/resume`, `/status` |
| `supportInbox` · `supportInboxWrite` | `GET support/inbox`, `GET support/inbox/{uuid}`, `GET support/agents` · `POST support/inbox/{uuid}/status`, `/assign`, `/topic` |

The map is `ChatClientFeatureGate::ROUTE_FEATURES`; a test checks that every client API route is in it.

## Channel errors and imports (2.39)

- `PATCH channels/{uuid}` and `POST channels`: `409 name_taken` has `details.archived` next to `details.similarTo`
  when the actor can see the channel holding the name (true: an archived channel holds it; ask to pick another name or
  to unarchive that channel). Neither appears when that channel is hidden from the actor.
- `author.name` of a message is `string | null` from 2.39: `null` on channel and system lines. Decode it as nullable.
- An import into an existing channel (host code, `ChatImportInterface`, see USAGE) leaves the channel as it is; during
  the import the channel is hidden from every route (`404`) like a new one, and comes back at the seal or the discard
  (a run the host abandons keeps it hidden until the host discards it).
  Its own lines stay first and read. Its refusals are PHP exceptions, not HTTP answers: a host that relays them in its
  own API can use `ChatImportException::details()`, `{reason, conflictReason?, channelUuid?, archived?,
  retryAfterSeconds?}`. For `channel_conflict`, `conflictReason` is `name_taken` (another channel of the scope holds
  the name; `archived` and `channelUuid` follow the rule of `details.archived` above: only when the actor can see,
  respectively choose, that channel), `key_in_use` (another external key imports into the target) or `key_importing`
  (this key is being imported into another channel now).

## Channel delete and trash (2.40)

Spec 025. **Web routes only** (the dock, under the bundle's web prefix, with the session and the CSRF header like the
other channel routes); the client API has no delete route yet. Host code and MCP tools use
`ChatChannelsInterface::deleteChannel()`, `restoreChannel()` and `trashedChannels()`, with the same rules and codes.

| Route | Body / query | Answer | Errors (besides `401`, `429`) |
| --- | --- | --- | --- |
| `DELETE channels/{uuid}` | `{name}`: the channel's name typed again | `{deleted: {uuid, deletedAt, purgeAt}}` | `403 manage_forbidden`, `404 not_found`, `409 channel_undeletable` / `channel_busy` (an import is writing it), `422 name_mismatch` |
| `GET channels/trash` | `?scope=&limit=` (1–100, default 50) | `{channels: [{uuid, name, visibility, scope, deletedAt, purgeAt}]}`, newest deletion first | — |
| `POST channels/{uuid}/restore` | — | `{channel, renamed}` | `404 not_found`, `409 channel_conflict` |

- **Who.** The channel's admins and the moderators of its scope (for a private channel, only moderators who are
  members of it: anyone else gets `404 not_found`, as for an unknown channel; the same rule decides restore and the
  trash list); `permissions.delete` of the channel view says it
  (`false` for an undeletable channel). Anyone else who can see the channel gets `403 manage_forbidden`; a channel the
  caller cannot see is `404 not_found`, before the body is read.
- **The name.** `name` is compared with the channel's name after the usual normalisation (trimmed, a leading `#`
  dropped), case-sensitive.
- **Undeletable.** A name of `channels.undeletable_names` or a channel the host's `ChatChannelDeletePolicyInterface`
  marks: `409 channel_undeletable`. Archiving still works.
- **Gone everywhere.** From the delete on, the channel and its conversation answer `404 not_found` on every web and
  client API route (reads and writes) and leave every list, count, search, mention and saved list. A message that
  waited for the delete is refused with `404 not_found`.
- **Restore.** Until `purgeAt` (`deletedAt` + `channels.trash_days`), by the same people, and never once the purge has
  begun on the channel. A channel nobody may restore,
  one past `purgeAt` and an unknown uuid answer the same `404 not_found`. `renamed: true` means the old name was taken
  meanwhile and the channel came back as `name-2` (or the next free number). Import keys come back only where they are
  still free.
- **Realtime.** Everyone the channel reached gets `channel_deleted` `{conversationUuid, channelUuid}` (ids only, in
  both `realtime_events` modes) and `list`: close the conversation and re-read the list. A restore sends `list` and
  `conversation`. No notification either way.
- **Purge.** `nowo:chat:purge` deletes the channels whose `purgeAt` has passed, with their messages and files.

## Also send to the conversation (2.42)

Spec 027. A thread reply may also be shown in the conversation's timeline ("Also send to #channel"): **one message**,
not a copy — the same uuid, reactions, edits and delete in both places.

- **Offered when** `me.features.threadBroadcast` is true (writes and threads on, and
  `message_menu.threads.broadcast`, default true). `GET …/thread` answers `canBroadcast` for the caller and that root:
  show the checkbox only then. It is a hint: rights can change before the send.
- **Send**: `POST …/messages/{messageUuid}/thread` `{text, attachments?, broadcast: true}`. `broadcast` must be a
  boolean (`422 invalid_broadcast`); `true` answers `403 feature_unavailable` when a host feature policy withholds `threadBroadcast`; with the option off, in a support
  conversation, for a root that cannot start a thread, or when the caller may not post in the conversation (a
  read-only channel, a reply-only member, blocked direct messages) `422 broadcast_not_allowed` and **nothing is
  written**. The flag is part of the idempotency fingerprint: the same key with another flag is
  `422 idempotency_mismatch`.
- **Read**: a broadcast reply carries `threadRootUuid`, `threadBroadcast: true` and `threadContext`
  `{rootUuid, author: {name, publicId} | null, excerpt, deleted, placeholder?}` (the root as the reader may see it:
  `excerpt` is at most 80 characters of plain text, `null` when the root is deleted, an import placeholder, a bot card
  or holds a `#reference`). It is in timeline pages, `GET …/messages/{messageUuid}`, the thread's replies, search
  (one hit, `threadBroadcast: true`) and the write answer. A deleted broadcast reply leaves the timeline and stays as a
  tombstone in the thread.
- **Not changed later**: the flag cannot be set or cleared after the send. The client API edit (`PATCH …/messages/{m}`)
  refuses a `broadcast` field (`422 unsupported_field`, like any unknown field); the web edit does not read it. A broadcast reply is
  never pinned. Reading the conversation does not move the thread's read cursor.
- **Realtime**: see [Realtime](#realtime): the `message` hint carries `threadBroadcast: true`.

## Import history: merge, replace and snapshots (2.45)

Contract "merge into native". An import into a kept channel may **merge** its history among the native messages by
time, or **replace** the channel's history (the host's `ChatHistoryReplacePolicyInterface` decides).

- **Payload.** Every message gains `sortKey` (JSON integer, microseconds) and `history` (bool). Sort a timeline or a
  thread by `(sortKey, id)`, by `id` when `sortKey` is missing. `?before=<id>` pages by the anchor's pair; `?after=<id>`
  is arrival order and never returns a `history` row.
- **History rows** are never unread, never "new", never the conversation preview and never a thread's newest reply.
  `PATCH` (edit) on one answers `409 history_immutable`; `POST .../unread` (web: `POST
  conversations/{uuid}/messages/{messageUuid}/unread`) answers `409 history_not_markable`. React, pin, save, reply and
  delete as usual.
- **Realtime.** `chat.history_reloaded` `{conversation: <uuid>}` (both `realtime_events` modes) after a merge or replace
  is sealed and after a history restore: load the open page again. No notification.
- **`GET channels/{uuid}/history`** (web API): the channel's history snapshots the caller may restore (its admins and
  the scope's moderators; a private channel's members only): `{snapshots: [{uuid, replacedAt, purgeAt, messages}]}`.
- **`POST channels/{uuid}/history/{snapshotUuid}/restore`**: moves a snapshot's messages back (same ids, read, never
  new), keeps the imported ones, posts a "history restored" line: `{restored, skipped}` (`skipped`: snapshot rows not restored because the newer import
  brought the same source message; the channel keeps that row, and the skipped row's replies, reactions, saves and pin
  go to it, a person's duplicate dropped; the skipped row's own text, link previews and mentions go, and so does an
  author's edit of a row imported before 2.45, with its revisions). Unknown, expired, not yours:
  the same `404 not_found`; while an import runs on the channel `409 channel_busy`. Snapshots are never listed in the
  channel trash nor restored as channels; `nowo:chat:purge` removes them after `channels.trash_days` unless the host's
  `holdsPurge()` holds the channel.

## Implementing the ports (the host application)

```php
final readonly class ClientTokens implements ChatClientPrincipalResolverInterface
{
    public function resolve(string $bearer, ChatClientRequest $request): ?ChatClientPrincipal
    {
        // TimeTrack's client-token lookup (hash, constant time), family `chat` only, credential state, user checker.
        $token = $this->tokens->findActive($bearer, family: 'chat');
        if ($token === null) {
            return null;   // also for a `time` token
        }

        // Bind `org:<uuid>` here only if the approval chose a tenant: it then needs the context policy below.
        return new ChatClientPrincipal($token->chatUser(), $token->scopes(), $token->publicId());
    }
}

final readonly class ClientContexts implements ChatClientContextPolicyInterface
{
    public function contextsFor(ChatClientPrincipal $p): array { /* personal + each organization the user belongs to */ }
    public function allows(ChatClientPrincipal $p, string $key): bool { /* membership now */ }
    public function includes(ChatClientPrincipal $p, string $key, ChatClientConversationRef $c): bool { /* project channel of that organization; direct + support everywhere */ }
}
```

```php
// 2.18: `webUrl`. Build the URL from the target with the router (no query); return null for none.
final readonly class ChatWebUrls implements ChatWebUrlResolverInterface
{
    public function urlFor(ChatWebUrlTarget $target): ?string
    {
        $url = $this->router->generate('app_messages', ['conversation' => $target->conversationUuid], UrlGeneratorInterface::ABSOLUTE_URL);

        return match ($target->type) {
            ChatWebUrlTarget::MESSAGE => $url . '#message-' . $target->messageUuid,
            ChatWebUrlTarget::THREAD  => $url . '#thread-' . $target->threadRootUuid,
            default                   => $url,
        };
    }
}
```

```php
// 2.4.1: POST logout. Revoke this token only, idempotently, in its own transaction; let failures propagate.
final readonly class ClientTokenRevoker implements ChatClientTokenRevokerInterface
{
    public function revoke(string $bearer, ChatClientRequest $request): void
    {
        $this->authenticator->revoke('chat', $bearer);   // TimeTrack ClientFamilyTokenAuthenticator; no-op when unknown
    }
}
```

Configure `realtime_events: ids` together with the context policy.

```php
// 2.38: what a person may use in a context (client_api.feature_policy). Called once per request; throw = refused.
final readonly class ClientFeatures implements ChatClientFeaturePolicyInterface
{
    public function featuresFor(ChatClientPrincipal $p, ?string $contextKey): ChatClientFeatures
    {
        return $this->permissions->onlySupport($p->user, $contextKey)
            ? ChatClientFeatures::supportOnly()
            : ChatClientFeatures::all();
    }
}
```

**2.5 writes (BD-3).** Set `client_api.writes: true`, and let the chat family's device approval grant `chat:write`
(next to `chat:read`) only when the person approves writing; existing tokens keep their scopes and stay read-only until
re-approved. No schema change in ChatKit (the keys use the existing `nowo_chat_idempotency` table). Listen to
`ChatClientApiWriteEvent` for the audit log (`client_api: chat`, action + token id). the desktop client checks
`me.features.send` (and `threadReply`, `reactions`, `editOwn`, `deleteOwn`) before showing the composer and actions, and
`me.features.cards` before sending 2.6 cards.

The host application checklist for logout (audit ZCB-I5): set `client_api.token_revoker` to the revoker above; assert
`me.features.serverLogout === true` in the integration test (and that a `POST logout` makes the next request 401);
the desktop client shows the "revoke this device in the web" hint when it is `false`. Confirm that the chat resolver
refuses only for reasons of the token, or that disabling an account revokes its client tokens (audit ZCB-I2).

Listen to `ChatClientApiDeniedEvent` to audit refusals, the same way the TimeTrack client API refusals are audited
(`client_api: chat`), and to `ChatClientLoggedOutEvent` to audit sign-outs.
