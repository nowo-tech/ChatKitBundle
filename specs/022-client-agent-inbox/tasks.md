# Tasks: client API, the support agents' inbox (2.37.0)

- [x] T001 Spec, contract, open questions
- [x] T002 `chat:support`, guard extra scopes, `client_api.support_agents`
- [x] T003 ChatClientSupportAgentController, route loader, services
- [x] T004 Keyed assign, ChatSupportScope on the ticket events
- [x] T005 `me.features` / `me.limits`, write event actions
- [x] T006 Tests: functional, database races; run in CI
- [x] T007 Docs: API.md, OpenAPI, CONFIGURATION, CONCURRENCY, SECURITY, UPGRADING, CHANGELOG
- [x] T008 Audit ZOZ: `client_api.agent_tickets_need_support` (Q12, owner decision), batched inbox scan and list
      `capped` (L1), the dock's resolve / reopen on the locked row (L2), the dock's assign rules and the reachable
      assignee check (L3), unknown `owner=` as an empty list (I2), docs (M1, I4, I5), tests and races (I6)
