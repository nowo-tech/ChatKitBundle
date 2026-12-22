# Plan: client API, links and composer (2.35.0)

1. `ChatClientLinksController` (`GET|POST conversations/{uuid}/pinned-links`, `PATCH|DELETE
   conversations/{uuid}/pinned-links/{linkUuid}`, `GET link-previews`, `GET conversations/{uuid}/host-entries`),
   registered through the client API route loader and `services.php`.
2. `ChatLinks::add()`, `update()`, `remove()`: optional `$before` / `$after` (the key's claim first, its completion last,
   in the unit). Keyed `update()` / `remove()` lock the conversation row and read the link again under it.
3. `ChatComposerScope::$api`, `ChatCards::composerScope(..., $api)`; the client API passes `true`.
4. `ChatClientApiController`: the `me.features` flags (`pinnedLinks`, `pinnedLinkWrite`, `linkPreviews`, `hostEntries`)
   and `me.limits` values.
5. `client_api.host_entries` (Configuration, extension parameter, controller and `me`).
6. `ChatClientApiWriteEvent`: `pinned_link_add`, `pinned_link_edit`, `pinned_link_remove`.
7. Tests: functional (every route, refusals, scopes, writes off, contexts, replays, the switch), database races (cap,
   double add, edit against removal), unit (scope, configuration).
8. Docs: API.md, OpenAPI, USAGE, SECURITY, CONCURRENCY, UPGRADING, CHANGELOG.

No schema change, no new host interface.
