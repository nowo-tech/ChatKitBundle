# Tasks: client API, links and composer (2.35.0)

- [x] T001 Spec, contract in API.md, open questions
- [x] T002 ChatClientLinksController, route loader, services, `client_api.host_entries`
- [x] T003 Keyed ChatLinks writes under the conversation's row lock
- [x] T004 `me.features` / `me.limits`, write event actions, ChatComposerScope::$api
- [x] T005 Tests: functional (ChatClientApiLinksTest, ChatClientApiLinksWritesOffTest, ChatClientApiLinksDisabledTest), database races (ConcurrentWritersTest); run in CI
- [x] T006 Docs: OpenAPI, USAGE, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG
- [x] T007 Audit ZOX: `client_api.link_previews` (Q9), shared preview URL rule, the dock's change and removal on the locked path (Q8), the link read again with a locking read; counts stay plain (ZOX-v-M1, known cap-only limit), `dialogPath()` keeps the host's query, PATCH title documented (Q10)
