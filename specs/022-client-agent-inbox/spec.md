# Feature specification: client API, the support agents' inbox (2.37.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.37.0, unreleased)
**Design**: client parity, agreed order row 2.37.0 (host team and client team, 2026-12-21): "Support, the agents' inbox
(own audit)". The requester's side is 2.36.0 (spec 021). **Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md)
· **Reference**: [`docs/API.md`](../../docs/API.md#agents-inbox-237)

## Summary

Support agents answer other people's tickets. Until now only the web offered the agents' side: the inbox
(`GET support/inbox`, ChatSupportInbox), a ticket's status, its assignee and its topic (`POST support/{uuid}/status`,
`/assign`, `/topic` as an agent, ChatSupportTickets). The client API now offers the same inbox and the same three
changes, with exactly the web's rules, lines, events and realtime updates, in the request's context. It is the widest
power of the client API (an agent reads and changes other people's conversations), so it is behind a switch of its own,
`client_api.support_agents` (off by default, needs `client_api.support`), and a scope of its own, `chat:support`, on top
of `chat:read` / `chat:write` on these routes. `chat:support` does not narrow the general routes by itself: an agent's
chatting token keeps the web's access to tickets there (since 2.4 / 2.5) unless the host turns on
`client_api.agent_tickets_need_support` (Q12).

## User scenarios

- **US-01 (P1)**: Bea is a support agent. Her desktop client shows "Inbox" (`me.features.supportInbox`): open tickets,
  newest activity first, with the requester, the topic, the assignee, unread counts and the last message; filters
  `waiting`, `resolved`, `closed`, `mine`, `unassigned`, `all`, a topic, and a search over the requester's name and
  e-mail, as the web's inbox. The counters show the open tickets and the open + waiting ones per topic.
- **US-02 (P1)**: Bea opens SUP-000042: the client shows the ticket, the requester's other tickets and the page the
  request came from, and the conversation itself through the 2.4 routes.
- **US-03 (P1)**: Bea assigns SUP-000042 to Luis (an agent) from a list of agents, or to herself, or unassigns it; sets
  it `waiting`, `resolved` or `closed`, or reopens it; changes its topic. Each change posts the web's line, dispatches the
  web's events and reaches the open windows, as on the web. A double tap changes it once.
- **US-04 (P1)**: Two agents assign the same ticket at the same moment, or one closes it while the other reopens it, or
  one sets it waiting while the other assigns it: every request answers, nothing is lost, the ticket's state matches
  the last line posted.
- **US-05 (P1)**: Ana is not an agent: every inbox route answers `404` (audited), whatever her token holds.
- **US-06 (P1)**: In a context where the host's context policy leaves a ticket out, the inbox does not list it, the
  counters do not count it, and every route by its uuid answers `404` (audited): an agent working in context A never
  sees or changes a ticket the host shows in context B only.
- **US-07 (P1)**: A token without `chat:support` gets `403 insufficient_scope` on every inbox route. A token without
  `chat:write` reads the inbox; its changes answer `403 insufficient_scope`. With `client_api.writes` off every change
  answers `404`. With `client_api.support_agents` off (the default) every inbox route answers `404`.

## Functional requirements

- **FR-CAI-001 Switch**: `client_api.support_agents` (boolean, default false; the build fails when it is true while
  `client_api.support` is false, and `client_api.support` itself needs `client_api.principal_resolver`). Off: every route
  of this spec answers `404` before any ticket is read; `me.features.supportInbox` and `supportInboxWrite` are false.
- **FR-CAI-002 Scope**: every route needs the token scope `chat:support` (ChatClientPrincipal::SCOPE_SUPPORT) besides
  `chat:read` (reads) or `chat:read` + `chat:write` (changes): `403 insufficient_scope` (audited), checked with the other
  scopes, before any budget of the person is spent on a change.
- **FR-CAI-003 Who is an agent**: the web's check, ChatAccessPolicyInterface::isSupportAgent() (ChatAccess's request
  memo) for the token's person, on every request (the guard already refused an unreachable person: 401). Not an agent:
  the audited `404` on every route, after the switch and the scope.
