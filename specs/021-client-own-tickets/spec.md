# Feature specification: client API, own support tickets (2.36.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.36.0, unreleased)
**Design**: client parity, agreed order row 2.36.0 (host team and client team, 2026-12-21): "Support, own tickets". The
agents' inbox (other people's tickets, assign, any status) is 2.37.0, with its own audit. **Plan**: [`plan.md`](plan.md) ·
**Tasks**: [`tasks.md`](tasks.md) · **Reference**: [`docs/API.md`](../../docs/API.md#own-tickets-236)

## Summary

Native clients (the desktop client, the browser extension) list, read and write in support conversations since 2.4, but could
not open support, choose a ticket's topic, continue an earlier ticket or reopen one: only the web dock could. The client
API now offers the person's own side of support with exactly the dock's rules (ChatSupportTickets, ChatSupportPolicy,
ChatSupportTopics): open support (the active ticket, or the intake draft), the topics, the person's own tickets, choose
the topic of the person's draft, continue an earlier ticket, and reopen a waiting or resolved ticket that is not
read-only. Every route is behind a new switch, `client_api.support`, off by default.

Nothing agent-side is offered: an agent's token sees only the tickets the agent opened as a requester through these
routes, and may only do what a requester may do.

## User scenarios

- **US-01 (P1)**: Ana opens "Support" in her desktop client: the client shows the topics (incident, billing …) and her
  earlier tickets, as the dock's intake panel. She picks "Billing": ticket SUP-000042 opens with the topic's automatic
  reply and its default assignee, as on the web. A double tap opens one ticket.
- **US-02 (P1)**: Ana's last ticket was resolved four days ago: opening support asks "continue SUP-000041 or open a new
  ticket?" (`prompt: resume`). She continues it: what she wrote in the draft moves into the ticket and it is open again.
- **US-03 (P1)**: Ana reopens a resolved ticket from the desktop's ticket list. A ticket closed by an agent, or resolved
  longer ago than `support.close_after_days`, is read-only: `422 read_only`, as on the web. An agent closing it at the
  same moment wins: the ticket stays closed.
- **US-04 (P1)**: Luis's token never lists, opens, continues or reopens Ana's tickets (`404`, audited), even when Luis is
  a support agent.
- **US-05 (P1)**: In a context where the host shows no support (its context policy leaves support conversations out),
  every support route answers as if the tickets did not exist (`404`, audited) and the ticket list is empty.
- **US-06 (P1)**: A token without `chat:write` reads the topics and the tickets; its writes answer `403
  insufficient_scope`. With `client_api.writes` off, every support write answers `404`. With `client_api.support` off
  (the default), every support route answers `404` and `me.features.support` is false.

## Functional requirements

- **FR-CST-001 Switch**: `client_api.support` (boolean, default false, needs `client_api.principal_resolver`). Off: every
  route of this spec answers `404` before anything else is read, `me.features.support` and `supportWrite` are false.
- **FR-CST-002 Flags and limits**: `me.features.support` (the switch), `supportWrite` (the switch, writes on, ChatKit's
  chat and idempotency services in use, the token holds `chat:write`). `me.limits.supportTicketsMax` (10, the dock's
  list), `supportContextUrlMaxLength` (500), `supportContextLabelMaxLength` (120), `supportTopicKeyMaxLength` (64).
- **FR-CST-003 Topics**: `GET support/topics` (`chat:read`, read budget): `{topics: [{key, label, icon, emoji}],
  resumeAfterDays}` from ChatSupportTopics::options() and ChatSupportPolicy::resumeAfterDays() (runtime settings).
- **FR-CST-004 Own tickets**: `GET support/tickets` (`chat:read`, read budget): the person's own tickets, newest activity
  first, at most 10 (the dock's list), those the request's context shows only (ChatClientVisibility). Rows are the
  dock's ticket blocks (ChatPresenter::ticket()) plus `canReopen` (FR-CST-008's rule, false for a token that cannot write
  through this API). No `owner` parameter (the dock's agent-only `?owner=` is 2.37).
- **FR-CST-005 Open support**: `POST support` `{context?: {url?, label?}}` (`chat:write`, writes on, action budget,
  `Idempotency-Key`): ChatSupportTickets' rule — the latest ticket while active and recent, otherwise the intake draft
  (created on first use). `context` is the dock's page context (the entity keeps a root-relative path of at most 500
  characters and a label of at most 120; anything else is dropped); `422 invalid_page_context` when it is not an object of
  strings. Before anything is written, the conversation it would open must be shown in the request's context (the
  existing one, or a new support conversation: ChatClientVisibility's rule), else the audited `404`. Answer `{conversation,
  intake, replayed}`: the `conversation` object of `GET conversations/{uuid}`; `intake` for a draft (`prompt` `topic` or
  `resume`, `topics`, `resume` (the latest ticket, null when read-only or not shown in the context), `tickets` (the
  person's earlier tickets shown in the context), `resumeAfterDays`), else null. `201` when this request created the draft,
  `200` otherwise (also a replay).
- **FR-CST-006 Choose the topic**: `POST support/{uuid}/topic` `{topic}` on the person's own draft (another person's, an
  unknown or out-of-context uuid, or a ticket: the audited `404`; a ticket's topic is changed by agents only, 2.37).
  `422 topic` for an unknown key (the dock's code); the dock's ticket opening (number, default assignee, "ticket opened"
  line, the topic's automatic reply, SupportTicketCreatedEvent, SupportTicketAssignedEvent, realtime). Answer
  `{conversation, messages, replayed}` (`messages`: the lines this request posted, as the client API presents messages;
  on a replay the ones the first request posted that still exist).
- **FR-CST-007 Continue a ticket**: `POST support/{uuid}/resume` `{draftUuid?}` on the person's own ticket. `draftUuid`
  null or a uuid string (`422 invalid_draft` otherwise); a draft that is not the person's own draft shown in the context
  is ignored, as the dock ignores it. `422 read_only` when the ticket is read-only (checked again under the ticket's row
  lock). The dock's change: the draft's messages move in, the ticket is open, "continued" line, status events. Answer
  `{conversation, replayed}`.
- **FR-CST-008 Reopen**: `POST support/{uuid}/status` `{status}` on the person's own ticket: only `open` (any other value,
  or a missing one: `422 status`, the dock's code for a requester), from waiting or resolved; `422 read_only` when the
  ticket is read-only. Already open: nothing written, `changed: false`. The dock's line and events
  (SupportTicketStatusChangedEvent, SupportTicketReopenedEvent, ChatSupportStatusChangedEvent). Answer `{conversation,
  changed, replayed}`.
- **FR-CST-009 Writes**: every write: `chat:write` (`403 insufficient_scope`), `client_api.writes` on (`404` before anything
  else), the person's action budget (shared with the dock) and the token's write budget, `Idempotency-Key` (`400
  idempotency_key_required` / `idempotency_key_invalid`) scoped to the token, the request's context and the route (and
  the conversation), the request hash covering the body; `422 idempotency_mismatch`. Bodies: a JSON object of at most 4
  KB (`400 invalid_json`), unknown fields `422 unsupported_field`. A replay writes nothing and answers the state now. One
  `ChatClientApiWriteEvent` per request (also after a replay): `support_open`, `support_topic`, `support_resume`,
  `support_status`.
- **FR-CST-010 Only the person's own tickets**: every route by uuid needs the conversation of exactly this uuid, a support
  conversation whose requester is the token's person (ChatUserReferences::same()), visible in the request's context
  (ChatVoter::VIEW, then the host's context policy). Being a support agent grants nothing here.
- **FR-CST-011 Concurrency (also the dock's)**: each keyed write runs in one unit of work whose first statement claims the
  key; the unit then locks the ticket's row and reads it again under the lock (a locking read), and decides on that row:
  a draft that became a ticket meanwhile is not opened twice (no second number, line, automatic reply or event), a ticket
  closed or turned read-only meanwhile is not reopened or continued (`422 read_only`), a status already set is not set
  again. A new draft and its participant row are plain inserts, with no shared or locking read before them in the unit
  (no gap-lock deadlock on MySQL / MariaDB). The dock's routes take the same path (ChatSupportTickets is shared).
- **FR-CST-012**: no schema change, no new host interface, one new option (`client_api.support`). Stateless services
  (FrankenPHP worker mode, kernel reset false).

## Out of scope

- The agents' inbox, other people's tickets, assignment, any status but a requester's reopen, a ticket's topic change by
  an agent (2.37.0, own audit).
- A requester's "resolve" or "close": the dock has neither (a client hides a conversation with the 2.18 `close` route).

## Open questions (built with the recommendation)

- **Q1 Switch** (owner, the host application): the topic provider (ChatSupportTopicProviderInterface), the directory that resolves a
  topic's default assignee and the host's listeners of the ticket events (SupportTicketCreatedEvent …) were only ever
  called from the web dock, where a web session exists; a host may read the organisation open in the browser there.
  Recommended (built): `client_api.support`, **off by default**, as `client_api.card_actions` (2.30) and
  `client_api.host_entries` (2.35); the host turns it on after checking them.
- **Q2 Support and the context** (owner, the host application): a ticket belongs to the person, not to a context. Recommended (built):
  the host's context policy decides per conversation, as for the list since 2.4 (`includes()` gets `kind: support`); a new
  draft is checked as a support conversation before it is created. The host application should answer true for support in every
  context (one support desk) or in the person's personal context only.
- **Q3 Two opens at once with different keys** (owner): the dock has no unique draft per person, so two opens racing
  from two devices may each create a draft (the second one is empty; ChatSupportTickets reads the newest one). Recommended:
  keep (parity, no schema change); a unique draft per person needs a schema change and its own release.
- **Q4 Double topic choice** (owner; dock fix): two requests choosing a topic of one draft at once (two devices, or the
  dock and a client) each opened the ticket in 2.35: the same number twice, two "ticket opened" lines, the automatic
  reply twice and two SupportTicketCreatedEvent. Recommended (built): the row read again under the lock; the second
  request writes nothing and answers the ticket the first one opened (its topic).
- **Q5 Reopen against close** (owner; dock fix): a requester's reopen or "continue" racing an agent's close checked
  read-only on the row read before the lock, so a ticket an agent had just closed could open again. Recommended (built):
  the read-only rule again on the row read under the lock (`422 read_only`).
- **Q6 Agents' own tickets** (owner): an agent may also be a requester. Recommended (built): through these routes an agent
  is only a requester (only reopen, no topic change of a ticket); the agent's powers come with the inbox in 2.37.
- **Q7 Assignee in the ticket rows** (owner): the dock shows the requester the assignee's name and public id. Recommended:
  keep (parity); a host that hides agents' names should say so before 2.37.
- **Q8 Status route shape** (CLIENTS): the dock's `POST support/{uuid}/status {status}`, where a requester may only send
  `open`. Recommended (built): the same route and codes, so 2.37 can open more statuses to agents without a new route.
- **Q9 The draft in resume** (CLIENTS): the dock ignores a `draft` that is not the person's own draft. Recommended (built):
  the same (a malformed value is `422 invalid_draft`). Audit ZOY-L1: the draft is read again under a shared lock after
  the ticket's, and its messages move only while it is still the owner's draft.
- **Q10 Scope for the host ports** (OWNER; audit ZOY-I1): the topic provider, the default-assignee directory and the
  ticket event listeners get no API marker or request context (2.30 / 2.35 gave card and composer providers one).
  Adding one changes `ChatSupportTopicProviderInterface::topics()` (no argument today) and the directory call.
  Recommended (built): no interface change in 2.36; the switch stays off by default, and UPGRADING / API.md say these
  ports run without the web session. A `ChatSupportScope` argument can come in a later minor.
- **Q11 Context filter and the 10-ticket cap** (CLIENTS; audit ZOY-I4): the host's context policy is PHP, not SQL.
  Recommended (built): filter the person's 50 newest tickets, then cap at 10; "continue" and `POST support` stay on
  the newest ticket overall, as in the dock (documented).
