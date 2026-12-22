# Feature specification: client API search (2.31.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.31.0, unreleased)
**Design**: client parity, agreed order row 2.31.0 (host team and client team, 2026-12-21), CK-CLIENT-SEARCH. Own audit.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/API.md`](../../docs/API.md#search-231)

## Summary

Native clients could not search. They now search messages, conversations and people in the request's context with the
web dock's own rules: the web's message search (spec 002) runs unchanged and the client API's visibility rule
(ChatVoter::VIEW for the token's person, then the host's context policy) narrows every row. A client never finds what
the same person cannot find on the web; in a context it finds the web's rows that the context includes.

## User scenarios

- **US-01 (P1)**: Ana types `invoice` in her desktop client in the Acme context and gets the messages of Acme she can
  read, newest first, with the conversation, the author, the time and a marked excerpt, page by page.
- **US-02 (P1)**: in her personal context the same search never shows Acme's channel, another tenant's conversation, a
  conversation the host hides, a channel she left or never joined, another person's direct conversation or ticket.
- **US-03 (P1)**: deleted messages, the old text of an edited message, reference titles she may not open, system and bot
  lines and messages past the retention window are never found, as on the web.
- **US-04 (P1)**: a client probing filters (a conversation of another tenant, a person outside the context, a guessed
  cursor) or words found only in the person's other contexts gets the same bytes as for a filter that matches nothing;
  no count or total is ever answered. Exception (audit ZOS-L1, documented): a support agent's tickets of other contexts
  are narrowed row by row, so for an agent an empty page with a cursor, the cursor id and timing can show that such
  tickets match.
- **US-05 (P2)**: Ana filters her conversation list by name, as in the dock's search box.
- **US-06 (P2)**: people: `GET contacts?q=` (2.28) is already the dock picker's search in the context; nothing new.

## Functional requirements

- **FR-CS-001**: `GET search/messages` (`chat:read`) answers while `search.enabled` is on (else the audited 404) and
  `me.features.search` says so. Query: `q` (required, `search.min_query_length`–`search.max_query_length` characters,
  else `400 query_too_short` / `query_too_long`), `conversation` (uuid), `from` (`me` or a public id), `after` / `before`
  (`Y-m-d`, both days included; any other value ignored, as on the web), `link` (boolean), `limit` (1–50, default
  `search.page_size`, else `400 invalid_limit`), `cursor` (opaque, else `400 invalid_cursor`).
- **FR-CS-002**: one path with the web: ChatMessageSearch builds the query (`query()`), the scope, the SQL (permission
  filter, kinds, deleted rows, retention window, text match with escaped `LIKE` or the platform's full text), the
  per-row checks (`ChatAccess::canView()`, the text the viewer sees) and the hits. The client API adds one per-row
  narrowing, ChatClientVisibility::isVisible() for the call, asked once per conversation of the call. No other query.
- **FR-CS-003**: answer `{messages: [{uuid, threadRootUuid, conversation: {uuid, kind, title}, author: {name,
  publicId}|null, createdAt, snippet, segments, origin?}], nextCursor}`: the web JSON row plus `segments` (the excerpt
  split with the words marked, plain text). No total, no count, no relevance score. Typed cards in the text check and
  the excerpt are rendered with the client API's scope and the request's context only (audit ZCI-L3 lesson: no web-scope
  render on the API path).
- **FR-CS-004**: paging by keyset on the message id: a full page's cursor is its last row; reads stopped by the round
  limit (`ChatMessageSearch::MAX_ROUNDS`) go on from the last row read that the person may read on the web (a row of
  another context included), so rows of other contexts never end the list early; at the end, `null`. Channels the
  narrowing leaves out are removed from the SQL scope before any read, and a conversation filter outside the context is
  answered before any read; direct conversations and tickets are narrowed row by row. The cursor is
  base64url of `s1.<id>`; a conversation or mentions cursor is refused.
- **FR-CS-005**: unknown, forbidden and out-of-context filter values (conversation, author) give the same answer as a
  filter that matches nothing (`200`, empty page), not a 404, as on the web. Audit ZOS-L1: the SQL scope is narrowed to
  the context before any read (channels by key; the person's newest `MAX_OWN_CONVERSATIONS` = 2,000 direct
  conversations and own tickets as an id allow-list), so messages of other contexts are never read. Remains: a support
  agent's tickets (row by row), and the cursor's id is the installation's message id.
- **FR-CS-006**: budgets: the token's request budget (`client_api.limits.per_token_per_minute`) and the per-IP budget as
  every route, and instead of the read budget the person's search budget shared with the web search page and its JSON
  endpoint (`limits.searches_per_minute`, the same key): no number of tokens searches faster than the person on the web.
  Over it: `429 rate_limited` with `Retry-After`.
- **FR-CS-007**: refusals are audited with `ChatClientApiDeniedEvent` (ids only). A successful search dispatches no
  event, as the other client reads; the query text is never logged, stored or put in an event.
- **FR-CS-008**: `GET conversations?q=` keeps the rows of the page whose title or subtitle holds the trimmed text
  (case-insensitive substring, the dock's search box rule; `%`, `_` are plain text); at most 100 characters, else
  `400 query_too_long`. Pages, cursor and `unreadTotal` stay those of the list. `me.features.conversationSearch: true`.
- **FR-CS-009**: no schema change. Stateless services (FrankenPHP worker mode, kernel kept alive): the per-conversation
  answers live in a local array of one call.

## Out of scope

- Search inside files or attachments, relevance ranking, a combined "everything" route, saved searches.
- Message tools, forward and the other later rows of the agreed order.

## Open questions (built with the recommendation)

- **Q1 People**: no new route. `GET contacts?q=` (2.28) is the web picker's people search in the context, with its own
  budget. Recommended: keep; document it under "Search".
- **Q2 Conversations**: a `q` filter on `GET conversations` (the dock filters its own list by title and subtitle) rather
  than a separate route or the SearchKit "Conversations" group (an optional bundle, which the context does not narrow).
  Recommended: keep.
- **Q3 Switch**: no `client_api.search` switch; the route follows `search.enabled`, like the web JSON endpoint, and
  every token holds `chat:read`. Recommended: keep (a host that does not want it turns web search off too).
- **Q4 Budget**: the person's web search budget shared with the client, on top of the token and IP budgets, instead of a
  second per-token search bucket. Recommended: keep (tokens cannot multiply it; a busy client can make the web search
  wait, as the shared send budget does).
- **Q5 Cursor**: an id cursor. Since audit ZOS-L1 it can only point past rows read in the context (or, for a support
  agent, past a ticket of another context). It is the installation's message id (ZOS-I2: two cursors show roughly how
  many messages everyone wrote in between). Recommended: keep; documented. An HMAC of the id is possible later.
- **Q6 Empty answer for filters outside the context**: `200` with an empty page, as the web (no audited 404). A 404 would
  tell an existing conversation of another context from an unknown uuid only if the two differed; they do not.
  Recommended: keep.
- **Q7 Timing**: since audit ZOS-L1 no message of another context is read (channels by key, direct conversations and
  own tickets by an id allow-list built with the host policy once per request), so timing does not grow with them;
  narrowing costs time that grows with the person's number of conversations (at most 2,000 direct and ticket
  conversations), not with the query. Remains: a support agent's tickets of other contexts (row by row). Recommended:
  accept; documented in API.md and SECURITY.
- **Q8 `webUrl`**: not on search rows (the client has the conversation and message uuids and the message route's
  `webUrl`). Recommended: keep out; add later if clients ask.
