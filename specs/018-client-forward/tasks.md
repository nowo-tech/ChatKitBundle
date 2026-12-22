# Tasks: client API forward (2.33.0)

- [x] T001 Spec, contract in API.md, open questions
- [x] T002 ChatClientForwardController, route loader, services
- [x] T003 ChatForwarder context and race re-checks; channel shared lock; send budget per target
- [x] T004 `me.features.forward`, `me.limits.forwardMaxTargets`, write event action
- [x] T005 Tests: functional (forward, owned channels, off, writes off, budget) and a ConcurrentWritersTest race (forward against delete of the source)
- [x] T006 Docs: API.md, OpenAPI, USAGE, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG
