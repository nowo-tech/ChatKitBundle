# Tasks: "Also send to #channel" and files in the thread composer (2.42.0)

- [x] T001 Spec, data model, contract, questions Q-027-1 … Q-027-17 with recommendations (this branch)
- [ ] T002 Owner answers to Q-027-1 … Q-027-17
- [ ] T003 Schema: `thread_broadcast` column and `idx_nowo_chat_message_broadcast`; UPGRADING "To 2.42.0" (four dialects)
- [ ] T004 Domain: `ChatMessage::replyIn(broadcast)`, `ChatDraft::$broadcast`, `ChatThreads::reply(broadcast)`, `postWith()` carries origin and flag, `ChatVoter::THREAD_BROADCAST`, config switch, companion host port
- [ ] T005 Queries: two-branch `findPage()`, `findIdBefore()`, `findLatest()`, `findLatestByConversationIds()`, `countUnreadByConversation()`; roots fetched with the page
- [ ] T006 Pipeline: bump + store + storeReply for a broadcast draft; `announce()` push to all readers once
- [ ] T007 Presenters: `threadBroadcast`, `threadContext`, `canBroadcast`, `features.threadBroadcast`, realtime `ids` field, search hit, export, `ChatMessageView`
- [ ] T008 Web route `POST …/thread`: `attachments` and `broadcast`; client API `broadcast`; OpenAPI
- [ ] T009 Import: `ChatImportMessage::$broadcast`, chunk writer, run report count
- [ ] T010 Front end: pane checkbox and marker, channel context row, routing in `ThreadView` / `dock.ts`, pane `AttachmentTray`; translations (seven languages); assets rebuilt
- [ ] T011 Tests: unit, integration (four databases), concurrency, worker, Vitest, Playwright
- [ ] T012 Docs: USAGE, API, CONCURRENCY, FRANKENPHP-WORKER-AUDIT, CHANGELOG [Unreleased]
