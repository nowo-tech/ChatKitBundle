# Tasks: delete a channel into a restorable trash (2.40.0)

- [x] T001 Spec, contract, design decisions D1–D10, questions Q-025-1 … Q-025-17 with recommendations
- [x] T002 Schema: `nowo_chat_channel.deleted_at` and its index; `ChatChannel::trash()` / `untrash()` / `isHidden()`
- [x] T003 `ChatChannelVoter::DELETE` / `RESTORE`; `permissions.delete`; `channels.undeletable_names`, `channels.trash_days`, `ChatChannelDeletePolicyInterface`
- [x] T004 `ChatChannelTrash`: delete, restore, list, purge (locks, counts, parked import mappings, realtime, events)
- [x] T005 Hidden everywhere: repository filters, owned store, manager actions, forward, send and buzz (shared channel lock), import guards
- [x] T006 `ChatChannelsInterface` methods, web routes, dock configuration; `nowo:chat:purge` runs the trash first
- [x] T007 Dock: the typed-name modal, **Delete channel**, **Deleted channels**, `channel_deleted`; seven languages; assets rebuilt
- [x] T008 Tests: integration, races on the database matrix (filter `ChatChannelTrash`), functional, TypeScript
- [x] T009 Docs: API.md, OpenAPI, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG [Unreleased]
