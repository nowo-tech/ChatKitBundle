# Plan: client API search (2.31.0)

1. `ChatMessageSearch::searchWithin()`: the private steps of `search()` (`run()`, `collect()`) take an optional
   narrowing closure and a message-id cursor; `search()` keeps its behaviour (uuid cursor resolved as before). A new value,
   `ChatMessageSearchRun` (page + next id).
2. `ChatClientSearchController` (`GET search/messages`), registered through the client API route loader.
3. `ChatClientApiGuard::BUDGET_SEARCH`: the web search limiter, the web key.
4. `ChatClientCursor::search()` / `readSearch()`.
5. `ChatClientApiController`: `me.features.search`, `me.features.conversationSearch`, `GET conversations?q=`.
6. `ChatMessageSearchQuery::day()` shared by the web page and the client.
7. Tests: functional parity matrix, oracles, bounds, paging past other contexts, shared budget, worker loop, owned
   channels left; database tests on MySQL, MariaDB and PostgreSQL (SQLite in the functional suite).
8. Docs: API.md, USAGE, SECURITY, CONCURRENCY (nothing new: read only), OpenAPI, CHANGELOG, UPGRADING.

No schema change, no new configuration option.