- **FR-CAI-004 Context**: every ticket is shown only when the request's context shows it: ChatClientVisibility
  (ChatVoter::VIEW, which lets an agent view every support conversation, then the host's
  ChatClientContextPolicyInterface::includes() with `kind: support` and the ticket's uuid). The inbox, its counters,
  the requester's other tickets and every route by uuid use it. Without a context policy or without a context in the
  request, the web's rule (every ticket).
- **FR-CAI-005 Flags and limits**: `me.features.supportInbox` (both switches, the token holds `chat:support`, the person
  is an agent now), `supportInboxWrite` (that, writes on, ChatKit's idempotency service in use, the token holds
  `chat:write`). `me.limits.supportInboxPageMax` (50, the web's page), `supportInboxSearchMaxLength` (80),
  `supportAgentsMax` (200), `supportAssigneeMaxLength` (190, the 2.28 rule for a public id: visible characters only).
- **FR-CAI-006 Inbox**: `GET support/inbox?status=&topic=&q=&limit=` (`chat:read` + `chat:support`, read budget).
  `status` one of the web's filters (`open` default; anything else `open`, as the web), `topic` a topic key or `none`
  (64 characters at most, longer is cut, as the web), `q` cut to 80 characters (the web), `limit` 1–50 (default 50,
  `400 invalid_limit` otherwise). ChatSupportInbox::scan() reads the threads of the filter in batches of 200, newest
  activity first, the search and the request's context filter them, until the page is full or 1,000 threads were read
  (audit ZOZ-L1: a context's tickets behind newer tickets of other contexts are still found). The answer's `capped`
  says that more tickets matched in the context than the page holds (computed only over tickets the context shows). Rows: `{conversation, ticket, requester, requesterTickets,
  supportContext}`: the client API's `conversation` object (as `GET conversations`), the web's full ticket block
  (ChatPresenter::ticket(): number, topic, status, requester, assignee, dates, readOnly), the requester `{uuid, name,
  email}` (the web's inbox row), the requester's ticket count, the page context the ticket keeps. Answer `{tickets,
  capped, counts: {open, topics, capped}}`: without a context the web's counters (ChatSupportInbox::countOpen(),
  countByTopic()); in a context they are counted over the open and the waiting threads shown in it, at most 200 of
  each, read the same way, and `capped` tells whether one of them reached 200 (never anything about other contexts).
- **FR-CAI-007 One ticket**: `GET support/inbox/{uuid}` (`chat:read` + `chat:support`, read budget): a support
  conversation (a ticket or an intake draft holding a message, as the web's inbox lists them) shown in the context;
  else the audited `404`. Answer `{conversation, ticket, requester, requesterTickets, supportContext, otherTickets}`:
  `otherTickets` the requester's other tickets shown in the context (ticket blocks, at most 10; the web's
  ChatSupportInbox::otherTickets()). No route takes a requester's public id (the web's `?owner=`): an agent reaches a
  person's tickets only through a ticket shown in the context.
- **FR-CAI-008 Agents**: `GET support/agents` (`chat:read` + `chat:support`, read budget): the people a ticket may be
  assigned to, `{agents: [{uuid, name}], truncated}`: ChatDirectoryInterface::supportAgents(), each kept only when its
  public id is exact, it is reachable and ChatAccessPolicyInterface::isSupportAgent() accepts it; at most 200.
- **FR-CAI-009 Status**: `POST support/inbox/{uuid}/status {status}` on a ticket (an intake draft, another kind, an
  unknown or out-of-context uuid: the audited `404`): `open`, `waiting`, `resolved` or `closed` (anything else, or none:
  `422 status`), as an agent (no read-only rule: an agent may reopen a closed ticket, as on the web). The web's line and
  events (SupportTicketStatusChangedEvent, SupportTicketReopenedEvent, ChatSupportStatusChangedEvent). The status already
  set: nothing written, `changed: false`. Answer `{conversation, ticket, changed, replayed}`.
- **FR-CAI-010 Assign**: `POST support/inbox/{uuid}/assign {assignee}` on a ticket: `assignee` null (unassign) or the
  public id of a person (1–190 visible characters, the 2.28 rule of `POST direct`; anything else `422 assignee`). The person must be the
  directory's exact match, reachable and a support agent (ChatSupportTickets::assign()'s rule): otherwise `422
  assignee`, one answer for "unknown", "look-alike", "inactive" and "not an agent". The web's line and
  SupportTicketAssignedEvent. The assignee already set: nothing written, `changed: false`. Answer `{conversation, ticket,
  changed, replayed}`.
- **FR-CAI-011 Topic**: `POST support/inbox/{uuid}/topic {topic}` on a ticket (a draft's topic is the requester's,
  2.36): an unknown key `422 topic`. The web's "topic changed" line. The topic already set: nothing written, `changed:
  false`. Answer `{conversation, ticket, changed, messages, replayed}` (`messages`: the line this request posted).
- **FR-CAI-012 Writes**: every change: `chat:write` + `chat:support` (`403 insufficient_scope`), `client_api.writes` on
  (`404` before anything else), the person's action budget (shared with the dock) and the token's write budget,
  `Idempotency-Key` (`400 idempotency_key_required` / `idempotency_key_invalid`) scoped to the token, the request's
  context, the route and the ticket, the request hash covering the body (`422 idempotency_mismatch`). Bodies: a JSON
  object of at most 2 KB (`400 invalid_json`), unknown fields `422 unsupported_field`. A replay writes nothing and
  answers the state now. One `ChatClientApiWriteEvent` per request (also after a replay): `support_agent_status`,
  `support_agent_assign`, `support_agent_topic`.
- **FR-CAI-013 Host ports**: the ticket events gain an optional `scope` (ChatSupportScope: `api` true and the request's
  context key) when the change comes through the client API (null for any other change: a web request, a PHP port, a
  console or worker call; null never means a web session exists): a listener that reads the
  organisation open in a browser can tell. The topic provider and the directory get no argument (their interfaces stay).
  The default-assignee lookup does not run here (only when a draft becomes a ticket, 2.36).
- **FR-CAI-014 Concurrency (also the web's)**: each keyed change runs in one unit of work whose first statement claims
  the key; the unit then locks the ticket's row (FOR UPDATE) and reads it again under that lock, and decides on the
  fresh row: an assignee, a status or a topic already set is not set again (no line, no event), two different changes
  of one ticket queue and both apply (a status change never loses an assignment made meanwhile). The bot line is an
  insert after the row lock; no shared or locking read runs before an insert in the unit other than the row lock by
  primary key (no gap-lock deadlock on MySQL / MariaDB), and no lock is upgraded (the row is locked exclusively first).
  Assignment gains the keyed variant (claim first, completion last).
- **FR-CAI-015**: no schema change, two new options (`client_api.support_agents`, nothing else), one new scope, one new
  model (ChatSupportScope), no new host interface. Stateless services (FrankenPHP worker mode, kernel reset false).

## Out of scope

- The web's `conversations/{uuid}/resolve` and `/reopen` buttons (ChatService::resolveSupport()): a client resolves and
  reopens through the status route (Q5).
- Internal notes: ChatKit has none.
- A cursor for the inbox (Q9), per-context agent lists (Q3).

## Open questions (built with the recommendation)

- **Q1 Switch** (owner, the host application): the inbox through a client is the widest power of the API. Recommended (built):
  `client_api.support_agents`, off by default, separate from `client_api.support` and needing it (the build fails
  otherwise): a host may give requesters the client without giving agents the inbox.
- **Q2 Scope** (owner, the host application, CLIENTS; the 2.36 audit's blast radius): recommended (built): a token scope of its own,
  `chat:support`, needed on every inbox route besides `chat:read` / `chat:write`. A long-lived desktop token approved for
  chatting gets no inbox routes (it keeps the web's access to tickets on the general routes unless Q12's switch is on); the host grants `chat:support` only when the person approves it (or only to agent
  devices). Alternative: `chat:write` alone (simpler, wider).
- **Q3 Agents and contexts** (owner, the host application): the web's agent check takes no context: an agent is an agent everywhere,
  and the web inbox shows every ticket. Recommended (built): the same check, plus the host's context policy per ticket
  (FR-CAI-004), so the client is stricter than the web where the host splits support by context. The agent list and the
  assignee check are the web's (every agent). A host that has one support desk per organisation must answer
  `includes()` per ticket uuid (the reference carries no requester: Q4) and should say whether it needs "is an agent in
  this context" as a new optional port in a later minor.
- **Q4 The requester in the context reference** (owner, the host application): ChatClientConversationRef carries no requester for a
  support conversation, so a host deciding per organisation must look the ticket up by uuid. Recommended: no change in
  2.37 (filling `memberPublicIds` for support changes what hosts receive today); an optional field can come later.
- **Q5 Resolve and reopen** (CLIENTS): the web dock's "resolve" button uses `conversations/{uuid}/resolve` (no line, only
  ChatSupportStatusChangedEvent, no row lock), the web's status route posts a line and dispatches every status event.
  Recommended (built): clients resolve and reopen through the status route only (one path, the row lock, the full
  events). Audit ZOZ-L2 (built): the dock's buttons now use the same path for a ticket
  (ChatSupportTickets::changeStatus() with `$onlyFrom`: resolve only from open or waiting, the statuses the button is
  offered for; reopen only from resolved), and ChatService locks and re-reads the row for other support threads.
- **Q6 Requester e-mail** (owner): the web's inbox rows carry the requester's e-mail (and its search matches it).
  Recommended (built): the same (parity; `chat:support` and the switch limit who gets it). The ticket's page context
  (path and label) is shown as on the web. Nothing else of the requester (no IP, no device).
- **Q7 Inactive assignee** (owner): the web assigns any agent the directory finds, reachable or not. Recommended (built):
  the client refuses an assignee who is not reachable (`422 assignee`, the same answer), and the agent list leaves them
  out. Audit ZOZ-L3 (built): ChatSupportTickets::assign() refuses an unreachable assignee for every caller, and the
  dock's assign answers `422 assignee` for a non-string or empty assignee (only `null` or no field unassigns).
- **Q8 Separate routes** (CLIENTS): 2.36 Q8 kept `POST support/{uuid}/status` for requesters. Recommended (built): the
  agents' changes are under `support/inbox/{uuid}/…`, so the switch and the scope are explicit and the requester's route
  stays requester-only (an agent's own ticket through `support/{uuid}/status` is still a requester's reopen).
- **Q9 Paging** (CLIENTS): the web's inbox has no cursor (50 rows of the 200 newest). Recommended (built): the same, with
  `limit`; a cursor needs a keyset over the filtered scan and can come later.
- **Q10 Counters in a context** (owner): the web's counters count every ticket. Recommended (built): without a context
  the web's counters; in a context counted over the open and waiting tickets shown there (at most 200 each, read in
  batches up to 1,000 threads), with `capped` computed over those tickets only. Ticket numbers are global (audit
  ZOZ-I4): the gaps between the numbers an agent sees show how many tickets were opened elsewhere, as on the web;
  per-context numbering would be a later feature.
- **Q11 Ticket events' scope** (owner, the host application; 2.36 Q10): recommended (built): an optional `scope` on the five ticket
  events (null when the change did not come through the client API, ChatSupportScope with `api: true` and the context
  from the client API: 2.36's routes too).
  ChatSupportTopicProviderInterface::topics() and ChatDirectoryInterface stay as they are (no BC break); the topic
  provider and the directory still run without a web session (documented).
- **Q12 Agents' chatting tokens on the general routes** (owner; audit ZOZ-M1). **Decided by the owner (2026-12-23):
  build the switch in 2.37.** `client_api.agent_tickets_need_support`, `false` by default in 2.x (BC), `true` by default
  in 3.0, per profile and in the settings catalogue like the other client API switches. On, other people's support
  conversations (tickets and intake drafts) need `chat:support` on every general client API route: they are left out
  of lists and counts and a uuid answers the audited `404`; the person's own tickets and every other conversation are
  unaffected. One rule: ChatClientVisibility::isVisible() (every route resolving a conversation asks it) and
  ChatClientVisibility::listsAsAgent() (the agent branch of the lists), from ChatClientApiGuard::reachesOthersTickets();
  no per-request state outside the request memo.
  Audit ZOZ-v-L1 (built): `GET realtime` hands any `chat:read` token the person's topic, so the switch requires
  `realtime_events: ids` (the container build fails with `full`, as for a context policy): both options are fixed at
  build time, so a per-request answer is not needed.
