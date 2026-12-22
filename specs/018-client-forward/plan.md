# Plan: client API forward (2.33.0)

1. `ChatClientForwardController` (`GET forward-targets`, `POST …/forward`), registered through the client API route
   loader and `services.php`.
2. `ChatClientApiController`: `me.features.forward`, `me.limits.forwardMaxTargets`, internal helpers for the targets
   (the caller's visible conversations and the picker row).
3. `ChatClientApiGuard::spendSends()`: the send budget once more per extra target (the dock's rule).
4. `ChatForwarder::forward()`: the request's context and the API flag for the comment; the race re-checks under the
   locks (owned target channels before the conversation locks, the source after them). `ChatChannelRepository::lock()`
   takes a shared mode. `ChatService::stillThereShared()` reads whether a message is deleted under a shared row lock in the unit (audit ZOV-M1).
5. `ChatClientApiWriteEvent::FORWARD`.
6. Tests: functional (both routes, every refusal: cross-context source and targets, lost access, archived targets,
   scopes, writes off, caps, keys, replays, files and cards), integration (the race re-checks in the forwarder, dock and
   client), unit (event constant, guard budget).
7. Docs: API.md, OpenAPI, USAGE, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG.

No schema change, no new configuration option, no new host interface.
