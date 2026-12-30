# Configuration

## Table of contents

- [Root key](#root-key)
- [Profiles](#profiles)
  - [Two profiles](#two-profiles)
  - [How the profile is selected](#how-the-profile-is-selected)
- [Reference](#reference)
- [Retention from the application (1.31)](#retention-from-the-application-131)
- [Legal hold (2.51)](#legal-hold-251)
- [Retention from a runtime setting (1.32)](#retention-from-a-runtime-setting-132)
- [Runtime settings (2.14)](#runtime-settings-214)
  - [Settings table](#settings-table)
- [Message origins and after-commit side effects (2.20)](#message-origins-and-after-commit-side-effects-220)
- [Rate limits](#rate-limits)
- [Attachments (2.7)](#attachments-27)
- [Bots (2.16)](#bots-216)
- [Client API (2.4)](#client-api-24)
- [Private entity manager](#private-entity-manager)
- [Container parameters](#container-parameters)
- [Timeouts](#timeouts)
- [CSRF token ids](#csrf-token-ids)
- [FormKit profile](#formkit-profile)

## Root key

All options live under `nowo_chat_kit` (`Nowo\ChatKitBundle\DependencyInjection\Configuration::ALIAS`).

## Profiles

The bundle follows the Nowo canonical multi-config shape (REQ-CFG-001): `default_profile` names the profile in use and
`profiles` holds complete, named settings blocks. Omitting `profiles` gives one profile with every default.

```yaml
nowo_chat_kit:
    default_profile: default
    profiles:
        default:
            user_class: App\Entity\User
            retention_days: '%env(int:CHAT_RETENTION_DAYS)%'
            push: true
            push_url: '/dashboard?chat={uuid}'
            push_icon: '/icons/icon-192.png'
            cache_pool: cache.chat          # Redis in production (presence across workers)
            icon_set: ux_icon
            icons:
                buzz: 'lucide:zap'          # merged over the Tabler defaults
            reactions: ['👍', '❤️', '😂', '🎉']
```

`default_profile` **must** be a key of `profiles` (REQ-CFG-002): an unknown name fails container compilation
(`nowo_chat_kit.default_profile must reference a key defined under nowo_chat_kit.profiles.`). The profile in use also
needs a `user_class` when DoctrineBundle is installed.

### Two profiles

```yaml
nowo_chat_kit:
    default_profile: production
    profiles:
        production:
            user_class: App\Entity\User
            realtime: true
            push: true
            cache_pool: cache.chat          # Redis: presence shared by every worker
            limits:
                send_per_minute: 20
        staging:
            user_class: App\Entity\User
            realtime: false                 # polling only (no hub on staging)
            push: false
            cache_pool: cache.app
```

### How the profile is selected

- **Only `default_profile` is active.** The extension reads that one profile at compile time: it drives the Doctrine
  `resolve_target_entities` mapping (`user_class`), the rate limiters, the `nowo_chat_kit.<key>` container parameters,
  the services and the dock.
- **Other profiles are validated but not used.** Every entry under `profiles` goes through the same configuration tree
  (types, minimums, enums), so a typo fails the build, but nothing reads it at runtime.
- **No per-request, per-entity or per-form selection.** There is no request attribute, form option or Twig argument
  that switches profile; a chat has one user entity and one set of tables. Switch profiles per environment instead,
  e.g. `default_profile: '%env(CHAT_PROFILE)%'` or a `when@staging:` block that sets `default_profile: staging`.
- There are no legacy synonym keys (`default_config` / `configs`); a configuration without `profiles` gets one profile
  named after `default_profile` (default `default`) with every default.

## Reference

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `default_profile` | string | `default` | Profile in use. |
| `runtime_settings.source` | `config` \| `instance_settings` | `config` | 2.14: where the runtime settings come from. See [Runtime settings](#runtime-settings-214). |
| `runtime_settings.allowed_hosts` | list | `[]` | 2.14: hosts an https `push_url`, `push_icon` or `web_ui.channels_url` from the database may name (env-only). |
| `profiles.<name>.enabled` | bool | `true` | Render the dock. |
| `profiles.<name>.user_class` | string | — (required with Doctrine, unless `doctrine.user_reference: id`) | Your user entity (implements `ChatUserInterface`). |
| `profiles.<name>.retention_days` | int ≥ 30 | `365` | Messages older than this are purged by `nowo:chat:purge`. `%env()%` allowed. Fixed when the container is built; since 1.31 a `RetentionPolicyProviderInterface` service overrides it at run time (see below). |
| `profiles.<name>.runtime.retention_days` | string or map | not set | 1.32: read `retention_days` from a runtime setting on every purge (needs `nowo-tech/runtime-setting-contract`). See [Retention from a runtime setting](#retention-from-a-runtime-setting-132). |
| `profiles.<name>.realtime` | bool | `true` | Use the realtime transport when one is available. |
| `profiles.<name>.realtime_events` | `full` \| `ids` | `full` | 2.4 (Q-BD-13): what hub events carry. `ids`: new and changed messages as ids only (`conversationUuid`, `messageUuid`, `messageId`, `deleted`, plus `threadRootUuid`); `read` / `typing` without the display name; `status` without its text. Every client, the dock included, fetches through the API. `full`: the 2.3 payloads. **Required with `client_api.context_policy`** (the build fails otherwise). |
| `profiles.<name>.client_api.principal_resolver` | ?string | `null` | 2.4: service id of your `ChatClientPrincipalResolverInterface`. `null`: the [client API](API.md) is off (no route). |
| `profiles.<name>.client_api.context_policy` | ?string | `null` | 2.4: service id of your `ChatClientContextPolicyInterface` (tenant per request). Needs `principal_resolver`. |
| `profiles.<name>.client_api.feature_policy` | ?string | `null` | 2.38: service id of your `ChatClientFeaturePolicyInterface`: the client API features and conversation kinds a person may use in a context, asked once per request (a feature it does not allow answers `403 feature_unavailable`, a kind it does not allow is left out of the lists; a policy that throws refuses the request). `null`: every feature and every kind (`AllowAllChatClientFeaturePolicy`). Needs `principal_resolver`. See [API.md](API.md#client-feature-policy-238). |
| `profiles.<name>.client_api.web_context_resolver` | ?string | `null` | 2.24: service id of your `ChatWebContextResolverInterface`: the context the person chose in your header narrows the web chat lists (sidebar rows, conversation list, Explore, `channelRefsFor()`), placed by `context_policy`. Needs `context_policy`. See [USAGE.md](USAGE.md#chatwebcontextresolverinterface-optional-224). |
| `profiles.<name>.client_api.token_revoker` | ?string | `null` | 2.4.1: service id of your `ChatClientTokenRevokerInterface`: `POST <prefix>/chat/v1/logout` revokes the presented token (only it). `null`: logout still answers 204 but only the client forgets the token (`me.features.serverLogout: false`). Needs `principal_resolver`. |
| `profiles.<name>.client_api.writes` | bool | `false` | 2.5: the write routes (send, thread reply, reactions, edit and delete of one's own message) for tokens holding `chat:read` and `chat:write`. `false`: they answer 404 and `me.features.send` is `false`. Needs `principal_resolver`. |
| `profiles.<name>.client_api.contacts` | bool \| null | `null` | 2.28: `GET contacts` (search people) and `POST direct` (open a direct conversation, which also needs `writes`). `null`: off without a `context_policy`, on with one. In a context both also need `ChatContextDirectoryInterface` aliased to your service, whatever this option says. `false`: off everywhere. Off: they answer 404, and `me.features.contacts` and `me.features.openDirect` are `false`. `true` needs `principal_resolver`. |
| `profiles.<name>.client_api.card_actions` | bool | `false` | 2.30: the card action routes of the client API (run a `post` / `select` action of a typed card, the options of a `select`). Turn it on once every `ChatCardActionHandlerInterface` works without the web session (`ChatCardScope::$api` true, `$contextKey` the request's context, or `null` with no context policy and a token not bound to one: a tenant-scoped handler must then refuse). Off, without `writes`, or for a token without `chat:write`: the routes answer 404, `me.features.cardActions` is `false` and no card lists a `post` / `select` action. `true` needs `principal_resolver`. |
| `profiles.<name>.client_api.host_entries` | bool | `false` | 2.35: `GET conversations/{uuid}/host-entries` of the client API (the host's composer actions and message menu slots, with the host page each one opens). Turn it on once every `ChatComposerActionProviderInterface` and `ChatMessageMenuSlotProviderInterface` answers without the web session (`ChatComposerScope::$api` true, `$contextKey` the request's context, or `null` with no context policy and a token not bound to one: a tenant-scoped provider must then offer nothing). Off: the route answers 404 and `me.features.hostEntries` is `false`. The 2.6 `composerActions` of `GET conversations/{uuid}` do not depend on it. `true` needs `principal_resolver`. |
| `profiles.<name>.client_api.link_previews` | bool | `false` | 2.35: `GET link-previews` of the client API (the host's `ChatLinkPreviewProviderInterface` asked about up to 10 URLs a client names). Turn it on once the provider answers without the web session (it gets the person and the URLs only: no context). A provider that throws there answers no previews (logged). Off: the route answers 404 and `me.features.linkPreviews` is `false`. The dock and the 2.4 message previews do not depend on it. `true` needs `principal_resolver`. |
| `profiles.<name>.client_api.support` | bool | `false` | 2.36: the person's own support tickets through the client API (`GET support/topics`, `GET support/tickets`, `POST support`, `POST support/{uuid}/topic`, `/resume`, `/status`: open support, choose the draft's topic, continue or reopen one's own ticket). Turn it on once your `ChatSupportTopicProviderInterface`, the directory resolving a topic's default assignee and your listeners of the ticket events work without the web session. Off: the routes answer 404 and `me.features.support` is `false`. The agents' inbox is not part of it. `true` needs `principal_resolver`. |
| `profiles.<name>.client_api.support_agents` | bool | `false` | 2.37: the support agents' inbox through the client API (`GET support/inbox`, `GET support/inbox/{uuid}`, `GET support/agents`, `POST support/inbox/{uuid}/status`, `/assign`, `/topic`), for support agents only and only with a token holding `chat:support`. The widest power of the client API (other people's tickets): turn it on once your ticket event listeners work without the web session (`scope.api` is true there) and your token approval grants `chat:support` only to tokens approved for answering support. Off: the routes answer 404 and `me.features.supportInbox` is `false`. `true` needs `support`. |
| `profiles.<name>.client_api.agent_tickets_need_support` | bool | `false` | 2.37: other people's support conversations (tickets and intake drafts) need the token scope `chat:support` on every client API route (lists and counts, search, mentions, a conversation, its messages, threads, files, reactions, sends, edits, forwards). Off (the 2.x default, the web's rule): a support agent's `chat:read` token reads every ticket and a `chat:write` token posts in them. On: a support agent's token without `chat:support` is a requester like any other there (other people's tickets are left out of its lists and counts, their uuids answer the audited 404); the person's own tickets and every other conversation are unchanged. Recommended `true`; the default becomes `true` in 3.0. Does not need `support` or `support_agents`. **Needs `realtime_events: ids`** (the build fails with `full`: the realtime topic is the person's whatever the token's scopes, and `full` would carry ticket bodies to a token without `chat:support`); `ids` is recommended anyway whenever support agents use the client API. With a context policy, one `GET support/inbox` may call `includes()` up to about 3,000 times. |
| `profiles.<name>.channels.enabled` | bool | `false` | 2.19 (spec 010): ChatKit-owned channels (create, settings, archive for everyone, leave, members). Needs `channels.policy` (the build fails otherwise). Off: the routes answer 404 and the two channel tables stay empty. |
| `profiles.<name>.channels.key_prefix` | string | `chatkit:` | 2.19: conversation keys starting with it belong to ChatKit, never to your `ChatChannelSourceInterface`. 1 to 32 characters of `[a-z0-9_.-]` followed by `:` (the host application: `channel:`, which keeps its keys on import). |
| `profiles.<name>.channels.policy` | ?string | `null` | 2.19: service id of your `ChatChannelPolicyInterface` (scopes, scope → client context, who may create, moderators, the people picker). 2.22: the same service may also implement `ChatChannelExplorePolicyInterface` (explorable scopes) and `ChatChannelVisibilityPolicyInterface` (where channels may be public); no new key. 2.40: `ChatChannelDeletePolicyInterface` (channels that may never be deleted); 2.43: `ChatChannelBatchDeletePolicyInterface` (the same, one call per channel list). |
| `profiles.<name>.channels.group_source` | ?string | `null` | 2.19: service id of your `ChatGroupSourceInterface` (groups as members; two-level picker). Without it only people are members. |
| `profiles.<name>.channels.import_source` | ?string | `null` | 2.19: service id of your `ChatChannelImportSourceInterface` (`nowo:chat:channels:import`). |
| `profiles.<name>.channels.discovery_source` | ?string | `null` | 2.21: service id of your optional `ChatChannelDiscoveryInterface`: your own channels listed in *Explore channels* after ChatKit's, read only (joining them happens in your application). `null`: Explore lists ChatKit's channels only. |
| `profiles.<name>.channels.max_rules_per_request` | int 1–500 | `50` | 2.19: most people and groups added in one request. |
| `profiles.<name>.channels.trash_days` | int 1–365 | `30` | 2.40 (spec 025): days a deleted channel stays in the trash, restorable by its admins and the scope's moderators, before `nowo:chat:purge` deletes it for good with its messages and files. Read when the container is built. |
| `profiles.<name>.channels.undeletable_names` | list | `[]` | 2.40 (spec 025): channel names that can never be deleted (compared as look-alikes, so `General` also covers `general`), in every scope, such as a default or general channel. A delete answers `409 channel_undeletable` and the settings show no *Delete channel*. For channels picked by your own rules (a project's alert channel), implement `ChatChannelDeletePolicyInterface` on `channels.policy` (2.43: or `ChatChannelBatchDeletePolicyInterface`, so a channel list asks once). Archiving is not affected. |
| `profiles.<name>.client_api.prefix` | string | `/api` | 2.4: the API answers at `<prefix>/chat/v1`. Empty or a lowercase path without a trailing slash. |
| `profiles.<name>.client_api.context_header` | string | `X-Chat-Context` | 2.4: header naming the tenant (the host application: `X-App-Context`). |
| `profiles.<name>.client_api.limits.per_ip_per_minute` | int ≥ 1 | `300` | 2.4: client API requests per IP (IPv6: per /64). |
| `profiles.<name>.client_api.limits.per_token_per_minute` | int ≥ 1 | `60` | 2.4: client API requests per token. |
| `profiles.<name>.client_api.limits.writes_per_token_per_minute` | int ≥ 1 | `30` | 2.5: client API writes per token (on top of `per_token_per_minute` and the person's action and send budgets). |
| `profiles.<name>.client_api.limits.previews_per_person_per_minute` | int ≥ 1 | `60` | 2.11: notification previews per person (instead of the person's read budget). |
| `profiles.<name>.client_api.limits.presence_per_token_per_minute` | int ≥ 1 | `5` | 2.11: desktop heartbeats with `notifications: true` per token; a `false` is never counted. |
| `profiles.<name>.client_api.limits.contacts_per_person_per_minute` | int ≥ 1 | `60` | 2.28: searches of people (`GET contacts`) per person, instead of the person's read budget. |
| `profiles.<name>.push` | bool | `false` | Queue Web Push for new messages (needs a `ChatPushSenderInterface`). |
| `profiles.<name>.push_url` | string | `/?chat={uuid}` | URL a notification opens; `{uuid}` is the conversation. The dock opens `?chat=<uuid>` itself. |
| `profiles.<name>.push_icon` | ?string | `null` | Notification icon URL. |
| `profiles.<name>.digest.enabled` | bool | `false` | Email the conversations still unread (needs Messenger and a `ChatDigestSenderInterface`). |
| `profiles.<name>.digest.delay_minutes` | int ≥ 1 | `15` | How long a message stays unread before it counts. |
| `profiles.<name>.digest.interval_minutes` | int ≥ 1 | `60` | At most one email per user in this window. |
| `profiles.<name>.push_preview` | bool | `false` | Put the first 140 characters of the message in the Web Push body (lock screens). Off: a generic "New message". Web Push only: 2.11 desktop notification previews follow the host's maximum (`ChatNotificationPreviewPolicyInterface`), not this switch. |
| `profiles.<name>.push_payload` | `full` \| `ids` | `full` | 2.11: `ids` sends exactly `{v: 1, kind: "chat.message", id, url, tag}` (no title, body or sender); the receiver fetches the preview. |
| `profiles.<name>.push_desktop_dedupe` | bool | `false` | 2.11: skip the Web Push of a person whose desktop client shows chat notifications, asked with the conversation's context (`ChatConversationContextInterface`; none by default, then only a heartbeat without a context counts). |
| `profiles.<name>.doctrine.table_name_prefix` | string | `nowo_chat_` | Replaces the `nowo_chat_` part of every bundle table, index and unique-constraint name (non-empty; lowercase letters, digits, `_`). `chat_` gives `chat_conversation`, `chat_message`, `idx_chat_message_created`, `uniq_chat_message_uuid`, …; the Doctrine-generated `IDX_*` / `FK_*` names follow the new table names. See [Table names](#table-names). |
| `profiles.<name>.doctrine.table_prefix` | string | `''` | Prepended to every bundle table, index and unique-constraint name **after** `table_name_prefix` is applied (lowercase letters, digits, `_`). `app_` gives `app_nowo_chat_conversation`, `app_idx_nowo_chat_message_created`, … Generate a migration after changing it. |
| `profiles.<name>.doctrine.user_reference` | `relation` \| `id` \| `string` | `relation` | 1.24: how the chat tables point at users. `relation` = Doctrine relations to `user_class` with foreign keys (`resolve_target_entities`). `id` = each user column holds the user's id as a string (`VARCHAR(64)`, no foreign key, indexed), users are loaded through `ChatDirectoryInterface::findByIds()` after the rows, `user_class` is not needed and need not be an entity. Global like the table names. Switching needs a migration ([User references](#user-references-124)). |
| `profiles.<name>.doctrine.entity_manager` | string | `default` | 1.27: the Doctrine entity manager that maps the chat entities: the source of the bundle's private entity manager (connection, mapping, caches, events). |
| `profiles.<name>.doctrine.private_entity_manager` | ?bool | `null` | **Deprecated, no effect** (2.0): the bundle always reads and writes its rows through its own private entity manager ([Private entity manager](#private-entity-manager)). `true` is accepted until 3.0 (with a deprecation; remove it); `false` fails the container build. |
| `profiles.<name>.web_ui.layout_template` | ?string | `null` | Layout the full-page chat extends (REQ-UI-003); `null` = `nowo_ui_kit.layouts.admin`. It must render the UiKit canonical blocks. |
| `profiles.<name>.web_ui.templates.page` | string | `@NowoChatKitBundle/page.html.twig` | Template of the full-page chat (a host template extending `@!NowoChatKitBundle/page.html.twig` and overriding one block). |
| `profiles.<name>.web_ui.assets` | bool | `true` | 1.21: `false` = the full-page chat leaves out the `nowo-chat.css` and `nowo-chat.js` tags (your bundler ships them). The dock on your other pages takes its own `nowo_chat_assets: false` ([USAGE](USAGE.md#front-end-iife-or-your-bundler)). |
| `profiles.<name>.web_ui.channels_url` | ?string | `null` | 1.24: your page to browse or create channels; when set, the dock's people picker shows a **Browse or create channels** link to it and the dock configuration carries `channelsUrl`. A path starting with one `/`, or an absolute `http(s)` URL (no spaces, backslashes or control characters; anything else is a configuration error). |
| `profiles.<name>.web_ui.page.open_recent` | bool | `false` | 1.25: `true` = `/chat/` (no conversation in the address) opens the most recent conversation beside the list, on wide screens only (a phone shows the list first) and never under **Closed**. Needs JavaScript. The conversation is shown, not read: it is marked read (and its people get the read receipt) only once the viewer interacts with it. With nothing to open, the thread column shows the "No conversations yet" empty state instead of "Pick a conversation". Off by default: the page keeps its "pick a conversation" start, and the list stays its own view. |
| `profiles.<name>.web_ui.dock.sidebar_sections` | bool | `false` | 1.25: `true` = the floating dock lists conversations in the grouped sidebar of the full-page chat (**Recent / Unread**, the sections of your `ChatSidebarSectionProviderInterface` services, **Direct messages and groups**). The full-page chat is grouped as soon as a section provider exists, or when this option is on. `false` = the 1.24 list in the dock ([USAGE](USAGE.md#sidebar-sections-125)). |
| `profiles.<name>.web_ui.message_context_menu` | ?bool | `null` | 1.33: the message context menu (UiKit 2.54): right-click, Shift+F10, the ContextMenu key or a long press on a message opens the items of its **More actions** kebab (Reply, Edit, Copy link, Pin / Unpin, Delete — only those the viewer may use). `null` = follow UiKit's `nowo_ui_kit.theme.context_menus` (your layout's UiKit `scripts` partial then loads the runtime); `true` = always on: the dock loads UiKit's `js/nowo-ui-context-menu.js` itself (UiKit's `nowo_ui_kit` asset package, same origin, CSP nonce of the page's scripts) unless the runtime already runs or the page has a `<script>` for it; `false` = always off (messages keep the browser's menu, even under the theme flag). The kebab is there in every mode. |
| `profiles.<name>.web_ui.dock.dialog_runtime` | bool | `false` | 1.26: `true` = the dock loads UiKit's remote-dialog runtime (`js/nowo-ui-dialog.js`, UiKit's `nowo_ui_kit` asset package) itself, so the sidebar actions (`dialogUrl`) open as dialogs on every page. Skipped when the runtime already runs or the page has a `<script>` for it (never two copies); the script gets the CSP nonce of the page's own scripts. Needs `symfony/asset` and UiKit's asset package (otherwise nothing is added), served from the same origin (a CDN `base_url` is not loaded). Do not combine it with a layout that appends its own `nowo-ui-dialog.js` after the dock has rendered (two copies would bind the openers twice). `false` = your layout loads it (UiKit document layout or its `scripts` partial). |
| `profiles.<name>.web_ui.list.header_channel_actions` | bool | `true` | 2.26: `false` = the list header leaves out its *Explore channels* (search) and *Create channel* (#) buttons, for a host whose sidebar section carries the built-in actions instead. `?browse=channels` and `?new=channel` still open the dialogs. |
| `profiles.<name>.web_ui.list.filter_control` | enum | `"chips"` | 2.26: `chips` = the 2.25 filter chips. `select` = one labelled select (All, Unread, **Mentions**, Projects, Support, Closed), an icon-only clear button while a filter is set, and the search with its own visible label. On phones (≤ 768px) the select goes into a bottom sheet opened by "Filters (n)" (a native modal dialog with a title and a close button, closed by the backdrop or Escape). With `select` the conversation list answers `mentions` per row (one query). |
| `profiles.<name>.web_ui.list.filter_label` | string | `"chat.filter_show"` | 2.26: the select's label, a translation key of the `NowoChatKitBundle` domain or a plain text. |
| `profiles.<name>.web_ui.list.filter_icon` | string | `"filter"` | 2.26: dock icon name of the phone "Filters" button and of the Explore filter button (with `icon_set: ux_icon`, an icon of the `icons` map). |
| `profiles.<name>.web_ui.list.clear_icon` | string | `"close"` | 2.26: dock icon name of the icon-only clear buttons and of the sheet's close button. |
| `profiles.<name>.web_ui.sidebar.state_storage` | enum | `"device"` | 2.26: where the folded sidebar sections and the Recent / Unread choice live. `device` = the browser's localStorage (2.25). `person` = with the person's chat preferences (`nowo_chat_user_settings.sidebar_state`, schema change in [UPGRADING](UPGRADING.md#to-2260)): `GET …/api/sidebar` answers `state`, `PATCH …/api/sidebar/state` writes it (CSRF, the action rate limiter, only section keys the viewer may fold, at most 20), the client API answers `me.preferences.sidebar`, export and erase include it; localStorage stays as the first-paint cache. Costs one query on the sidebar answer. |
| `profiles.<name>.web_ui.sidebar.section_counts` | bool | `false` | 2.26: `true` = every section header shows, folded or not, the number of unread conversations among its rows (muted ones left out) and an @ marker for unread mentions, in the header's accessible name, live. The sidebar answer carries `counts: {unread, mentions}` per section. `false` = the 2.25 unread badge on folded headers only. |
| `profiles.<name>.web_ui.sidebar.conversations_actions` | list | `[]` | 2.26: built-in actions of **Direct messages and groups** (`explore_channels`, `create_channel`, `new_message`, `new_group`), each shown only to a viewer the bundle would offer it to. `new_group` is accepted but has no effect until group conversations exist (never offered; the container build logs it). |
| `profiles.<name>.web_ui.page.empty_state.enabled` | bool | `false` | 2.26: `true` = an empty state replaces "Pick a conversation" in the thread column of the full-page chat and the list's "No conversations yet" (thread column and dock list). |
| `profiles.<name>.web_ui.page.empty_state.image` | string\|null | `null` | 2.26: decorative picture above the title (empty `alt`): a path starting with one `/` or an absolute `http(s)` URL. |
| `profiles.<name>.web_ui.page.empty_state.title` | string | `"chat.empty_state_title"` | 2.26: the title, a translation key of the `NowoChatKitBundle` domain or a plain text. |
| `profiles.<name>.web_ui.page.empty_state.line` | string\|null | `"chat.empty_state_line"` | 2.26: the line under the title; `null` = none. |
| `profiles.<name>.web_ui.page.empty_state.actions` | list | `[]` | 2.26: built-in actions under the line (`explore_channels`, `create_channel`, `new_message`, `new_group`), each shown only to a viewer the bundle would offer it to. `new_group` is accepted but has no effect until group conversations exist (never offered; the container build logs it). |
| `profiles.<name>.web_ui.explore.filter_bar` | bool | `false` | 2.26: `true` = *Explore channels* opens wide with a filter bar: the search with its own label, an **Account** select when the person may explore more than one scope (labels from your channel policy's optional `ChatChannelScopeLabelInterface`; the web context still narrows the scopes), **Include my archived channels** (the archived channels the person is a member of), icon-only filter and clear buttons, pages of 25 with Join / Open. `false` = the 2.21 dialog. |
| `profiles.<name>.web_ui.page.full_height` | bool | `false` | 1.21: `true` = the full-page chat fills what is left of the host content area under the page header (class `nowo-chat-page--fill`) instead of the viewport-based `--nowo-chat-page-height`. The content area needs a bounded height ([USAGE](USAGE.md#full-page-chat)). |
| `profiles.<name>.cache_pool` | string | `cache.app` | PSR-6 pool for presence and recipient lists. Share it between workers / replicas. |
| `profiles.<name>.presence_cache_pool` | string \| null | `null` | 2.11: PSR-6 pool service id of the desktop heartbeats (null: `cache_pool`). Share it between workers, Messenger consumers and replicas (Redis). The build fails when it is not a service or not a PSR-6 pool. |
| `profiles.<name>.reactions` | list | `👍 ❤️ 😂 😮 😢 🎉` | Emojis offered as reactions (anything else is refused). |
| `profiles.<name>.reaction_skin_tones` | bool | `false` | 2.50 (CK-REACTION-TONES): also accept an accepted emoji whose base takes a skin tone, followed by exactly one Fitzpatrick modifier (the base without VS16). It applies to the web, client API, MCP and import reactions, and the dock picker offers the tones. |
| `profiles.<name>.icon_set` | `ux_icon` \| `svg_inline` | `ux_icon` | Dock icons from Symfony UX Icons, or the built-in SVG only. |
| `profiles.<name>.icons` | map | Tabler set | UX Icons name per dock icon (`chat`, `compose`, `chevronUp`, `chevronDown`, `tuck`, `close`, `send`, `back`, `arrowDown`, `search`, `hash`, `lifebuoy`, `retry`, `buzz`, `smile`, `check`, `edit`, `trash`, `link`, `external`; 1.24: `bell`, `bellOff` = `tabler:bell` / `tabler:bell-off`, the mute button; 1.25: `lock`, `plus` = `tabler:lock` / `tabler:plus`, private channels and add actions of the sidebar). Any other key adds a name the sidebar rows and actions may use as `icon` (2.46: also the `icon` of a `ChatHostLink` in *Channel settings*). |
| `profiles.<name>.presence_ttl` | int ≥ 30 | `90` | Seconds a heartbeat keeps someone online. |
| `profiles.<name>.auto_reply_interval_hours` | int ≥ 1 | `4` | At most one automatic reply per conversation and person in this many hours (1.11). |
| `profiles.<name>.channels.create_on_list` | bool | `true` | 2.18.1 (env-only): the conversation lists create the missing conversation row of every channel the viewer may read, so a channel shows before its first message. `ChatChannelOpeningEvent` runs with `$origin` `list` (a listener that counts or charges channels should skip that origin). `false`: a list writes nothing; such a channel shows once someone opens it (the 2.18.0 behaviour). |
| `profiles.<name>.import.enabled` | bool | `false` | 2.25 (env-only): turns on the import facade `ChatImportInterface` (host code only; no HTTP or MCP route). Needs `import.policy` and `channels.enabled`. See USAGE, "Importing chat history". 2.39: no new option; an import into an existing channel (`targetChannelUuid`) is authorised per call for the run's actor (see USAGE, "Importing into an existing channel"), and imported channels are `private` unless the host passes a visibility. |
| `profiles.<name>.import.policy` | string \| null | `null` | 2.25 (env-only): service id of the host's `ChatImportPolicyInterface`, asked on every facade call. |
| `profiles.<name>.import.chunk_size` | int 1–1000 | `200` | 2.25 (env-only): most messages per `importMessages()` call (`chunk_too_large` above). |
| `profiles.<name>.import.chunk_bytes` | int 4096–16777216 | `2097152` | 2.25 (env-only): most body bytes per `importMessages()` call. |
| `profiles.<name>.import.max_guests` | int 1–2000 | `500` | 2.25 (env-only): most guests per `upsertGuests()` call. |
| `profiles.<name>.import.lease_seconds` | int 10–3600 | `120` | 2.25 (env-only): how long a run's lease outlives a killed worker (a call of a run while another holds it gets `run_busy`). |
| `profiles.<name>.import.replace_policy` | service id | `null` | 2.45 (env-only): `Nowo\ChatKitBundle\Contract\ChatHistoryReplacePolicyInterface`; without it every `replace` import is refused `replace_forbidden`. It also tells `nowo:chat:purge` which history snapshots are held. |
| `profiles.<name>.import.merge_batch` | int 1–5000 | `500` | 2.45 (env-only): top-level messages (with their replies) one merge, clear or restore step moves. |
| `profiles.<name>.import.step_budget_ms` | int 100–1800000 | `20000` | 2.45 (env-only): how long one `sealChannel()` / `advanceChannel()` call runs steps; capped at half of `import.lease_seconds`. |
| `profiles.<name>.import.abandon_after_hours` | int 1–8760 | `24` | 2.50 (CK-IMPORT-SWEEP): `nowo:chat:import:sweep` finishes a running run with no call for this many hours, and discards its unsealed channels. |
| `profiles.<name>.max_pins` | int ≥ 1 | `20` | Pinned messages per conversation (1.10). |
| `profiles.<name>.auto_away_minutes` | int ≥ 0 | `10` | Minutes without keyboard or pointer input (in every tab) before an available user shows as away. `0`: never. |
| `profiles.<name>.dock.overlay` | `hide` \| `inert` \| `none` | `hide` | 1.17: what the floating dock does while the page shows a modal overlay (`nowo:overlay-open` / `-close` events, `html[data-nowo-overlay]`): `hide` = invisible and inert, `inert` = painted but inert, `none` = 1.16 behaviour. Page mode is never affected ([USAGE](USAGE.md#stacking-with-drawers-and-modals)). |
| `profiles.<name>.dock.watch_aria_modal` | bool | `false` | 1.17: also react to a modal `<dialog>` or a shown `[aria-modal="true"]` element outside the dock (one `MutationObserver`), for overlays that do not emit the events. |
| `profiles.<name>.status_presets.quick` | list | lunch, meeting, home, sick, holiday | One-click suggestions of the status menu (1.12): `emoji`, `label` (translation key of the `NowoChatKitBundle` domain, or a text), `clear_after` (`never`, `30m`, `1h`, `2h`, `4h`, `today`, `week`; default `never`). A list you set replaces the default one. |
| `profiles.<name>.status_presets.more` | list | *Work* and *Personal* groups | Groups of the **More statuses** drop-down (1.12): `label` and `statuses` (like `quick`). `[]` hides the drop-down. Defaults: `Configuration::DEFAULT_STATUS_PRESETS`. |
| `profiles.<name>.support.ticket_prefix` | string | `SUP-` | Prefix of the readable ticket number (`SUP-000123`). |
| `profiles.<name>.support.ticket_digits` | int 1–12 | `6` | Digits of the ticket number (zero-padded). |
| `profiles.<name>.support.resume_after_days` | int ≥ 1 | `7` | Opening support when the last ticket has had no message for this many days (or is resolved) asks "continue it or open a new one?". |
| `profiles.<name>.support.close_after_days` | int ≥ 0 | `30` | A resolved ticket turns read-only after this many days (`0`: never; a **closed** ticket is read-only at once). |
| `profiles.<name>.support.emojis` | bool | `true` | Decorative emojis (`aria-hidden`) before the ticket status, the topic label and the support assistant's lines; `false` shows text only. |
| `profiles.<name>.support.translation_domain` | string | `NowoChatKitBundle` | Domain of the topic labels and replies. |
| `profiles.<name>.support.topics` | list | incident, billing, how_to, account, other | Topics offered when a ticket opens: `key` (a-z, 0-9, `_`, `-`), `label` / `reply` (translation keys; default `support.topic.<key>` / `support.topic_reply.<key>`; `reply: ''` posts none), `icon` (for your templates), `emoji` (decorative, before the label; null = the built-in one of incident 🐞, billing 💳, how_to ❓, account 🔐, other 💬; `""` = none), `assignee` (public id of the agent new tickets of the topic go to). |
| `profiles.<name>.links.enabled` | bool | `true` | 1.19: pinned links, link cards, the **Attach link** action and the Links panel. Off: the links API answers 404, nothing is indexed, the dock shows none of it. |
| `profiles.<name>.links.max_pinned` | int 1–200 | `20` | 1.19: pinned links per conversation (`422 too_many_links` beyond). |
| `profiles.<name>.links.allow_http` | bool | `false` | 1.19: also accept `http:` links (pinned links and link cards). `https:` only by default; no other scheme ever. |
| `profiles.<name>.links.channel_managers` | `members` \| `admins` | `members` | 1.19: who manages the pinned links of a channel: every member, or only whom `ChatLinkPolicyInterface::canManageLinksInChannel()` allows (else `ChatPinPolicyInterface::canPinInChannel()`, else nobody). Both people of a direct conversation always do; in tickets, the agents. |
| `profiles.<name>.links.providers` | map | teams, meet, zoom, jitsi, webex | 1.19: known providers, `key => {label, hosts, icon, fallback_icon}`: `hosts` are lowercase hostnames (a subdomain matches too; only the hostname is looked at), `icon` the UX Icons name of the dock icon `provider_<key>` (null: the built-in `fallback_icon`, default `video`). Keys: `a-z`, `0-9`, `_` (not `other`). A map you set replaces the default one (`Configuration::DEFAULT_LINK_PROVIDERS`). |
| `profiles.<name>.search.enabled` | bool | `false` | 1.37: message search — the page `/chat/search`, `GET /chat/api/search` and a dock header link; off, both routes answer 404. Build the full-text index first ([UPGRADING](UPGRADING.md#to-1370), [USAGE](USAGE.md#message-search-137)). With `search.fulltext` it also maps the MySQL / MariaDB FULLTEXT index for `doctrine:migrations:diff`; with either off, an existing index stays mapped (never dropped by a diff). |
| `profiles.<name>.search.dock_entry` | bool | `true` | 1.37: the search link in the dock header (with `search.enabled`). |
| `profiles.<name>.search.conversation_entry` | bool | `true` | 1.40: a search button in each conversation header (with `search.enabled`): a modal over the conversation (this conversation by default, or all of the viewer's), backed by `GET /chat/search/results`; a link to `/chat/search?conversation=<uuid>` without JavaScript. |
| `profiles.<name>.search.fulltext` | bool | `true` | 1.37: use the database full-text index (MySQL / MariaDB FULLTEXT, PostgreSQL GIN on `to_tsvector`); `false` = `LIKE` only (no index needed, slow on big tables). |
| `profiles.<name>.search.postgresql_config` | string | `simple` | 1.37: PostgreSQL text search configuration of the index and the query (lower-case identifier). `simple` = no stemming, no stop words, any language. Changing it needs the index built again. |
| `profiles.<name>.search.mysql_min_token_length` | int 1–84 | `3` | 1.37: the server's `innodb_ft_min_token_size`; shorter words are matched with `LIKE`. |
| `profiles.<name>.search.min_query_length` | int 1–50 | `2` | 1.37: shortest search text (characters). |
| `profiles.<name>.search.max_query_length` | int 10–500 | `200` | 1.37: longest search text (characters); longer text answers 400 `query_too_long`. |
| `profiles.<name>.search.page_size` | int 1–50 | `20` | 1.37: results per page. |
| `profiles.<name>.search_kit.enabled` | bool | `false` | 1.37: register the SearchKit groups (**Messages** and, 1.38, **Conversations** in the Ctrl/⌘+K palette, results page and recents) when `nowo-tech/search-kit-bundle` ^1.10 is installed and its recents are revalidated (`nowo_search_kit.recent.revalidate: true`, or `recent.enabled: false`; otherwise they are not registered) ([USAGE](USAGE.md#searchkit-palette-137)). The Messages group answers only with `search.enabled`. |
| `profiles.<name>.search_kit.priority` | int | `30` | 1.37: tag priority of the Messages group (higher groups first). |
| `profiles.<name>.search_kit.messages.enabled` | bool | `true` | 1.38: register the Messages group (key `messages`). |
| `profiles.<name>.search_kit.messages.max_candidates` | int | `100` | 1.38: messages read and checked per search (1–1000): SearchKit's candidate window, which bounds the per-row checks, the visible total and the deepest results page. |
| `profiles.<name>.search_kit.channels.enabled` | bool | `true` | 1.38: register the Conversations group (key `chat_channels`): direct conversations, channels and support tickets the viewer can open, found by their name. |
| `profiles.<name>.search_kit.channels.priority` | int | `35` | 1.38: tag priority of the Conversations group. |
| `profiles.<name>.search_kit.channels.max_candidates` | int | `100` | 1.38: conversations read and checked per search (1–1000). |
| `profiles.<name>.search_kit.channels.direct_scan` | int | `200` | 1.38: the viewer's newest direct conversations in which the other person's name is matched (1–5000; the names come from the directory, not from ChatKit's tables). Older direct conversations are not found; when the scan is full the group's total is marked not exact. |
| `profiles.<name>.message_menu.quick_reactions.emojis` | list | `👍 ❤️ 😂 😮 😢 🙏` | 1.35: the row of emoji at the top of the message menu (`[]` hides it). Each must be one of `reactions`, or of the picker catalog (`ChatEmojiCatalog`) with `picker` on; anything else fails the container build. |
| `profiles.<name>.message_menu.quick_reactions.picker` | bool | `true` | 1.35: **More…** opens the emoji picker; the reaction endpoint then accepts `reactions` plus the picker catalog, nothing else. |
| `profiles.<name>.message_menu.copy_text` | bool | `true` | 1.35: **Copy text** (client side: the plain text the viewer sees). |
| `profiles.<name>.message_menu.quote.enabled` / `.max_length` | bool / int 20–4000 | `true` / `1000` | 1.35: **Quote** — the message as a Markdown quote in the composer (mentions as plain names), cut at `max_length` characters. |
| `profiles.<name>.message_menu.mark_unread` | bool | `true` | 1.35: **Mark unread from here** (not on one's own messages). The receipts other people see never go back. |
| `profiles.<name>.message_menu.save.enabled` | bool | `false` | 1.35: **Save for later** and the Saved list (`GET /chat/saved`, `GET /chat/api/saved`). Stores data: off by default. |
| `profiles.<name>.message_menu.save.max_per_user` | int ≥ 0 | `500` | 1.35: saved messages per user (`422 too_many_saved` beyond; `0` = unlimited). A soft cap: two saves racing at the limit may both pass. |
| `profiles.<name>.message_menu.save.dock_entry` | bool | `true` | 1.35: a **Saved** link in the dock header (when save is enabled). |
| `profiles.<name>.message_menu.message_info.enabled` | bool | `false` | 1.35: **Message info** — who read a message and when. Stores read times: off by default. |
| `profiles.<name>.message_menu.message_info.read_times` | bool | `true` | 1.35: store and show read times (only of people who share them: the reciprocal **Share read times** preference). `false`: who read it, never when. |
| `profiles.<name>.message_menu.message_info.per_person_max_members` | int 2–500 | `20` | 1.35: up to this many people besides the author, the info lists them; above it, counts only, and no read time is stored. |
| `profiles.<name>.message_menu.message_info.own_messages_only` | bool | `true` | 1.35: read info on the viewer's own messages only; support agents (moderators) see it on every message outside direct conversations. |
| `profiles.<name>.message_menu.forward.enabled` | bool | `false` | 1.36: **Forward** — copy a text message to other conversations or to a new direct conversation (all targets or none). |
| `profiles.<name>.message_menu.forward.max_targets` | int 1–20 | `5` | 1.36: conversations one forward may go to. Each target counts against the send rate limit. |
| `profiles.<name>.message_menu.forward.from_support` | bool | `false` | 1.36: messages of support tickets may be forwarded out. Forwarding **into** a ticket is for agents only, whatever this says. |
| `profiles.<name>.message_menu.threads.enabled` | bool | `false` | 1.36: **Reply in thread** — one-level threads under a message. Replies stay out of the main timeline and its unread badge. Stores thread read state: off by default. |
| `profiles.<name>.message_menu.threads.broadcast` | bool | `true` | 2.42 (spec 027): **Also send to #channel** in the thread pane (needs `threads.enabled`): a reply also shows in the conversation's timeline, one message. Off: `broadcast: true` is refused (`422 broadcast_not_allowed`). |
| `profiles.<name>.message_menu.edit_history.enabled` | bool | `false` | 1.36: keep the previous texts of edited messages; the author and moderators read them (`GET …/revisions`), everyone sees the edit times in message info. Stores data: off by default. |
| `profiles.<name>.message_menu.edit_history.max_revisions` | int 1–200 | `20` | 1.36: previous texts kept per message; older ones are dropped in the same write. |
| `profiles.<name>.message_menu.order` | list | `reply, thread, quote, forward, copy_text, copy_link, save, mark_unread, pin, info, edit, delete` | 1.35: order of the menu items; a subset hides the others. Separators go between groups (reply/thread/quote/forward · copy_text…pin · info/edit · delete). 1.36 added `thread` and `forward`. 2.6: `slot:<key>` places a host message menu slot (`ChatMessageMenuSlotProviderInterface`); slots not listed come last. |
| `profiles.<name>.limits.*` | int | see below | Rate limits. |

## Retention from the application (1.31)

`retention_days` is read when the container is built. To change it without a deploy (for example an administration
setting kept in the database), alias `Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface` to your service:

```yaml
services:
    Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface: '@App\Chat\InstanceSettingsRetention'
```

The service returns the days (for example from `InstanceSettings`, see [USAGE](USAGE.md#retentionpolicyproviderinterface-optional))
or null. `nowo:chat:purge` asks it on every run, never caches the answer, and falls back to `retention_days` on null.
The minimum of 30 stays: a smaller value is raised to 30 with a warning in the log. A value of 0 or less stops the purge
(2.14; before 2.14 it was ignored and `retention_days` applied). Since 1.31 the maximum is 36500 days: a larger value, from the provider or from
`retention_days`, is lowered to 36500 with a warning. The provider is global: it applies to every profile.

## Legal hold (2.51)

There is no option for it: alias `Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface` to a service of yours and
`nowo:chat:purge`, the channel trash and the deletes keep what it names. A service that implements it without that alias fails the
container build. If the service goes missing later, `nowo:chat:purge` refuses to run until you alias it again or say
`--without-holds`. See [USAGE](USAGE.md#legal-hold).

## Retention from a runtime setting (1.32)

With [`nowo-tech/runtime-setting-contract`](https://github.com/nowo-tech/runtime-setting-contract) ^1.0 (an optional
dependency) the retention can live in `.env` or in the database and change without a deploy or a restart. The contract's
resolver must exist: register `NowoRuntimeSettingBundle` and bind its source and writer (InstanceSettingsBundle ≥ 1.20,
RuntimeEnvBundle ≥ 1.6 or your own), or, in a DDD host, register a `RuntimeSettingResolver` service yourself.

```yaml
nowo_chat_kit:
    profiles:
        default:
            retention_days: '%env(int:CHAT_RETENTION_DAYS)%'   # the configured (env) value
            runtime:
                retention_days:
                    source: db_then_env      # env | db | db_then_env (default)
                    key: chat.retention_days # namespace.key or an environment variable name (default chat.retention_days)
                    on_error: fail_closed    # the only accepted value
```

A string is the short form: `runtime: { retention_days: chat.retention_days }` means `source: db_then_env` with that key.

| `source` | Retention used by `nowo:chat:purge` |
| --- | --- |
| `env` | The configured `retention_days` (through the resolver; the commands refuse to write it). |
| `db` | The stored value; unset: the purge **fails** and deletes nothing (no bundle default: a default shorter than your `retention_days` would delete messages you keep). The configured value is ignored. |
| `db_then_env` | The stored value; unset: the configured `retention_days`. |

- **Bounds.** The setting is an `int` bounded to 30..36500 days for every source (`IntRange`, no clamping):
  `nowo:runtime-setting:set chat.retention_days 5` is refused and nothing is written.
- **Fail closed.** An invalid value read from the source (a hand-edited row, a value outside the bounds, not an integer),
  an invalid configured fallback (`%env(int:…)%` coerced to 0) or a source that cannot be read makes the purge fail:
  error log, the reason on the console, exit code 1, nothing deleted. There is no fallback to the configured value, to
  a default or to "keep forever"; `on_error: fallback` is refused when the container is built.
- **Live.** The value is read on every purge run; the resolver keeps it for one request, command or message only, so a
  value set with `nowo:runtime-setting:set` reaches a long-running worker (FrankenPHP, kernel reset off) within the
  contract's `version_ttl`, without a restart.
- **Build errors.** The container build fails when the node is set and the contract is not installed, when no
  `RuntimeSettingResolver` service exists, or when `RetentionPolicyProviderInterface` is also aliased to an application
  provider (keep one source). Only the default profile's node is used, like `retention_days`.
- Without the node nothing is registered and nothing changes.

**Recommended: `db_then_env`**, so that an unset value (or `nowo:runtime-setting:unset`) means "the configured
`retention_days`", as before. Use `db` only when the value must come from the source.

**Moving from your own definition.** If your application already registers a runtime-setting definition for the chat
retention (for example `ops.chat_retention_days`), remove it and set ChatKit's `key` to that id
(`runtime: { retention_days: { key: ops.chat_retention_days, source: db_then_env } }`). Otherwise the contract's registry
fails on a duplicate id, or, with the default key, ChatKit reads `chat.retention_days` and your stored value is ignored.
Remove your `RetentionPolicyProviderInterface` alias as well (the build refuses both).

## Runtime settings (2.14)

REQ-RUNTIME-004: the env-style settings of the bundle can come from the bundle configuration (`.env`, YAML) **or** from
the database, through one port, without a container rebuild. The port is
`Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface::current(): ChatKitConfig`; the bundle asks it on every
use (each purge, search, support check, automatic reply, digest, Web Push delivery, dock render and attachment sweep).

**2.15** adds the rest of wave 1: `push_preview`, `push_payload`, `presence_ttl`, `max_pins`, `auto_away_minutes`, the
attachment sizes, scan and URL lifetimes, `links.max_pinned`, `unfurls.max_per_message`, the search lengths and page
size, and the message menu limits (quote length, saved messages, message info, forward targets, edit history). Each
is read on every use (each upload, scan, signed URL, pin, search, heartbeat, push delivery, menu action and dock
render) through `ChatKitConfig::limit()`, `pushPreview()` and `pushPayload()`. Every number is clamped to the bounds of
the bundle configuration (table below); an option the configuration leaves open-ended has no maximum in `ChatKitConfig`
either, so every configured value is used as configured. From Instance Settings, a stored number outside the bounds,
or above the stored cap of an open-ended option, is ignored with a warning (the configured value applies). Two pairs
are checked together: `attachments_scan_lease_seconds` must stay above `attachments_scan_timeout_seconds`, and
`search_min_query_length` may not exceed `search_max_query_length`; a stored pair that breaks its rule is ignored as a
pair, with a warning. `push_preview` is stored as `on` / `off`, `push_payload` as `full` / `ids`.

```yaml
nowo_chat_kit:
    runtime_settings:
        source: config               # config (default, the 2.13 behaviour) | instance_settings
        allowed_hosts: []            # hosts an https link from the database may name (env-only)
```

| `runtime_settings.source` | Where the runtime settings come from |
| --- | --- |
| `config` (default) | The bundle configuration and the env variables you put in it. Nothing changes from 2.13. |
| `instance_settings` | The `chat_kit` section of [`nowo-tech/instance-settings-bundle`](https://github.com/nowo-tech/InstanceSettingsBundle) ^1.25 (an optional dependency) over the bundle configuration: a field left empty keeps the configured value. The section appears in the Instance Settings admin screen. The build fails when NowoInstanceSettingsBundle is not registered. |
| your own provider | Alias `Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface` to your service (any source). Your alias wins over `source`. |

- **Validation stays in the bundle.** `ChatKitConfig` clamps every number to its range (table below); the provider is
  never trusted. From Instance Settings, a stored number outside its range is ignored (the configured value applies,
  a warning names the key, never the value).
- **The retention fails closed.** It deletes data: a retention outside 30..36500 days, or a settings source that cannot
  be read, stops `nowo:chat:purge` (nothing deleted, exit code 1) and the message search answers no rows. It never
  falls back to the configured `retention_days`.
- **Links from the database are guarded** (rule 8). `push_url`, `push_icon` and `web_ui.channels_url` are links a
  browser opens (ChatKit never fetches them). A value that is not the configured one is used only when it is a path on
  the same site (one leading `/`, not `//`, no backslash) or an `https` URL without user info, on port 443, whose host
  is listed in the env-only `runtime_settings.allowed_hosts` and is not a private, loopback or link-local IP literal.
  Anything else (`http:`, `javascript:`, `data:`, other schemes, spaces, control characters, more than 2048 characters)
  is ignored with a warning and the configured link applies (never the bundle default in its place). The configured
  values stay trusted and are used exactly as configured, as in 2.13: a configured `push_icon: 'data:image/png;base64,…'`
  or a configured link over 2048 characters keeps working.
- **Who can edit the `chat_kit` section.** With `source: instance_settings`, the section is guarded only by
  NowoInstanceSettingsBundle's own access rules: `nowo_instance_settings.security.access_roles` (default `ROLE_ADMIN`),
  or `nowo_instance_settings.security.area_roles.chat_kit`, which replaces it for this section; a settings import from
  the `_portability` area writes the section for those who may open it. The section holds the **purge window**: a
  valid shorter `retention_days` (30 days, say) deletes older messages at the next `nowo:chat:purge` (fail closed
  covers only invalid values). It also sets the links people are sent to (bounded by `allowed_hosts`) and, since 2.15,
  privacy and safety switches: `push_preview` (on: the first 140 characters of each message on lock screens, since the
  per-person preview default is on), `push_payload` (`full` puts title and text in the push instead of ids only, past
  the host's preview policy) and `attachments_max_bytes` (keep it at or below your scanner's stream limit, ClamAV
  25 MiB by default, especially with `attachments.scan.unscannable: allow`, where a file the scanner cannot read is
  served unscanned). Give it a narrow role, for example
  `nowo_instance_settings: { security: { area_roles: { chat_kit: [ROLE_SUPER_ADMIN], _portability: [ROLE_SUPER_ADMIN] } } }`
  (Instance Settings requires `_portability` once any area is listed), or your equivalent.
- **Retention sources**, first match wins: an application alias of `RetentionPolicyProviderInterface` (1.31), then
  `runtime.retention_days` (1.32, runtime-setting contract), then the settings port (`chat_kit.retention_days` from
  Instance Settings or your provider), then the configured `retention_days`. With `runtime.retention_days` set, the
  Instance Settings section leaves the retention field out.
- **Worker mode.** The providers keep nothing between calls (Instance Settings memoizes per request and clears its memo
  when a section is saved), so a saved value reaches the next use in FPM and in FrankenPHP worker mode, kernel reset off.
- **Rate limiters are env-only.** `limits.*`, `client_api.limits.*` and `attachments.limits.*` are built into
  `framework.rate_limiter` when the container is built: a change needs a rebuild (cache clear and worker restart).
  The security switches (`attachments.scan.unscannable`, `attachments.download.bind_session`, `links.allow_http`,
  `client_api.writes`, `realtime_events`, …) and the wiring stay env-only too (rule 6).

### Settings table

Every option of the bundle, with its class. **Env-only** settings are never read from the database (wiring, security
controls and rate limiters). 2.15 completes wave 1: every limit, size and TTL is a runtime setting. ChatKit owns
no secret: the only signing key it uses is `kernel.secret` (env-only, from the framework). The same list is in code:
`Nowo\ChatKitBundle\Settings\ChatKitSettings::SETTINGS` (`settings()`, `runtimeKeys()`), for a settings screen or a
generic seed (2.15: the `runtime_planned` marker of 2.14 is gone); a test keeps code, configuration tree and this table identical. `*` is the profile: the bundle reads the
default profile.

| Key | Type | Default | Secret | Env-only | Configuration | Notes |
| --- | --- | --- | --- | --- | --- | --- |
| `retention_days` | int | `365` | no | no | `profiles.*.retention_days` | runtime (2.14) |
| `support_close_after_days` | int | `30` | no | no | `profiles.*.support.close_after_days` | runtime (2.14) |
| `support_resume_after_days` | int | `7` | no | no | `profiles.*.support.resume_after_days` | runtime (2.14) |
| `auto_reply_interval_hours` | int | `4` | no | no | `profiles.*.auto_reply_interval_hours` | runtime (2.14) |
| `digest_delay_minutes` | int | `15` | no | no | `profiles.*.digest.delay_minutes` | runtime (2.14) |
| `digest_interval_minutes` | int | `60` | no | no | `profiles.*.digest.interval_minutes` | runtime (2.14) |
| `attachments_pending_ttl_hours` | int | `24` | no | no | `profiles.*.attachments.pending_ttl_hours` | runtime (2.14) |
| `push_url` | url | `"/?chat={uuid}"` | no | no | `profiles.*.push_url` | runtime (2.14) |
| `push_icon` | url | `null` | no | no | `profiles.*.push_icon` | runtime (2.14) |
| `channels_url` | url | `null` | no | no | `profiles.*.web_ui.channels_url` | runtime (2.14) |
| `push_preview` | bool | `false` | no | no | `profiles.*.push_preview` | runtime (2.15), stored: `on` / `off` |
| `push_payload` | enum | `"full"` | no | no | `profiles.*.push_payload` | runtime (2.15), `full` / `ids` |
| `presence_ttl` | int | `90` | no | no | `profiles.*.presence_ttl` | runtime (2.15), 30..∞ (stored: ≤ 86400) |
| `max_pins` | int | `20` | no | no | `profiles.*.max_pins` | runtime (2.15), 1..∞ (stored: ≤ 1000) |
| `auto_away_minutes` | int | `10` | no | no | `profiles.*.auto_away_minutes` | runtime (2.15), 0..∞ (stored: ≤ 1440) |
| `attachments_previews_url_ttl_seconds` | int | `120` | no | no | `profiles.*.attachments.previews.url_ttl_seconds` | runtime (2.15), 30..600 |
| `attachments_max_bytes` | int | `26214400` | no | no | `profiles.*.attachments.max_bytes` | runtime (2.15), 1..104857600 |
| `attachments_max_per_message` | int | `10` | no | no | `profiles.*.attachments.max_per_message` | runtime (2.15), 1..20 |
| `attachments_max_pending_per_user` | int | `20` | no | no | `profiles.*.attachments.max_pending_per_user` | runtime (2.15), 1..200 |
| `attachments_scan_timeout_seconds` | int | `60` | no | no | `profiles.*.attachments.scan.timeout_seconds` | runtime (2.15), 1..600 |
| `attachments_scan_lease_seconds` | int | `300` | no | no | `profiles.*.attachments.scan.lease_seconds` | runtime (2.15), 30..3600, above the timeout |
| `attachments_scan_max_attempts` | int | `5` | no | no | `profiles.*.attachments.scan.max_attempts` | runtime (2.15), 1..20 |
| `attachments_scan_alert_after_seconds` | int | `300` | no | no | `profiles.*.attachments.scan.alert_after_seconds` | runtime (2.15), 60..∞ (stored: ≤ 86400) |
| `attachments_download_url_ttl_seconds` | int | `300` | no | no | `profiles.*.attachments.download.url_ttl_seconds` | runtime (2.15), 30..3600 |
| `attachments_download_storage_ttl_seconds` | int | `60` | no | no | `profiles.*.attachments.download.storage_ttl_seconds` | runtime (2.15), 10..300 |
| `links_max_pinned` | int | `20` | no | no | `profiles.*.links.max_pinned` | runtime (2.15), 1..200 |
| `unfurls_max_per_message` | int | `3` | no | no | `profiles.*.unfurls.max_per_message` | runtime (2.15), 1..5 |
| `search_min_query_length` | int | `2` | no | no | `profiles.*.search.min_query_length` | runtime (2.15), 1..50, at most the max |
| `search_max_query_length` | int | `200` | no | no | `profiles.*.search.max_query_length` | runtime (2.15), 10..500 |
| `search_page_size` | int | `20` | no | no | `profiles.*.search.page_size` | runtime (2.15), 1..50 |
| `message_menu_quote_max_length` | int | `1000` | no | no | `profiles.*.message_menu.quote.max_length` | runtime (2.15), 20..4000 |
| `message_menu_save_max_per_user` | int | `500` | no | no | `profiles.*.message_menu.save.max_per_user` | runtime (2.15), 0..∞ (0 = unlimited; stored: 1..100000) |
| `message_menu_message_info_per_person_max_members` | int | `20` | no | no | `profiles.*.message_menu.message_info.per_person_max_members` | runtime (2.15), 2..500 |
| `message_menu_forward_max_targets` | int | `5` | no | no | `profiles.*.message_menu.forward.max_targets` | runtime (2.15), 1..20 |
| `message_menu_edit_history_max_revisions` | int | `20` | no | no | `profiles.*.message_menu.edit_history.max_revisions` | runtime (2.15), 1..200 |
| `default_profile` | string | `"default"` | no | yes | `default_profile` | wiring or display switch, read when the container is built |
| `enabled` | bool | `true` | no | yes | `profiles.*.enabled` | wiring or display switch, read when the container is built |
| `user_class` | string | `null` | no | yes | `profiles.*.user_class` | mapping, storage or service wiring |
| `runtime.retention_days.source` | enum | `"db_then_env"` | no | yes | `profiles.*.runtime.retention_days.source` | selects the runtime-setting source of the retention (wiring) |
| `runtime.retention_days.key` | string | `"chat.retention_days"` | no | yes | `profiles.*.runtime.retention_days.key` | selects the runtime-setting source of the retention (wiring) |
| `runtime.retention_days.on_error` | enum | `"fail_closed"` | no | yes | `profiles.*.runtime.retention_days.on_error` | selects the runtime-setting source of the retention (wiring) |
| `realtime` | bool | `true` | no | yes | `profiles.*.realtime` | wiring or display switch, read when the container is built |
| `realtime_events` | enum | `"full"` | no | yes | `profiles.*.realtime_events` | security control |
| `defer_side_effects_to_commit` | bool | `false` | no | yes | `profiles.*.defer_side_effects_to_commit` | wiring or display switch, read when the container is built |
| `origins.labels` | map | `[]` | no | yes | `profiles.*.origins.labels` | wiring or display switch, read when the container is built |
| `push` | bool | `false` | no | yes | `profiles.*.push` | wiring or display switch, read when the container is built |
| `push_desktop_dedupe` | bool | `false` | no | yes | `profiles.*.push_desktop_dedupe` | wiring or display switch, read when the container is built |
| `presence_cache_pool` | string | `null` | no | yes | `profiles.*.presence_cache_pool` | mapping, storage or service wiring |
| `doctrine.table_name_prefix` | string | `"nowo_chat_"` | no | yes | `profiles.*.doctrine.table_name_prefix` | mapping, storage or service wiring |
| `doctrine.table_prefix` | string | `""` | no | yes | `profiles.*.doctrine.table_prefix` | mapping, storage or service wiring |
| `doctrine.user_reference` | enum | `"relation"` | no | yes | `profiles.*.doctrine.user_reference` | mapping, storage or service wiring |
| `doctrine.entity_manager` | string | `"default"` | no | yes | `profiles.*.doctrine.entity_manager` | mapping, storage or service wiring |
| `doctrine.private_entity_manager` | bool | `null` | no | yes | `profiles.*.doctrine.private_entity_manager` | mapping, storage or service wiring |
| `digest.enabled` | bool | `false` | no | yes | `profiles.*.digest.enabled` | wiring or display switch, read when the container is built |
| `web_ui.layout_template` | string | `null` | no | yes | `profiles.*.web_ui.layout_template` | wiring or display switch, read when the container is built |
| `web_ui.assets` | bool | `true` | no | yes | `profiles.*.web_ui.assets` | wiring or display switch, read when the container is built |
| `web_ui.message_context_menu` | bool | `null` | no | yes | `profiles.*.web_ui.message_context_menu` | wiring or display switch, read when the container is built |
| `web_ui.page.full_height` | bool | `false` | no | yes | `profiles.*.web_ui.page.full_height` | wiring or display switch, read when the container is built |
| `web_ui.page.open_recent` | bool | `false` | no | yes | `profiles.*.web_ui.page.open_recent` | wiring or display switch, read when the container is built |
| `web_ui.dock.sidebar_sections` | bool | `false` | no | yes | `profiles.*.web_ui.dock.sidebar_sections` | wiring or display switch, read when the container is built |
| `web_ui.dock.dialog_runtime` | bool | `false` | no | yes | `profiles.*.web_ui.dock.dialog_runtime` | wiring or display switch, read when the container is built |
| `web_ui.page.empty_state.enabled` | bool | `false` | no | yes | `profiles.*.web_ui.page.empty_state.enabled` | wiring or display switch, read when the container is built |
| `web_ui.page.empty_state.image` | string | `null` | no | yes | `profiles.*.web_ui.page.empty_state.image` | wiring or display switch, read when the container is built |
| `web_ui.page.empty_state.title` | string | `"chat.empty_state_title"` | no | yes | `profiles.*.web_ui.page.empty_state.title` | wiring or display switch, read when the container is built |
| `web_ui.page.empty_state.line` | string | `"chat.empty_state_line"` | no | yes | `profiles.*.web_ui.page.empty_state.line` | wiring or display switch, read when the container is built |
| `web_ui.page.empty_state.actions` | list | `[]` | no | yes | `profiles.*.web_ui.page.empty_state.actions` | wiring or display switch, read when the container is built |
| `web_ui.list.header_channel_actions` | bool | `true` | no | yes | `profiles.*.web_ui.list.header_channel_actions` | wiring or display switch, read when the container is built |
| `web_ui.list.filter_control` | enum | `"chips"` | no | yes | `profiles.*.web_ui.list.filter_control` | wiring or display switch, read when the container is built |
| `web_ui.list.filter_label` | string | `"chat.filter_show"` | no | yes | `profiles.*.web_ui.list.filter_label` | wiring or display switch, read when the container is built |
| `web_ui.list.filter_icon` | string | `"filter"` | no | yes | `profiles.*.web_ui.list.filter_icon` | wiring or display switch, read when the container is built |
| `web_ui.list.clear_icon` | string | `"close"` | no | yes | `profiles.*.web_ui.list.clear_icon` | wiring or display switch, read when the container is built |
| `web_ui.sidebar.state_storage` | enum | `"device"` | no | yes | `profiles.*.web_ui.sidebar.state_storage` | wiring or display switch, read when the container is built |
| `web_ui.sidebar.section_counts` | bool | `false` | no | yes | `profiles.*.web_ui.sidebar.section_counts` | wiring or display switch, read when the container is built |
| `web_ui.sidebar.conversations_actions` | list | `[]` | no | yes | `profiles.*.web_ui.sidebar.conversations_actions` | wiring or display switch, read when the container is built |
| `web_ui.explore.filter_bar` | bool | `false` | no | yes | `profiles.*.web_ui.explore.filter_bar` | wiring or display switch, read when the container is built |
| `web_ui.templates.page` | string | `"@NowoChatKitBundle/page.html.twig"` | no | yes | `profiles.*.web_ui.templates.page` | wiring or display switch, read when the container is built |
| `cache_pool` | string | `"cache.app"` | no | yes | `profiles.*.cache_pool` | mapping, storage or service wiring |
| `reactions` | list | `["👍", "❤️", "😂", "😮", "😢", "🎉"]` | no | yes | `profiles.*.reactions` | wiring or display switch, read when the container is built |
| `reaction_skin_tones` | bool | `false` | no | yes | `profiles.*.reaction_skin_tones` | 2.50: the reaction rule and the dock picker, read when the container is built |
| `icon_set` | enum | `"ux_icon"` | no | yes | `profiles.*.icon_set` | wiring or display switch, read when the container is built |
| `icons` | map | (see below) | no | yes | `profiles.*.icons` | wiring or display switch, read when the container is built |
| `dock.overlay` | enum | `"hide"` | no | yes | `profiles.*.dock.overlay` | wiring or display switch, read when the container is built |
| `dock.watch_aria_modal` | bool | `false` | no | yes | `profiles.*.dock.watch_aria_modal` | wiring or display switch, read when the container is built |
| `dock.secret_handoff` | bool | `false` | no | yes | `profiles.*.dock.secret_handoff` | wiring or display switch, read when the container is built |
| `attachments.enabled` | bool | `false` | no | yes | `profiles.*.attachments.enabled` | wiring or display switch, read when the container is built |
| `attachments.scanner` | string | `null` | no | yes | `profiles.*.attachments.scanner` | security control |
| `attachments.policy` | string | `null` | no | yes | `profiles.*.attachments.policy` | security control |
| `attachments.scope_resolver` | string | `null` | no | yes | `profiles.*.attachments.scope_resolver` | security control |
| `attachments.storage` | string | `null` | no | yes | `profiles.*.attachments.storage` | wiring or display switch, read when the container is built |
| `attachments.previews.provider` | string | `null` | no | yes | `profiles.*.attachments.previews.provider` | wiring or display switch, read when the container is built |
| `attachments.previews.builtin_images` | bool | `true` | no | yes | `profiles.*.attachments.previews.builtin_images` | wiring or display switch, read when the container is built |
| `attachments.files_tab` | bool | `true` | no | yes | `profiles.*.attachments.files_tab` | wiring or display switch, read when the container is built |
| `attachments.types` | list | (see below) | no | yes | `profiles.*.attachments.types` | wiring or display switch, read when the container is built |
| `attachments.extra_types` | map | `[]` | no | yes | `profiles.*.attachments.extra_types` | wiring or display switch, read when the container is built |
| `bots` | map | `[]` | no | yes | `profiles.*.bots` | wiring or display switch, read when the container is built (2.16) |
| `attachments.scan.unscannable` | enum | `"block"` | no | yes | `profiles.*.attachments.scan.unscannable` | security control |
| `attachments.download.bind_session` | bool | `true` | no | yes | `profiles.*.attachments.download.bind_session` | security control |
| `attachments.audit_downloads` | bool | `false` | no | yes | `profiles.*.attachments.audit_downloads` | wiring or display switch, read when the container is built |
| `attachments.limits.uploads_per_minute` | int | `20` | no | yes | `profiles.*.attachments.limits.uploads_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `attachments.limits.upload_bytes_per_hour` | int | `524288000` | no | yes | `profiles.*.attachments.limits.upload_bytes_per_hour` | rate limiter, built with the container: a change needs a rebuild |
| `attachments.limits.downloads_per_minute` | int | `600` | no | yes | `profiles.*.attachments.limits.downloads_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `links.enabled` | bool | `true` | no | yes | `profiles.*.links.enabled` | wiring or display switch, read when the container is built |
| `links.allow_http` | bool | `false` | no | yes | `profiles.*.links.allow_http` | security control |
| `links.channel_managers` | enum | `"members"` | no | yes | `profiles.*.links.channel_managers` | wiring or display switch, read when the container is built |
| `links.providers` | map | (see below) | no | yes | `profiles.*.links.providers` | wiring or display switch, read when the container is built |
| `unfurls.enabled` | bool | `false` | no | yes | `profiles.*.unfurls.enabled` | wiring or display switch, read when the container is built |
| `unfurls.fetcher` | string | `null` | no | yes | `profiles.*.unfurls.fetcher` | wiring or display switch, read when the container is built |
| `client_api.principal_resolver` | string | `null` | no | yes | `profiles.*.client_api.principal_resolver` | security control |
| `channels.enabled` | bool | `false` | no | yes | `profiles.*.channels.enabled` | wiring or display switch, read when the container is built |
| `channels.key_prefix` | string | `"chatkit:"` | no | yes | `profiles.*.channels.key_prefix` | wiring or display switch, read when the container is built |
| `channels.policy` | string | `null` | no | yes | `profiles.*.channels.policy` | security control |
| `channels.group_source` | string | `null` | no | yes | `profiles.*.channels.group_source` | security control |
| `channels.import_source` | string | `null` | no | yes | `profiles.*.channels.import_source` | wiring or display switch, read when the container is built |
| `channels.discovery_source` | string | `null` | no | yes | `profiles.*.channels.discovery_source` | wiring or display switch, read when the container is built |
| `channels.max_rules_per_request` | int | `50` | no | yes | `profiles.*.channels.max_rules_per_request` | wiring or display switch, read when the container is built |
| `channels.trash_days` | int | `30` | no | yes | `profiles.*.channels.trash_days` | wiring or display switch, read when the container is built |
| `channels.undeletable_names` | list | `[]` | no | yes | `profiles.*.channels.undeletable_names` | security control |
| `client_api.context_policy` | string | `null` | no | yes | `profiles.*.client_api.context_policy` | security control |
| `client_api.feature_policy` | string | `null` | no | yes | `profiles.*.client_api.feature_policy` | security control |
| `client_api.web_context_resolver` | string | `null` | no | yes | `profiles.*.client_api.web_context_resolver` | wiring or display switch, read when the container is built |
| `client_api.token_revoker` | string | `null` | no | yes | `profiles.*.client_api.token_revoker` | security control |
| `client_api.writes` | bool | `false` | no | yes | `profiles.*.client_api.writes` | security control |
| `client_api.contacts` | bool | `null` | no | yes | `profiles.*.client_api.contacts` | security control |
| `client_api.card_actions` | bool | `false` | no | yes | `profiles.*.client_api.card_actions` | security control |
| `client_api.host_entries` | bool | `false` | no | yes | `profiles.*.client_api.host_entries` | security control |
| `client_api.link_previews` | bool | `false` | no | yes | `profiles.*.client_api.link_previews` | security control |
| `client_api.support` | bool | `false` | no | yes | `profiles.*.client_api.support` | security control |
| `client_api.support_agents` | bool | `false` | no | yes | `profiles.*.client_api.support_agents` | security control |
| `client_api.agent_tickets_need_support` | bool | `false` | no | yes | `profiles.*.client_api.agent_tickets_need_support` | security control |
| `client_api.prefix` | string | `"/api"` | no | yes | `profiles.*.client_api.prefix` | wiring or display switch, read when the container is built |
| `client_api.context_header` | string | `"X-Chat-Context"` | no | yes | `profiles.*.client_api.context_header` | wiring or display switch, read when the container is built |
| `client_api.limits.per_ip_per_minute` | int | `300` | no | yes | `profiles.*.client_api.limits.per_ip_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `client_api.limits.per_token_per_minute` | int | `60` | no | yes | `profiles.*.client_api.limits.per_token_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `client_api.limits.writes_per_token_per_minute` | int | `30` | no | yes | `profiles.*.client_api.limits.writes_per_token_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `client_api.limits.previews_per_person_per_minute` | int | `60` | no | yes | `profiles.*.client_api.limits.previews_per_person_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `client_api.limits.presence_per_token_per_minute` | int | `5` | no | yes | `profiles.*.client_api.limits.presence_per_token_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `client_api.limits.contacts_per_person_per_minute` | int | `60` | no | yes | `profiles.*.client_api.limits.contacts_per_person_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `search.enabled` | bool | `false` | no | yes | `profiles.*.search.enabled` | wiring or display switch, read when the container is built |
| `search.dock_entry` | bool | `true` | no | yes | `profiles.*.search.dock_entry` | wiring or display switch, read when the container is built |
| `search.conversation_entry` | bool | `true` | no | yes | `profiles.*.search.conversation_entry` | wiring or display switch, read when the container is built |
| `search.fulltext` | bool | `true` | no | yes | `profiles.*.search.fulltext` | wiring or display switch, read when the container is built |
| `search.postgresql_config` | string | `"simple"` | no | yes | `profiles.*.search.postgresql_config` | wiring or display switch, read when the container is built |
| `search.mysql_min_token_length` | int | `3` | no | yes | `profiles.*.search.mysql_min_token_length` | wiring or display switch, read when the container is built |
| `search_kit.enabled` | bool | `false` | no | yes | `profiles.*.search_kit.enabled` | wiring or display switch, read when the container is built |
| `search_kit.priority` | int | `30` | no | yes | `profiles.*.search_kit.priority` | wiring or display switch, read when the container is built |
| `search_kit.messages.enabled` | bool | `true` | no | yes | `profiles.*.search_kit.messages.enabled` | wiring or display switch, read when the container is built |
| `search_kit.messages.max_candidates` | int | `100` | no | yes | `profiles.*.search_kit.messages.max_candidates` | wiring or display switch, read when the container is built |
| `channels.create_on_list` | bool | `true` | no | yes | `profiles.*.channels.create_on_list` | 2.18.1: the lists create missing channel rows (`ChatChannelOpeningEvent` origin `list`); false = no write on a list |
| `import.enabled` | bool | `false` | no | yes | `profiles.*.import.enabled` | 2.25: import facade (spec 011) |
| `import.policy` | string | `null` | no | yes | `profiles.*.import.policy` | 2.25: import facade (spec 011) |
| `import.chunk_size` | int | `200` | no | yes | `profiles.*.import.chunk_size` | 2.25: import facade (spec 011) |
| `import.chunk_bytes` | int | `2097152` | no | yes | `profiles.*.import.chunk_bytes` | 2.25: import facade (spec 011) |
| `import.max_guests` | int | `500` | no | yes | `profiles.*.import.max_guests` | 2.25: import facade (spec 011) |
| `import.lease_seconds` | int | `120` | no | yes | `profiles.*.import.lease_seconds` | 2.25: import facade (spec 011) |
| `import.replace_policy` | string | `null` | no | yes | `profiles.*.import.replace_policy` | 2.45: replace port |
| `import.merge_batch` | int | `500` | no | yes | `profiles.*.import.merge_batch` | 2.45: merge / replace steps |
| `import.step_budget_ms` | int | `20000` | no | yes | `profiles.*.import.step_budget_ms` | 2.45: merge / replace steps |
| `import.abandon_after_hours` | int | `24` | no | yes | `profiles.*.import.abandon_after_hours` | 2.50: the import sweep |
| `search_kit.channels.enabled` | bool | `true` | no | yes | `profiles.*.search_kit.channels.enabled` | wiring or display switch, read when the container is built |
| `search_kit.channels.priority` | int | `35` | no | yes | `profiles.*.search_kit.channels.priority` | wiring or display switch, read when the container is built |
| `search_kit.channels.max_candidates` | int | `100` | no | yes | `profiles.*.search_kit.channels.max_candidates` | wiring or display switch, read when the container is built |
| `search_kit.channels.direct_scan` | int | `200` | no | yes | `profiles.*.search_kit.channels.direct_scan` | wiring or display switch, read when the container is built |
| `message_menu.quick_reactions.emojis` | list | (see below) | no | yes | `profiles.*.message_menu.quick_reactions.emojis` | wiring or display switch, read when the container is built |
| `message_menu.quick_reactions.picker` | bool | `true` | no | yes | `profiles.*.message_menu.quick_reactions.picker` | wiring or display switch, read when the container is built |
| `message_menu.copy_text` | bool | `true` | no | yes | `profiles.*.message_menu.copy_text` | wiring or display switch, read when the container is built |
| `message_menu.quote.enabled` | bool | `true` | no | yes | `profiles.*.message_menu.quote.enabled` | wiring or display switch, read when the container is built |
| `message_menu.mark_unread` | bool | `true` | no | yes | `profiles.*.message_menu.mark_unread` | wiring or display switch, read when the container is built |
| `message_menu.save.enabled` | bool | `false` | no | yes | `profiles.*.message_menu.save.enabled` | wiring or display switch, read when the container is built |
| `message_menu.save.dock_entry` | bool | `true` | no | yes | `profiles.*.message_menu.save.dock_entry` | wiring or display switch, read when the container is built |
| `message_menu.message_info.enabled` | bool | `false` | no | yes | `profiles.*.message_menu.message_info.enabled` | wiring or display switch, read when the container is built |
| `message_menu.message_info.read_times` | bool | `true` | no | yes | `profiles.*.message_menu.message_info.read_times` | wiring or display switch, read when the container is built |
| `message_menu.message_info.own_messages_only` | bool | `true` | no | yes | `profiles.*.message_menu.message_info.own_messages_only` | wiring or display switch, read when the container is built |
| `message_menu.forward.enabled` | bool | `false` | no | yes | `profiles.*.message_menu.forward.enabled` | wiring or display switch, read when the container is built |
| `message_menu.forward.from_support` | bool | `false` | no | yes | `profiles.*.message_menu.forward.from_support` | wiring or display switch, read when the container is built |
| `message_menu.threads.enabled` | bool | `false` | no | yes | `profiles.*.message_menu.threads.enabled` | wiring or display switch, read when the container is built |
| `message_menu.threads.broadcast` | bool | `true` | no | yes | `profiles.*.message_menu.threads.broadcast` | wiring or display switch, read when the container is built |
| `message_menu.edit_history.enabled` | bool | `false` | no | yes | `profiles.*.message_menu.edit_history.enabled` | wiring or display switch, read when the container is built |
| `message_menu.order` | list | (see below) | no | yes | `profiles.*.message_menu.order` | wiring or display switch, read when the container is built |
| `status_presets.quick` | list | (see below) | no | yes | `profiles.*.status_presets.quick` | wiring or display switch, read when the container is built |
| `status_presets.more` | list | (see below) | no | yes | `profiles.*.status_presets.more` | wiring or display switch, read when the container is built |
| `support.ticket_prefix` | string | `"SUP-"` | no | yes | `profiles.*.support.ticket_prefix` | renumbers existing tickets |
| `support.ticket_digits` | int | `6` | no | yes | `profiles.*.support.ticket_digits` | renumbers existing tickets |
| `support.emojis` | bool | `true` | no | yes | `profiles.*.support.emojis` | wiring or display switch, read when the container is built |
| `support.translation_domain` | string | `"NowoChatKitBundle"` | no | yes | `profiles.*.support.translation_domain` | wiring or display switch, read when the container is built |
| `support.topics` | list | (see below) | no | yes | `profiles.*.support.topics` | wiring or display switch, read when the container is built |
| `limits.send_per_minute` | int | `30` | no | yes | `profiles.*.limits.send_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.actions_per_minute` | int | `240` | no | yes | `profiles.*.limits.actions_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.typing_per_minute` | int | `30` | no | yes | `profiles.*.limits.typing_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.reads_per_minute` | int | `600` | no | yes | `profiles.*.limits.reads_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.references_per_minute` | int | `120` | no | yes | `profiles.*.limits.references_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.buzz_interval_seconds` | int | `15` | no | yes | `profiles.*.limits.buzz_interval_seconds` | rate limiter, built with the container: a change needs a rebuild |
| `limits.buzz_per_minute` | int | `10` | no | yes | `profiles.*.limits.buzz_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.searches_per_minute` | int | `30` | no | yes | `profiles.*.limits.searches_per_minute` | rate limiter, built with the container: a change needs a rebuild |
| `limits.mention_all_per_hour` | int | `6` | no | yes | `profiles.*.limits.mention_all_per_hour` | rate limiter, built with the container: a change needs a rebuild |
| `runtime_settings.source` | enum | `"config"` | no | yes | `runtime_settings.source` | selects the provider (wiring) |
| `runtime_settings.allowed_hosts` | list | `[]` | no | yes | `runtime_settings.allowed_hosts` | security control (allow-list of DB links) |

Runtime ranges (the Instance Settings form uses the same): `retention_days` 30..36500 (never clamped: out of range fails
the purge), `support_close_after_days` 0..36500, `support_resume_after_days` 1..36500, `auto_reply_interval_hours`
1..8760, `digest_delay_minutes` and `digest_interval_minutes` 1..525600, `attachments_pending_ttl_hours` 1..720; links at
most 2048 characters. The array defaults "(see below)" are `Configuration::DEFAULT_ICONS`,
`Configuration::DEFAULT_STATUS_PRESETS`, `Configuration::DEFAULT_LINK_PROVIDERS`, `Configuration::DEFAULT_SUPPORT_TOPICS`,
`Configuration::DEFAULT_QUICK_REACTIONS`, `Configuration::MESSAGE_MENU_ITEMS` and `ChatAttachmentTypes::DEFAULT_GROUPS`.

## Message origins and after-commit side effects (2.20)

```yaml
nowo_chat_kit:
    profiles:
        default:
            origins:
                labels:                      # origin slug => translation key (domain NowoChatKitBundle)
                    mcp: app.chat.via_assistant
            defer_side_effects_to_commit: false   # opt-in in 2.x (DBAL 4); the default in 3.0
```

- `origins.labels` (default `{}`): the label of the "via agent" badge per origin. Keys follow
  `^[a-z][a-z0-9_-]{0,31}$`, values are translation keys (`[A-Za-z0-9_.-]`, at most 120 characters). An origin without
  a label shows `chat.origin.agent`. See [USAGE](USAGE.md#messages-written-through-an-agent-220).
- `defer_side_effects_to_commit` (default `false`): hold ChatKit's report events, realtime publishes and push /
  notification dispatch caused by a write inside the application's open transaction until the outermost commit, and drop
  them on rollback. See [CONCURRENCY](CONCURRENCY.md#side-effects-after-the-applications-commit-220). Requires DBAL 4. Refusals
  and security signals (`ChatImmediateEventInterface`) are never held. **Not compatible with DBAL `autoCommit: false`
  on the application's connection:** the nesting level never returns to 0 there, so no safe point runs and the held
  effects are dropped at the next request (logged as a warning). Leave the option off for such a connection.

## Rate limits

Prepended as `framework.rate_limiter` limiters (sliding window), keyed by the user's public id. They are env-only (2.14,
REQ-RUNTIME-004): the limiters are built with the container, so a change needs a rebuild.

| Key | Limiter | Default |
| --- | --- | --- |
| `limits.send_per_minute` | `nowo_chat_send` | 30 |
| `limits.actions_per_minute` | `nowo_chat_action` (opens, reads, edits, reactions, presence) | 240 |
| `limits.typing_per_minute` | `nowo_chat_typing` (over the limit: dropped silently) | 30 |
| `limits.reads_per_minute` | `nowo_chat_read` (list, messages, contacts, realtime token) | 600 |
| `limits.references_per_minute` | `nowo_chat_reference` (`/` command menu and `#` search) | 120 |
| `limits.buzz_interval_seconds` | `nowo_chat_buzz` (per conversation) | 15 |
| `limits.buzz_per_minute` | `nowo_chat_buzz_global` | 10 |
| `limits.searches_per_minute` | `nowo_chat_search` (1.37, at least 3: message searches of the page and the API, key `nowo_chat_search_page_<public id>`, 2.31: also every client API `GET search/messages` of the person; the SearchKit palette has its own bucket of the same size, key `nowo_chat_search_palette_<public id>`, one token per call since 1.38; 1.38: the SearchKit Conversations group has its own bucket too, key `nowo_chat_search_conversations_<public id>`, one token per call) | 30 |
| `limits.mention_all_per_hour` | `nowo_chat_mention_all` (1.24: `@channel` / `@here` per writer, when the channel provider allows them; over it the message is sent without the group mention) | 6 |

## Attachments (2.7)

```yaml
nowo_chat_kit:
  profiles:
    default:
      attachments:
        enabled: false                 # off by default
        scanner: ~                     # ChatAttachmentScannerInterface service id; required with enabled
        policy: ~                      # ChatAttachmentPolicyInterface service id (FR-010): deny unless it allows; null: writers may attach
        scope_resolver: ~              # ChatAttachmentScopeResolverInterface service id (bucket scope and owner)
        storage: ~                     # 2.12: ChatAttachmentStorageInterface service id (your own storage); null: StorageKit
        previews:
          provider: ~                  # 2.12: ChatAttachmentPreviewProviderInterface service id (host previews in a sandbox)
          builtin_images: true         # 2.12: images without a host preview show inline (lightbox)
          url_ttl_seconds: 120         # 2.12: signed preview URL lifetime (30–600)
        files_tab: true                # 2.12: the "Files and links" tab and its routes
        max_bytes: 26214400            # 25 MiB; ceiling 100 MiB; also capped by PHP and StorageKit
        max_per_message: 10            # 1..20
        max_pending_per_user: 20       # drafts per person
        pending_ttl_hours: 24          # unsent drafts are removed by the sweep after this
        types: [image, pdf, text, markdown, code, office, audio, video]   # `archive` is opt-in
        extra_types: {}                # extension: media type (kind "other", always a download)
        scan:
          timeout_seconds: 60          # what the scanner is asked to answer within
          lease_seconds: 300           # one worker owns a file this long (> timeout_seconds)
          max_attempts: 5              # then `failed`, never served
          unscannable: block           # block | allow
          alert_after_seconds: 300     # ChatAttachmentScanOverdueEvent threshold (QB-259-2)
        download:
          url_ttl_seconds: 300         # signed URL lifetime
          bind_session: true           # web URLs need the reader's session (false: 5-minute bearer links with v=<public id>, see below)
          storage_ttl_seconds: 60      # StorageKit's pre-signed bucket URL
        audit_downloads: false         # ChatAttachmentDownloadedEvent
        limits:
          uploads_per_minute: 20       # limiter nowo_chat_attachment_upload
          upload_bytes_per_hour: 524288000   # limiter nowo_chat_attachment_bytes (counted in KiB)
          downloads_per_minute: 600    # limiter nowo_chat_attachment_download (previews share it)
      unfurls:                         # 2.12: link cards fetched by the host (ChatKit never fetches a URL)
        enabled: false
        fetcher: ~                     # ChatLinkUnfurlFetcherInterface service id; required with enabled (needs Messenger)
        max_per_message: 3             # 1..5
      web_ui:
        dock:
          secret_handoff: false        # 2.7: "Send as a secret" (also needs the host's probe listener)
```

With `download.bind_session: false` (audit ZCO-L3) a web URL needs no session: it carries the reader's public id in `v=` and, for its lifetime (`url_ttl_seconds`, 5 minutes by default), is a **bearer link** — whoever holds it downloads as that reader (spending that reader's budget), and the public id reaches access and proxy logs. Access is still re-checked live for that reader. Keep it `true` unless a non-session client (a native webview) needs it, and then keep `url_ttl_seconds` short.

The size limit is the smallest of `max_bytes`, PHP `upload_max_filesize` / `post_max_size` and StorageKit
`upload.files.max_bytes`; keep the web server's request body limit (Caddy / FrankenPHP `request_body max_size`) at or
above it. Needs symfony/messenger and, unless `storage` names your own `ChatAttachmentStorageInterface` (2.12),
nowo-tech/storage-kit-bundle ^2.2 (the build fails without them).

## Bots (2.16)

host application spec 275. The bots that may post cards through `ChatBotCardsInterface` (see USAGE, *Bot cards and card
actions*). Per profile; empty by default (no bot, nothing changes).

```yaml
nowo_chat_kit:
    bots:
        alerts:                             # the bot key: [a-z0-9_]{1,32}
            name: 'Project alerts'           # required, plain text, at most 60 characters
            avatar_url: null                # same-origin path (/…) or null for initials
            card_types: [issue_alert]       # required, at least one card type key
```

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `profiles.<name>.bots.<key>.name` | string | (required) | The name shown on the bot's cards. A host `ChatBotIdentityProviderInterface` may rename it per conversation. |
| `profiles.<name>.bots.<key>.avatar_url` | string\|null | `null` | Same-origin path of the picture; `null` shows the initial. |
| `profiles.<name>.bots.<key>.card_types` | list | (required) | Card types this bot posts. They become **bot-only**: people cannot send them. Each needs a `ChatCardProviderInterface`. |

Card action handlers (`ChatCardActionHandlerInterface`) need no configuration: tag or autoconfigure them.

## Client API (2.4)

The versioned, stateless client API for native clients. See [API.md](API.md) for the routes, the ports and the
`security.yaml` firewall.

```yaml
nowo_chat_kit:
    profiles:
        default:
            realtime_events: ids                     # required with context_policy and agent_tickets_need_support: ids-only hub events (Q-BD-13)
            client_api:
                principal_resolver: App\Chat\ClientTokens
                context_policy: App\Chat\ClientContexts
                feature_policy: App\Chat\ClientFeatures     # 2.38: features and conversation kinds per person and context (default: everything)
                token_revoker: App\Chat\ClientTokenRevoker   # 2.4.1: POST logout revokes the token
                writes: true                         # 2.5: send, thread reply, reactions, edit/delete own (chat:write)
                contacts: ~                          # 2.28: search people, open direct conversations (true without context_policy)
                card_actions: false                  # 2.30: card actions through the client API (check your handlers first)
                host_entries: false                  # 2.35: composer actions and menu entries through the client API (check your providers first)
                link_previews: false                 # 2.35: the host's link previews through the client API (check your provider first)
                support: false                       # 2.36: own support tickets through the client API (check your topic provider and ticket listeners first)
                prefix: /api                         # → /api/chat/v1
                context_header: X-App-Context
                limits: { per_ip_per_minute: 300, per_token_per_minute: 60, writes_per_token_per_minute: 30 }
```

It adds three limiters, `nowo_chat_client_ip`, `nowo_chat_client_token` and (2.5) `nowo_chat_client_write`. The client
API also uses the person's own `nowo_chat_read` (reads), `nowo_chat_action` (read marks and every write) and (2.5)
`nowo_chat_send` (messages and thread replies) budgets, shared with the web UI.
2.28 adds `nowo_chat_client_contacts` (searches of people, per person).

## Table names

The bundle maps its tables as `nowo_chat_<name>`. Two options change that, applied in this order:

1. `doctrine.table_name_prefix` replaces the `nowo_chat_` part of each table, index and unique-constraint name.
2. `doctrine.table_prefix` is prepended to the result.

| `table_name_prefix` | `table_prefix` | Message table | Created-at index | UUID unique |
|---|---|---|---|---|
| `nowo_chat_` (default) | `''` (default) | `nowo_chat_message` | `idx_nowo_chat_message_created` | `uniq_nowo_chat_message_uuid` |
| `chat_` | `''` | `chat_message` | `idx_chat_message_created` | `uniq_chat_message_uuid` |
| `nowo_chat_` | `app_` | `app_nowo_chat_message` | `app_idx_nowo_chat_message_created` | `app_uniq_nowo_chat_message_uuid` |
| `chat_` | `app_` | `app_chat_message` | `app_idx_chat_message_created` | `app_uniq_chat_message_uuid` |

The tables are `conversation`, `message`, `message_mention`, `participant`, `quick_reply`, `reaction`, `ticket_counter` (1.30) and
`user_settings`. Doctrine derives the `IDX_*` / `FK_*` names of the foreign keys from the table name, so they change
with it. Changing either option on an existing database needs a migration; [UPGRADING](UPGRADING.md#to-1220) has the
rename statements.

```yaml
nowo_chat_kit:
    profiles:
        default:
            doctrine:
                table_name_prefix: chat_
```

Rules (REQ-ORM-002):

- Both options match `/^[a-z][a-z0-9_]*\z/` (`table_prefix` may be empty). Together they may not make any table,
  index, unique or PostgreSQL sequence name longer than 63 characters, i.e. at most 38 characters for
  `table_prefix` + `table_name_prefix`. Both are checked when the container is built. `%env()%` is **not supported** for either option (the table names are part of the schema, and every published table-name parameter must come from a validated literal): the container build fails.
- The table names are **global**: only the default profile's `doctrine` options apply. Another profile may repeat
  them; a different value fails the container build.

Container parameters with the resolved physical names, for host SQL (GDPR erasers, reports):

| Parameter | Default value | With `table_name_prefix: chat_` |
|---|---|---|
| `nowo_chat_kit.doctrine.table.conversation` | `nowo_chat_conversation` | `chat_conversation` |
| `nowo_chat_kit.doctrine.table.message` | `nowo_chat_message` | `chat_message` |
| `nowo_chat_kit.doctrine.table.message_mention` | `nowo_chat_message_mention` | `chat_message_mention` |
| `nowo_chat_kit.doctrine.table.participant` | `nowo_chat_participant` | `chat_participant` |
| `nowo_chat_kit.doctrine.table.quick_reply` | `nowo_chat_quick_reply` | `chat_quick_reply` |
| `nowo_chat_kit.doctrine.table.reaction` | `nowo_chat_reaction` | `chat_reaction` |
| `nowo_chat_kit.doctrine.table.ticket_counter` (1.30) | `nowo_chat_ticket_counter` | `chat_ticket_counter` |
| `nowo_chat_kit.doctrine.table.user_settings` | `nowo_chat_user_settings` | `chat_user_settings` |
| `nowo_chat_kit.doctrine.tables` | map of the keys above to the names | |

Inside the bundle every query takes the names from the Doctrine metadata, never from literals.

## User references (1.24)

```yaml
nowo_chat_kit:
    profiles:
        default:
            doctrine:
                user_reference: id   # default: relation
```

| | `relation` (default) | `id` |
|---|---|---|
| User columns (`author_id`, `user_id`, `support_owner_id`, `assignee_id`, `resolved_by_id`, `deleted_by_id`, `pinned_by_id`, `created_by_id`) | integer, foreign key to your user table | `VARCHAR(64)` holding `ChatUserInterface::getId()` as text, no foreign key |
| `resolve_target_entities` | `ChatUserInterface` → `user_class` | none (`user_class` optional) |
| Your chat user | a Doctrine entity | any object implementing `ChatUserInterface` (a DTO, a read model) |
| Loading users | joined with the rows | one `ChatDirectoryInterface::findByIds()` call per batch of rows (memoized per request) |
| Deleting a user | foreign keys cascade / set null | nothing happens: call `ChatPersonalData::erase()` from your account deletion |
| A row whose user is gone | removed by the database | nullable relations read null ("Deleted user"); participant, reaction, mention, settings and quick-reply rows get an `UnresolvedChatUser` (never reachable, a hashed public id) until erased |

In id mode the indexes the foreign keys gave are mapped explicitly (`idx_nowo_chat_msg_author`,
`idx_nowo_chat_msg_deleted_by`, `idx_nowo_chat_msg_pinned_by`, `idx_nowo_chat_conv_resolved_by`,
`idx_nowo_chat_conv_link_by`, `idx_nowo_chat_reaction_user`; renamed by `table_name_prefix` / `table_prefix`), and every
entity exposes `get<Relation>Reference()` (e.g. `ChatMessage::getAuthorReference()`) to read the stored id without
loading the user. [UPGRADING](UPGRADING.md#to-1240) has the migration.

1.27: **string references** (`doctrine.user_reference: string`). Every chat user implements
`ChatUserReferenceInterface` and is stored by its `getChatUserReference()` (1–64 characters, refused with whitespace at
either end or control / format characters), loaded through `ChatUserReferenceDirectoryInterface::findByReferences()`
(every answer re-checked byte for byte), and compared exactly everywhere; direct pairs keep both references in
`direct_user_low` / `direct_user_high`. On MySQL / MariaDB every user reference column must have the binary NO PAD
collation: the bundle checks it once per request and refuses to work until the `ALTER` of
[UPGRADING](UPGRADING.md#to-1280) has run. Integer-id users are refused in this mode (and reference users in `id`
mode). The `relation` and `id` modes are unchanged.

## Private entity manager

```yaml
nowo_chat_kit:
    profiles:
        default:
            doctrine:
                entity_manager: default        # the manager that maps the chat entities
```

Opt-in from 1.27 (`private_entity_manager: true`), the only mode since 2.0. Up to 1.26 (and in 1.x without the option)
every chat write flushed your default entity manager, so it also wrote whatever your application had left pending
there, and a failed chat write closed your manager. Now:

- every ChatKit service reads and writes through `ChatKitEntityManager`, a private manager created on the connection,
  mapping, caches, proxies and event manager of `entity_manager`. The tables do not move and the Doctrine listeners
  (the bundle's and yours) still run. Your services keep your manager;
- a chat write never flushes, clears or closes your manager. A failed chat write closes only the private manager,
  created again on the next call;
- the connection is shared: inside a transaction you opened, the chat rows are part of it, and the bundle's own
  transactions and bulk statements become savepoints (`nowo_chat_kit_*`); when rolling back to such a savepoint fails,
  the original exception is rethrown;
- the private manager is dropped at every request, Messenger message and console command boundary (after the memos;
  `ChatRequestBoundaryListener`) and at `kernel.reset`. Changes still pending then are discarded and logged as a
  warning by entity class and count (never a value);
- with doctrine/dbal 4, a rollback that undid rows the private manager wrote replaces it before its next use (DBAL
  middleware on the source connection only); with DBAL 3 it is replaced at the next boundary;
- the SQL filters enabled on your manager are mirrored on the private one on every call;
- in `relation` mode, your user objects on chat rows (the security user, a user your code loaded) are replaced on the
  row by the private manager's reference to the same id before each flush; your instance is never written. Users read
  back from chat rows are the private manager's instances: compare users by id, never with `===`. 2.0: the id is taken
  from your manager's unit of work (an uninitialised proxy is never loaded for it); a user you persisted but did not
  flush yet, or never persisted, fails with a `LogicException` ("… is not saved yet … Flush your own entity manager
  first") before anything is written, and so does one whose row ChatKit cannot see (with a single-table-inheritance
  `user_class`: deleted, filtered or of another subclass);
- chat rows you load through **your** manager and hand to the chat services (a route value resolver, your own query)
  are loaded again by id in the private manager (`ChatNotFoundException` when the row is gone), never inserted again.
  Your copy is not updated by the chat write;
- the reverse is not saved: a chat row loaded through ChatKit's repository services (which use the private manager)
  that you change and then flush with **your** manager is not written (the private manager drops it at the next
  boundary, with a warning in the log). Change chat rows through the ChatKit services (`ChatServiceInterface`,
  `ChatMessagingInterface`, …);
- your own entities may point at chat rows: use `$yourManager->getReference(ChatConversation::class, $id)` (or a row
  your manager loaded) and flush your manager.

`private_entity_manager: false` fails the container build since 2.0; `true` is accepted as a deprecated no-op until
3.0. The 1.39 host-flush probe ("Your pending changes to App\X were flushed by NowoChatKitBundle; 2.0 no longer does.")
is gone with the mode it reported on; its entries on 1.x are your migration list (see UPGRADING).

## Container parameters

`nowo_chat_kit.default_profile`, `nowo_chat_kit.profiles` and, for the default profile, `nowo_chat_kit.<key>` for each
key above (`user_class`, `retention_days`, `realtime`, `push`, `push_url`, `push_icon`, `push_preview`, `cache_pool`, `web_ui`, `web_ui.layout_template`, `web_ui.templates.page`, `web_ui.assets`, `web_ui.page.full_height`, `web_ui.page.open_recent` and `web_ui.dock.sidebar_sections` (1.25), `web_ui.dock.dialog_runtime` (1.26), `web_ui.message_context_menu` (1.33), `web_ui.list.*`, `web_ui.sidebar.*`, `web_ui.page.empty_state.*` and `web_ui.explore.filter_bar` (2.26), `doctrine.table_prefix`, `doctrine.table_name_prefix`, `doctrine.tables`, `doctrine.table.<key>`,
`reactions`, `icon_set`, `icons`, `presence_ttl`, `auto_away_minutes`, `status_presets`, `max_pins`, `auto_reply_interval_hours`, `limits`, `digest`, `support`, `dock`, and `support.<key>` for each support key).
Since 2.4: `nowo_chat_kit.realtime_events`, `nowo_chat_kit.client_api.enabled` (a principal resolver is configured), `nowo_chat_kit.client_api.prefix`, `nowo_chat_kit.client_api.v1_path_prefix` (`<prefix>/chat/v1`, for `security.yaml` patterns) and `nowo_chat_kit.client_api.context_header`. Since 2.5: `nowo_chat_kit.client_api.writes` (writes on, with the API on). Since 2.28: `nowo_chat_kit.client_api.contacts` (`client_api.contacts` resolved: people are offered, in a context still only with the port). Since 2.30: `nowo_chat_kit.client_api.card_actions` (`client_api.card_actions` with the API on). Since 2.35: `nowo_chat_kit.client_api.host_entries` and `nowo_chat_kit.client_api.link_previews` (`client_api.host_entries` / `client_api.link_previews` with the API on). Since 2.36: `nowo_chat_kit.client_api.support` (`client_api.support` with the API on). Since 2.37: `nowo_chat_kit.client_api.support_agents` (`client_api.support_agents` with `client_api.support` and the API on) and `nowo_chat_kit.client_api.agent_tickets_need_support`.
Since 1.32, `nowo_chat_kit.runtime.retention_days` holds the `runtime.retention_days` setting id (null when not set).
Since 2.18.1: `nowo_chat_kit.channels.create_on_list`.
Since 2.25: `nowo_chat_kit.import.enabled`, `nowo_chat_kit.import.policy`, `nowo_chat_kit.import.chunk_size`, `nowo_chat_kit.import.chunk_bytes`, `nowo_chat_kit.import.max_guests` and `nowo_chat_kit.import.lease_seconds`; since 2.45 `nowo_chat_kit.import.replace_policy`, `nowo_chat_kit.import.merge_batch` and `nowo_chat_kit.import.step_budget_ms`.
Since 2.14: `nowo_chat_kit.runtime_settings.source`, `nowo_chat_kit.runtime_settings.allowed_hosts` and `nowo_chat_kit.attachments.pending_ttl_hours`. These parameters are the configured values: services that read a runtime setting ask `ChatKitConfigProviderInterface` instead.

## Timeouts

The bundle itself opens no subprocess and no outbound HTTP connection, and has no timeout option of its own. The only
blocking call in a web request is the **Mercure publish**, made through the application's `HubInterface` and its Symfony
HttpClient; Web Push and email run in Messenger workers through the host's senders. Configure the deadlines so the
innermost one fires first (REQ-RUNTIME-001):

| Layer (innermost first) | Setting | Demo value |
| --- | --- | --- |
| Mercure hub HTTP client | `framework.http_client.default_options.timeout` (or a scoped client for the hub) | 5 s |
| PHP | `max_execution_time` | 30 s |
| FrankenPHP / Caddy | `servers { timeouts { write … } }`; `frankenphp { max_wait_time … }` | write 60 s; max_wait_time 30 s |

```yaml
# config/packages/framework.yaml
framework:
    http_client:
        default_options:
            timeout: 5     # below max_execution_time
```

Rule: **HTTP client < PHP `max_execution_time` < FrankenPHP / Caddy write timeout** (and `max_wait_time` when workers
are used). Raise them together. A failed or timed-out publish is logged and never fails the user's request: clients
catch up by polling. Set HTTP / SMTP timeouts in your `ChatPushSenderInterface` / `ChatDigestSenderInterface`
implementations (Messenger workers). See also [USAGE — Timeouts](USAGE.md#timeouts) and
[DEMO-FRANKENPHP — Timeouts](DEMO-FRANKENPHP.md#timeouts).

## CSRF token ids

The JSON API checks the `X-CSRF-TOKEN` header against the token id **`nowo_chat`**; the full-page message form uses
**`nowo_chat_page`**. Both must stay **session** tokens (Symfony's default).

> **Warning:** do **not** add `nowo_chat` (or `nowo_chat_page`) to `framework.csrf_protection.stateless_token_ids`.
> `SameOriginCsrfTokenManager` keeps the double-submit state of stateless ids in the session, and signing in
> regenerates the session, so every chat request after sign-in is refused (the log reads "double-submit info was used
> in a previous request but is now missing"). Keep the chat ids out of that list; the 1.26 token refresh
> (`GET {prefix}/api/csrf`) plus one retry of the refused write is the supported recovery when a session loses its token.

```yaml
# config/packages/framework.yaml
framework:
    csrf_protection:
        # Your own stateless ids only; never nowo_chat / nowo_chat_page.
        stateless_token_ids: ['submit', 'authenticate', 'logout']
```

See [SECURITY — Host responsibilities](SECURITY.md#host-responsibilities-residual-risks).

## FormKit profile

Every chat form type (`ChatPageMessageType`, `ChatDockSearchType`, `ChatDockComposerType`, `ChatDockEditType`,
`ChatDockStatusType`, `ChatPreferencesType`) is a FormKit Type (`#[FormKitConfig('chat_kit')]`, REQ-TWIG-005 rule 11).
Its field defaults come from the FormKit profile **`nowo_form_kit.profiles.chat_kit`**, which the bundle prepends unless
you define it:

```yaml
# config/packages/nowo_form_kit.yaml — define the profile to override the bundle default (nothing is prepended then)
nowo_form_kit:
    profiles:
        chat_kit:
            alias: chat_kit
            translation_domain: NowoChatKitBundle
            auto_help: false
            auto_placeholder: false
            defaults:
                attr: {}
                row_attr: {}
            field_types: {}   # e.g. textarea: { attr: { class: my-input } }
```

- No framework classes by default (REQ-UI-003): the UiKit form theme paints the fields. Options a type sets itself (the dock `nowo-chat-*` classes, `data-part` hooks, explicit labels) win over the profile.
- `ChatDockStatusType` labels arrive translated in the dock locale, so its fields keep `translation_domain: false`.
- The profile does not change your `nowo_form_kit.default_profile`.

