# Plan: client API, the client feature policy and the support only mode (2.38.0)

1. `ChatClientFeaturePolicyInterface` (Contract), `ChatClientFeatures` (Model), `AllowAllChatClientFeaturePolicy`
   (the default), `ChatClientFeatureGate` (the request memo, `kernel.reset`, the route map, fail closed).
2. `ChatClientApiGuard::authenticate()`: the policy after the context, the route's feature (`403 feature_unavailable`),
   the answer on `ChatClientCall::$features`; `featureUnavailable()`, `requireFeature()`.
3. `ChatClientVisibility`: `policyAllows()` (kinds, other people's tickets need `supportInbox`), `refuse()` (403 or the
   audited 404), `listsAsAgent()` with `supportInbox`; the controllers' single lookups call `refuse()`.
4. `ChatClientApiController`: `me.features` narrowed, `readMarks` / `threads`, `conversationKinds`, `cardActions`, the
   `q` search box, realtime with narrowed kinds, `attachments` / `cards` in a send or a thread reply.
5. `GET person` `options.sidebarKeys`; `mergeSidebarState()` keeps the folds of hidden sections.
6. `client_api.feature_policy` (Configuration, extension, services).
7. Tests: functional (default, support only, narrowed kinds, failure, nothing allowed, unknown route, full events),
   unit (model, gate), the route map, the sidebar merge.
8. Docs: API.md, OpenAPI, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG.

No schema change, no new route, no new lock.
