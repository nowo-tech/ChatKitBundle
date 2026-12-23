# Tasks: client API, the client feature policy and the support only mode (2.38.0)

- [x] T001 Spec, contract, open questions Q1–Q16
- [x] T002 `ChatClientFeaturePolicyInterface`, `ChatClientFeatures`, `AllowAllChatClientFeaturePolicy`, `ChatClientFeatureGate`
- [x] T003 Guard: the policy after the context, the route map, `feature_unavailable`, fail closed
- [x] T004 Visibility: kinds, other people's tickets, `refuse()` in every single lookup, lists
- [x] T005 `GET me` (`features`, `conversationKinds`, `readMarks`, `threads`), the search box, realtime, send bodies
- [x] T006 `GET person` `options.sidebarKeys`; `mergeSidebarState()` keeps hidden folds
- [x] T007 `client_api.feature_policy` (configuration, extension, services, `kernel.reset`)
- [x] T008 Tests: functional, unit, the route map; run in CI (DB matrix)
- [x] T009 Docs: API.md, OpenAPI, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG [Unreleased]
