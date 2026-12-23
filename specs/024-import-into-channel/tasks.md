# Tasks: import into an existing channel, name clashes, authorless lines and the settings dialog (2.39.0)

- [x] T001 Spec, contract, questions Q-024-1 … Q-024-18 with recommendations
- [x] T002 `ChatImportChannel` (`targetChannelUuid`, `addMembers`, `allowSuffix`, private default), `ChatImportException` (`channel_conflict`, `target_forbidden`, `channelUuid`), views (`target`, `duplicatesElsewhere`)
- [x] T003 `ChatImporter`: target checks under the locks, kept channels, members, read floor, re-pointing (`channel_was`), discard, name clash
- [x] T004 `hasNativeMessages()` leaves out channel and system lines
- [x] T005 `ChatImportChunkWriter`: `duplicatesElsewhere` over the key's previous channels
- [x] T006 Schema: `nowo_chat_import_channel.target`
- [x] T007 `ChatPresenter` and the dock: no author name for channel and system lines; the no-JS page
- [x] T008 `name_taken` `archived`; *Channel settings* field errors; the confirmation modal (no `window.confirm()`)
- [x] T009 Tests: import (database matrix, incident regression), functional, TypeScript; assets rebuilt
- [x] T010 Docs: API.md, OpenAPI, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG [Unreleased]
