# Feature specification: client API, the client feature policy and the support only mode (2.38.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.38.0, unreleased)
**Design**: agreed with the host team (D-20261223-07: a host port deciding which client API features and conversation
kinds a person may use in a context, and the "support only" mode; D-20261223-03: the sidebar keys of `GET person`, the
note on host sidebar sections and the stored folds of hidden sections). **Plan**: [`plan.md`](plan.md) · **Tasks**:
[`tasks.md`](tasks.md) · **Reference**: [`docs/API.md`](../../docs/API.md#client-feature-policy-238)

## Summary

Until now the client API offered a person everything the server's switches and the token's scopes allowed. A host that
gives some people only support (a customer who may open and follow their own tickets, nothing else) had no way to say
so per person and per context. A new optional host port, `ChatClientFeaturePolicyInterface`, answers for each request
which client API features (the `me.features` names) and which conversation kinds the person may use in the request's
context. The default allows everything, so existing hosts see no change. The answer only narrows: a switch that is off,
a scope the token lacks, the web's access rules and the context policy still apply. The "support only" mode is the
policy answer `ChatClientFeatures::supportOnly()`: `support`, `supportWrite` and `send` on the `support` kind.

Two sidebar items ship with it: `GET person` answers the section keys the sidebar write accepts
(`options.sidebarKeys`), and `mergeSidebarState()` keeps the stored folds of sections that are not visible now.

## User scenarios

- **US-01 (P1)**: A host keeps the default (no `client_api.feature_policy`): every route and every `me.features` flag
  answers as in 2.37; `me.conversationKinds` lists `direct`, `channel` and `support`.
- **US-02 (P1)**: Carla is a customer of the host. The host's policy answers `supportOnly()` for her. Her client calls
  `GET me`: 200, `features.support`, `supportWrite` and `send` are true and every other flag is false;
  `conversationKinds` is `["support"]`.
- **US-03 (P1)**: Carla's conversation list holds only her own tickets. She opens one, reads its messages and sends a
  reply (`POST conversations/{uuid}/messages`): 201.
- **US-04 (P1)**: Carla's client sends to a direct conversation she is a member of, or to a ticket of somebody else
  (she is also a support agent): `403 feature_unavailable`, nothing is written, the refusal is audited. `send` is true
  in `GET me`, yet the send is refused outside her own tickets. An unknown uuid stays `404 not_found`.
- **US-05 (P1)**: Every other client API route (`GET person`, `GET realtime`, search, mentions, the agents' inbox,
  reactions, files, typing, forward, channels, contacts, …) answers Carla `403 feature_unavailable` with the feature it
  needs in the body (`feature`), whatever scopes her token holds.
- **US-06 (P1)**: The host's policy fails (a timeout of its permission service): the request is refused
  (`403 feature_unavailable`, audit reason `feature_policy_failed`) and the failure is logged; the next request asks
  again.
- **US-07 (P2)**: A desktop client shows the person's sidebar sections and stores folds through `PATCH person/sidebar`:
  `GET person` tells it which keys are accepted (`options.sidebarKeys`). A fold of a section that is hidden in the
  current context is kept when the person folds another section, so it is still folded back in the other context.

## Functional requirements

- **FR-CFP-001 Port**: `Nowo\ChatKitBundle\Contract\ChatClientFeaturePolicyInterface::featuresFor(ChatClientPrincipal
  $principal, ?string $contextKey): ChatClientFeatures`, configured with `client_api.feature_policy` (a service id;
  null: `AllowAllChatClientFeaturePolicy`, every feature and every kind; needs `client_api.principal_resolver`).
- **FR-CFP-002 Model**: `Nowo\ChatKitBundle\Model\ChatClientFeatures` (immutable): `features` (a list of
  `ChatClientFeatures::FEATURES` names, or null: every one) and `kinds` (a list of `direct`, `channel`, `support`, or
  null: every one). `all()`, `none()`, `supportOnly()`. A feature tied to a kind needs that kind (`contacts`,
  `openDirect` → `direct`; `channelManagement`, `channelCreate`, `channelExplore` → `channel`; `support`,
  `supportWrite`, `supportInbox`, `supportInboxWrite` → `support`); `supportWrite` and `supportInbox` need `support`,
  `supportInboxWrite` needs `supportInbox`, `threadAttachments` needs `attachments`. Names that are not features or kinds
  grant nothing.
- **FR-CFP-003 When it is asked**: once per request, after the token, the account, the scopes and the context were
  checked (so `401`, `403 insufficient_scope` and the context errors come first), and kept for that request only
  (ChatClientFeatureGate: a map keyed by the Request object, emptied by `kernel.reset` and at the request boundary). The
  answer goes on the call (`ChatClientCall::$features`); no service keeps it across requests (FrankenPHP worker mode,
  kernel reset false).
- **FR-CFP-004 Fail closed**: a policy that throws refuses the request: `403 feature_unavailable` (no `feature`), audit
  reason `feature_policy_failed`; the gate logs an error with the policy class and the exception (never the token).
- **FR-CFP-005 Routes**: every client API route has a feature (`ChatClientFeatureGate::ROUTE_FEATURES`). The base routes
  (`GET me`, `GET conversations`, `GET conversations/{uuid}`, `…/messages`, `…/messages/{messageUuid}`, `POST logout`)
  answer whatever the policy; any other route whose feature the policy does not allow answers `403 feature_unavailable`
  with `feature` (audited, reason `feature_unavailable`). While the policy restricts anything, a route the map does not
  know is refused the same way (fail closed); a test checks that every registered route is mapped.
- **FR-CFP-006 Conversations**: a conversation whose kind the policy does not allow, and another person's support
  conversation while the policy does not allow `supportInbox`, are left out of every list and count (conversations,
  mentions, saved, search, forward targets, close-read, the support lists), and a route naming one answers
  `403 feature_unavailable` when the caller could read it without the policy (one rule,
  ChatClientVisibility::isVisible() / refuse()); otherwise the audited `404`. The agent branch of the lists
  (ChatClientVisibility::listsAsAgent()) needs `supportInbox` too.
- **FR-CFP-007 Message bodies**: a send with `attachments` needs `attachments`, a thread reply with `attachments` needs
  `threadAttachments`, a body with `cards` needs `cards`, and so does a send, thread reply or edit whose `text` holds an
  inline card token (`#[label](type:id)`, audit ZPC-L1): `403 feature_unavailable` with `feature`, before anything is
  written.
- **FR-CFP-008 `GET me`**: every `me.features` flag is also false when the policy does not allow it (`realtimeEvents`
  and `serverLogout` describe the server and stay); `readMarks` (POST …/read) and `threads` (GET …/thread) are new flags
  so a policy can name those routes; `conversationKinds` lists the kinds allowed. `cardActions` is false without the
  feature, and no message then lists a `post` or `select` card action.
- **FR-CFP-009 Search box**: `GET conversations?q=` needs `conversationSearch` while the policy restricts anything.
- **FR-CFP-010 Realtime**: the hub topic is the person's, whatever the kind of the conversation (an agent's carries
  every ticket). While the policy restricts anything (narrowed kinds or any feature denied; audit ZPC-L2) and the
  profile uses `realtime_events: full`, `me.features.realtime` is false and `GET realtime` answers
  `403 feature_unavailable` (`feature: realtime`). With `ids` (required with a context policy) realtime follows the
  `realtime` feature.
