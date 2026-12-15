# Tasks: Guest participants — 2.22

Nothing is started; tasks open once the owner answers Q-G-1..Q-G-18 of [`spec.md`](spec.md#owner-questions) and 2.21.1
(spec 011) is merged.

## 2.22.0 — core (phase 1)

- [ ] T001 Entities `ChatGuestParticipant`, `ChatGuestThreadRead`; user-reference and prefix listeners; schema-validate
      on MySQL / MariaDB / PostgreSQL / SQLite in both user-reference modes
- [ ] T002 Configuration `guests.*` (env only, build fails without `channels.enabled` or a principal service),
      `ChatGuestPrincipalInterface`, `ChatGuestPrincipal` validation, `ChatGuestException` codes
- [ ] T003 `ChatGuestAuthorsInterface::upsertInvited()` / `rename()` (source `invite`, display-name rules, retry-once on
      the unique key)
- [ ] T004 `ChatGuestParticipantsInterface`: join / rejoin (floor under the conversation lock), remove, leave,
      `removeGuestEverywhere`, `participations`, `guestsOf`; channels-only, scope, archived / importing, caps; system
      lines; `ChatGuestJoinedEvent` / `ChatGuestRemovedEvent`; `ChatChannelChange` cases
- [ ] T005 `ChatGuestAccess` intersection, `ChatGuestRequestMemo` (`ResetInterface`), `ChatGuestRequestState`,
      `ChatGuestExclusionListener` (404 on every non-guest route), guards in `ChatVoter`, `ChatChannelVoter`,
      `ChatClientApiGuard`
- [ ] T006 `ChatGuestVoter` + `ChatGuestSubject` (`decide()` twin), voter table tests
- [ ] T007 Floor-bounded timeline and thread queries, guest unread and thread unread SQL, monotonic read cursors;
      members' unread unchanged (regression test)
- [ ] T008 `ChatGuestMessagesInterface`: post / reply / edit / delete with `ChatWriteOrigin::Guest` (no unfurl, no
      `ChatMessageSentEvent` / `ChatThreadReplyEvent`), 422 refusals, budgets, `Idempotency-Key`,
      `ChatGuestMessagePostedEvent` / `ChatGuestMessageChangedEvent`
- [ ] T009 Mentions: `GUEST_TOKEN`, member handles (`ChatGuestHandles`), guest participation check under the lock,
      candidates, `ChatMentionEvent::guestAuthorUuid()`
- [ ] T010 Moderation: `nowo_chat.message.moderate_guest` for channel admins and scope moderators
- [ ] T011 GDPR: `exportGuest` / `eraseGuest` with participations, thread reads and guest-token rewrite (three-step
      erasure); purge of removed rows and the amended orphan-guest rule
- [ ] T012 Concurrency tests (two processes × three databases): join race, join vs remove, post vs remove, post vs
      archive, mention-of-guest vs remove, erasure vs post, rejoin vs remove; worker-mode test (interleaved guest and
      member requests, Igor)
- [ ] T013 Security matrix: route snapshot of every non-guest ChatKit route × method with a guest principal (404), with
      user + guest (404); every guest route with a user only (404), out-of-intersection targets (404), refused content
      (422), CSRF / origin (403), budgets (429); forged member actions on guests; split and single firewall layouts

## 2.22.0 — surface, realtime, members' side, docs (phase 2)

- [ ] T014 `ChatGuestController` + `routes_guest.php`; `ChatGuestPresenter` allow-list (snapshot test)
- [ ] T015 Guest dock: `guest.html.twig`, `nowo_chat_guest_config()`, `guest-dock.ts` → `js/nowo-chat-guest.js`,
      `css/nowo-chat-guest.css` (REQ-ASSETS-001..005), CSP nonce, host layout; Vitest; Playwright 390 px + desktop; axe;
      CSP test page; Modern Web Guidance check
- [ ] T016 Realtime: `ChatTopics::forGuest()`, `ChatGuestRecipients`, guest payloads, revocation /
      `conversation_closed` hints, token route capped by TTL and session expiry; no push for guests
- [ ] T017 `ChatGuestUnreadInterface` (`unreadFor`, `unreadForMany`, authors, mentions, no text)
- [ ] T018 Members' side: *Guest* badge, *This channel has guests*, members panel section, mention autocomplete;
      receipts / presence / typing exclude guests; translations ×7
- [ ] T019 Client API: `author.kind: guest`, `author.guest`, `badges[guest]`, `channel.guests`, `members.guests`;
      OpenAPI + parity test; API.md
- [ ] T020 Docs: USAGE "Guest participants", CONFIGURATION, SECURITY (threat notes), CONCURRENCY (lock order, races),
      UPGRADING (To 2.22.0 with the DDL), CHANGELOG
- [ ] T021 House audit and fixes
