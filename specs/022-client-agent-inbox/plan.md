# Plan: client API, the support agents' inbox (2.37.0)

1. `ChatClientSupportAgentController` (`GET support/inbox`, `GET support/inbox/{uuid}`, `GET support/agents`, `POST
   support/inbox/{uuid}/status`, `/assign`, `/topic`), registered through the client API route loader and `services.php`.
2. `ChatClientPrincipal::SCOPE_SUPPORT` (`chat:support`); `ChatClientApiGuard::authenticate()` takes optional extra
   scopes, checked with the read / write scopes (before the person's budgets on a change).
3. `ChatSupportTickets::assign()`: the keyed variant (the key's claim first, its completion last); every change and the
   ticket events take an optional `ChatSupportScope` (`api`, context key) — 2.36's routes pass it too.
4. `ChatClientApiController`: `me.features.supportInbox` / `supportInboxWrite`, the `me.limits` values, a public
   `presentConversationsFor()` for the inbox rows.
5. `client_api.support_agents` (Configuration, needs `client_api.support`; extension parameter; ChatKitSettings).
6. `ChatClientApiWriteEvent`: `support_agent_status`, `support_agent_assign`, `support_agent_topic`.
7. Tests: functional (every route: scope, writes off, switch off, context, replay, validation, non-agent 404,
   out-of-context 404), database races (two agents assigning one ticket, close against reopen, status against assign,
   different tickets and agents).
8. Docs: API.md "Agents' inbox (2.37)", OpenAPI, CONFIGURATION, CONCURRENCY, SECURITY, UPGRADING, CHANGELOG.

No schema change, no new host interface.