- **FR-CFP-011 Support only**: `ChatClientFeatures::supportOnly()` = features `support`, `supportWrite`, `send`, kind
  `support`. Result: `GET me` 200 with those three flags true (when the server offers them), the list holds the
  person's own tickets, the conversation, its messages and send answer for them, `GET support/topics`, `GET
  support/tickets`, `POST support`, `…/topic`, `…/resume`, `…/status` answer, everything else answers `403
  feature_unavailable`.
- **FR-CFP-012 `GET person`**: `options.sidebarKeys`, `ChatSidebar::foldableKeys()` for the person (`recent`,
  `conversations` and the host's collapsible sections), `[]` without the sidebar service.
- **FR-CFP-013 Sidebar folds**: `ChatUserSettingsRepository::mergeSidebarState()` keeps the stored folds of sections not
  in `$known` (not visible now), after the folds sent and the visible ones; at `SIDEBAR_STATE_MAX_KEYS` (20) the hidden
  ones are dropped first. The web dock's `PATCH sidebar/state` and the client API's `PATCH person/sidebar` both use it.
  No new lock and no new query: the unit is the 2.34 one (the row created in its own unit first, then the existing row
  locked; no locking read before an insert in one unit).
- **FR-CFP-014 Scope**: no schema change, no new route, one option (`client_api.feature_policy`), one host interface, one
  model, one error code (`feature_unavailable`). The web UI, the PHP ports and the console are not concerned.

## Out of scope

- The web dock and the session routes (`/chat/api/…`): a host restricts them through its own security and the access
  policy.
- MCP and other host entry points: ChatKit has no MCP server of its own; a host's MCP tools call the PHP ports (Q11).
- A context argument for the sidebar section providers (Q12).

## Open questions (built with the recommendation)

- **Q1 Port signature** (owner, host team): recommended (built): `featuresFor(ChatClientPrincipal $principal, ?string
  $contextKey)`, the context policy's argument (the person, the token's id and scopes), so a host can also decide per
  device. Alternative: the bare person (ChatUserInterface): less to implement, no per-token decision.
- **Q2 Feature names** (owner, clients): recommended (built): the `me.features` names (a client already knows them),
  plus `readMarks` and `threads` (routes without a flag of their own); `serverLogout` and `realtimeEvents` are not
  features. Base routes (`me`, the list, a conversation, its messages, one message, logout) cannot be refused by the
  policy, only narrowed by the kinds. Alternative: coarse groups (`chat`, `support`, `channels`): fewer names, no
  per-route decision.
- **Q3 `GET me` in a narrowed mode** (clients): recommended (built): every key stays, the ones not allowed are false
  (stable shape; a client reading a missing key as false sees the same), plus `conversationKinds`. Alternative: leave the
  refused keys out.
- **Q4 What support only holds** (owner, host team): the agreement names `support`, `supportWrite` and `send` for `GET
  me`. Recommended (built): the preset is exactly those three on the `support` kind; "reply" is a send into the ticket.
  Thread replies, attachments (upload and download), read marks, realtime and `GET person` are off in the preset; a host
  that wants them lists them in its own answer (`readMarks` is the first candidate: unread counters of the ticket;
  `attachments` the second), and they then work in the person's own tickets only. Messages keep listing their files;
  the downloads answer `403 feature_unavailable` until `attachments` is allowed.
- **Q5 403 or 404 for a conversation the policy leaves out** (owner, security): recommended (built): `403
  feature_unavailable` on every route naming a conversation the caller could read without the policy (the agreement's
  answer for send, reply and attachments, used everywhere for one rule); an unknown, foreign or out-of-context uuid stays
  the audited `404`, so the 403 tells nothing about conversations the caller cannot read. Alternative: `404` for the
  reads, `403` for the writes only.
- **Q6 Agents in support only** (owner): recommended (built): another person's support conversation needs
  `supportInbox`; a support agent the policy puts in support only sees their own tickets on every route, even with a
  `chat:support` token. Alternative: keep the web's agent access (every ticket) whatever the policy.
- **Q7 Fail closed, `GET me` included** (owner, security): recommended (built): a policy that throws refuses every route,
  `GET me` too (403, reason `feature_policy_failed`): a client never caches "no features" from a transient failure.
  Alternative: `GET me` 200 with every flag false.
- **Q8 Order of the checks** (security): recommended (built): the policy runs after the token, the budgets, the scopes
  and the context (a refused route spends the same budgets as any request, so probing stays bounded, and `403
  insufficient_scope` comes before `feature_unavailable`). Nothing is read from the database before it.
- **Q9 Routes the map does not know** (security): recommended (built): refused while the policy restricts anything (a
  route added in a later minor is closed to narrowed people until it is mapped); a test fails when a route is not mapped.
- **Q10 Realtime and narrowed kinds** (owner, clients): recommended (built): off with `realtime_events: full` while the
  policy restricts anything (the person's hub topic would carry the bodies of every kind and, for an agent, of every
  ticket; audit ZPC-L2); with `ids` (the host team's setting, required with a
  context policy) realtime follows its feature, and the client fetches through the API (which applies the policy).
- **Q11 MCP and other entry points** (owner, host team): ChatKit has no MCP server and no client API entry outside its
  routes; every client API route goes through the guard (the policy) and every conversation through ChatClientVisibility.
  Recommended: document it; a host whose MCP tools act for a person calls its policy there (the port is a plain
  service).
- **Q12 Sidebar keys and the context** (host team): ChatSidebarSectionProviderInterface::sections() takes the viewer only.
  Recommended (built): `foldableKeys()` for the person; a provider that depends on the context reads the request's
  ChatClientCall (`ChatClientCall::ATTRIBUTE`) on the client API. A context argument would change the interface (3.0).
- **Q13 Hidden folds** (owner): recommended (built): kept after the visible ones; at the 20-key limit the hidden ones go
  first. The web dock gets the same behaviour (one merge). Alternative: keep them only for the client API.
- **Q14 Configuration** (owner): recommended (built): `client_api.feature_policy` (a service id) per profile, in the
  settings catalogue as env-only like `client_api.context_policy` (a service, not a runtime switch). The default allows
  everything (no BC break).
- **Q15 Unknown names** (host team): recommended (built): a name that is not a feature or a kind grants nothing (a typo
  closes, never opens). Alternative: throw (and so refuse the request, Q7).
- **Q16 Host sidebar sections and the security token** (host team, documentation): on the client API there is no session
  and the security token is null; a section provider calling `isGranted()` sees an anonymous user. Recommended
  (documented in UPGRADING and SECURITY): decide from the viewer (`ChatUserInterface`) with a user-based check, never
  from the request token.
