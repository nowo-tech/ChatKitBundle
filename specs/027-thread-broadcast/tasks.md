# Tasks: "Also send to #channel" and files in the thread composer (2.42.0)

- [x] T001 Spec, data model, contract, questions Q-027-1 … Q-027-17 with recommendations (this branch)
- [x] T001b the host application and CLIENTS review folded in (C1–C3, B1–B6); Q-027-17 revised, Q-027-18 and Q-027-19 added; MySQL / MariaDB DDL measured
- [x] T002 Owner answers to Q-027-1 … Q-027-19
- [x] T003 Schema: `thread_broadcast` column and `idx_nowo_chat_message_broadcast`; UPGRADING "To 2.42.0" (four dialects; MySQL / MariaDB with and without the search FULLTEXT index, Q-027-19)
- [x] T004 Domain: `ChatMessage::replyIn(broadcast)`, `ChatDraft::$broadcast`, `ChatThreads::reply(broadcast)`, `postWith()` carries origin and flag, `ChatVoter::THREAD_BROADCAST`, config switch, companion host port, `ChatChannelThreadReplyPolicyInterface` (B1)
- [x] T005 Queries: two-branch `findPage()`, `findIdBefore()`, `findLatest()`, `findLatestByConversationIds()`, `countUnreadByConversation()`; roots fetched with the page
- [x] T006 Pipeline: bump + store + storeReply for a broadcast draft; `announce()` push to all readers once
- [x] T007 Presenters: `threadBroadcast`, `threadContext`, `canBroadcast`, `features.threadBroadcast`, realtime `ids` field, search hit, export, `ChatMessageView` + `ChatThreadContextView` (B5); `threadContext` per reader and never in push / digest / preview / forward (B3, C2); `ids` flag on deleted replies (C1)
- [x] T008 Web route `POST …/thread`: `attachments` and `broadcast`; client API `broadcast`; OpenAPI
- [x] T009 Import: `ChatImportMessage::$broadcast`, chunk writer, `false → true` re-mark of existing rows under the row lock (B2), report `created` / `marked`
- [x] T010 Front end: pane checkbox and marker, channel context row, routing in `ThreadView` / `dock.ts`, pane `AttachmentTray`, calm `broadcast_not_allowed` notice keeping the composer (C3); seven keys in all seven languages; assets rebuilt
- [x] T011 Tests: unit, integration (four databases), concurrency, worker, Vitest, Playwright; review additions (reply-only channel, stale `canBroadcast`, import re-mark, trash / purge / export once, paging and realtime, migration CI job)
- [x] T012 Docs: USAGE, API, CONCURRENCY, FRANKENPHP-WORKER-AUDIT, CHANGELOG [Unreleased]

Built on `feat/thread-broadcast` (2026-12-24). T011 as run: PHPUnit unit (`ChatThreadBroadcastEntitiesTest`), functional
(`ChatThreadBroadcastApiTest`, `ChatClientApiThreadBroadcastTest`: routes, codes, feature, `canBroadcast`, reply-only
channel, option off, idempotency, realtime, search, export, delete), import (`ChatImporterBroadcastTest`), races
(`ConcurrentWritersTest::testBroadcastReplies…`, two workers) on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 (the
functional broadcast tests run there too); Vitest (`thread-broadcast.test.ts`); Playwright
(`demo/symfony8/e2e/tests/thread-broadcast-242.spec.ts`).

- [x] T013 Audit ZPN fixes: UPGRADING large-table path measured again (INSTANT refused after dropping FULLTEXT; drop →
  `INPLACE, LOCK=NONE` → online index → search rebuild, which blocks writes; gh-ost / pt-osc the only zero-block path,
  with when to choose it); files on a thread reply need SEND (reply-only members, old drafts: `403 read_only`); a
  replayed key answers before the broadcast and files checks; a root's edit or delete publishes its newest broadcast
  replies again (and the web client clears the excerpt at once on delete); notification preview `threadBroadcast`;
  bot-card root without author id in `ChatThreadContextView`; import marks after the chunk's insert flush. Tests
  added (`ChatThreadBroadcastReviewTest`: web files, reply-only drafts on both routes, replay, support over HTTP,
  `403 feature_unavailable`, paging across both branches with `hasMore`, preview, republish, export / purge once;
  `ConcurrentWritersTest::testBroadcastRepliesAgainstTheDeletionOfTheirRoot`; Vitest root delete / edit repaint).
  Trash is covered by the 2.40 trash tests (a broadcast reply is an ordinary reply row there); no migration CI job
  (UPGRADING's DDL measured by hand).
