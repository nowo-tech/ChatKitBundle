# Tasks: "Also send to #channel" and files in the thread composer (2.42.0)

- [x] T001 Spec, data model, contract, questions Q-027-1 … Q-027-17 with recommendations (this branch)
- [x] T001b Beacon and CLIENTS review folded in (C1–C3, B1–B6); Q-027-17 revised, Q-027-18 and Q-027-19 added; MySQL / MariaDB DDL measured
- [ ] T002 Owner answers to Q-027-1 … Q-027-19
- [ ] T003 Schema: `thread_broadcast` column and `idx_nowo_chat_message_broadcast`; UPGRADING "To 2.42.0" (four dialects; MySQL / MariaDB with and without the search FULLTEXT index, Q-027-19)
- [ ] T004 Domain: `ChatMessage::replyIn(broadcast)`, `ChatDraft::$broadcast`, `ChatThreads::reply(broadcast)`, `postWith()` carries origin and flag, `ChatVoter::THREAD_BROADCAST`, config switch, companion host port, `ChatChannelThreadReplyPolicyInterface` (B1)
- [ ] T005 Queries: two-branch `findPage()`, `findIdBefore()`, `findLatest()`, `findLatestByConversationIds()`, `countUnreadByConversation()`; roots fetched with the page
- [ ] T006 Pipeline: bump + store + storeReply for a broadcast draft; `announce()` push to all readers once
- [ ] T007 Presenters: `threadBroadcast`, `threadContext`, `canBroadcast`, `features.threadBroadcast`, realtime `ids` field, search hit, export, `ChatMessageView` + `ChatThreadContextView` (B5); `threadContext` per reader and never in push / digest / preview / forward (B3, C2); `ids` flag on deleted replies (C1)
- [ ] T008 Web route `POST …/thread`: `attachments` and `broadcast`; client API `broadcast`; OpenAPI
- [ ] T009 Import: `ChatImportMessage::$broadcast`, chunk writer, `false → true` re-mark of existing rows under the row lock (B2), report `created` / `marked`
- [ ] T010 Front end: pane checkbox and marker, channel context row, routing in `ThreadView` / `dock.ts`, pane `AttachmentTray`, calm `broadcast_not_allowed` notice keeping the composer (C3); seven keys in all seven languages; assets rebuilt
- [ ] T011 Tests: unit, integration (four databases), concurrency, worker, Vitest, Playwright; review additions (reply-only channel, stale `canBroadcast`, import re-mark, trash / purge / export once, paging and realtime, migration CI job)
- [ ] T012 Docs: USAGE, API, CONCURRENCY, FRANKENPHP-WORKER-AUDIT, CHANGELOG [Unreleased]
