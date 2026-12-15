# Plan: Guest participants — 2.22

Spec: [`spec.md`](spec.md). Nothing here is built yet. Builds on [spec 010](../010-chatkit-owned-channels/plan.md)
(2.19.0 / 2.20.0 owned channels) and [spec 011](../011-import-api/plan.md) (2.21.0 guest authors, 2.21.1); work starts
once 2.21.1 is merged and the owner has answered Q-G-1..Q-G-18.

## Units

- **New**:
  - Entities `Entity/ChatGuestParticipant` (`nowo_chat_guest_participant`), `Entity/ChatGuestThreadRead`
    (`nowo_chat_guest_thread_read`); repositories with `ChatKitRowLock` reads, the intersection query, the guest
    unread / authors / mentions queries and the floor-bounded page queries.
  - Contracts `ChatGuestPrincipalInterface` (host port, required when `guests.enabled`),
    `ChatGuestParticipantsInterface` (host facade), `ChatGuestMessagesInterface` (guest facade),
    `ChatGuestUnreadInterface` (host digest facade).
  - Models `ChatGuestPrincipal`, `ChatGuestParticipationView`, `ChatGuestMemberView`, `ChatGuestConversationView`,
    `ChatGuestMessageView`, `ChatGuestPage`, `ChatGuestMentionCandidate`, `ChatGuestUnreadView`; enum
    `ChatGuestRemoval`; `ChatGuestException` (codes).
  - `Guest/ChatGuestAccess` (intersection), `Guest/ChatGuestRequestMemo` (`ResetInterface`), `Guest/ChatGuestRequestState`,
    `Guest/ChatGuestParticipants`, `Guest/ChatGuestMessages`, `Guest/ChatGuestUnread`, `Guest/ChatGuestPresenter`,
    `Guest/ChatGuestHandles`, `Guest/ChatGuestRecipients`; `ChatWriteOrigin::Guest`.
  - Security: `Security/ChatGuestVoter`, `Security/ChatGuestSubject`, `EventListener/ChatGuestExclusionListener`.
  - Controller `Controller/ChatGuestController` + `Resources/config/routes_guest.php` (`nowo_chat_guest_*`).
  - Events `ChatGuestJoinedEvent`, `ChatGuestRemovedEvent`, `ChatGuestMessagePostedEvent`,
    `ChatGuestMessageChangedEvent`.
  - Twig `guest.html.twig`, `ChatGuestExtension` (`nowo_chat_guest_config()`); assets `guest-dock.ts` → `js/nowo-chat-guest.js`,
    `css/nowo-chat-guest.css`; translations `chat.guest.*` ×7.
- **Extended**:
  - `ChatGuestAuthorsInterface` (`upsertInvited`, `rename`), `ChatGuestAuthor` (source `invite` rules).
  - `ChatVoter`, `ChatChannelVoter` (deny on a guest request state; `nowo_chat.message.moderate_guest` for channel
    admins), `ChatClientApiGuard` (guest request state).
  - `ChatMessaging` body pipeline (`ChatWriteOrigin::Guest`: no unfurl, no `ChatMessageSentEvent` /
    `ChatThreadReplyEvent`, guest budgets), `ChatMentions` (`GUEST_TOKEN`, member handles, guest participation check
    under the conversation lock), `ChatMentionEvent::guestAuthorUuid()`.
  - `ChatTopics::forGuest()`, `ChatNotifier` / `ChatPublisher` (guest recipients and payloads, revocation hints).
  - `ChatPresenter` and the client API views (`author.kind: guest`, `badges[guest]`, `channel.guests`, `members.guests`),
    OpenAPI, parity test; members' dock (badge, header note, members panel, mention autocomplete).
  - `ChatPersonalData` (`exportGuest` / `eraseGuest` with participations and guest mention rewrite), `nowo:chat:purge`
    (removed rows, amended orphan-guest rule), `ChatConversationPurger` (cascade check).
  - `ChatChannelChange` (`guest_joined`, `guest_removed`), `Configuration` (`guests.*`), `NowoChatKitExtension`
    (build checks), `UserReferenceListener` (`added_by_*`, `removed_by_*`).

## Configuration (per profile)

```yaml
guests:
    enabled: false                 # env only; needs channels.enabled: true and guests.principal
    principal: null                # service id of ChatGuestPrincipalInterface
    layout_template: null          # UiKit layout of the guest page
    max_per_conversation: 50       # 1..500
    max_conversations_per_guest: 50 # 1..200
    realtime_token_ttl: 600        # 60..3600 s, capped by the principal's expiry
    poll_seconds: 30
    removed_retention_days: 90
    limits:
        posts_per_minute: 20
        posts_per_day: 500
        actions_per_minute: 60
        reads_per_minute: 120
        mention_lookups_per_minute: 30
```

## Decisions

- A guest participant is a 2.21 guest author with `source: invite` plus a participation row; never a user, never a
  `nowo_chat_participant`, never a channel rule.
- Access is the intersection of the host principal and ChatKit's own rows, re-read on every request.
- Three independent layers keep guests off user paths (types, exclusion listener, voter guards); every denial is 404.
- The read floor is an id taken under the conversation lock; replies follow their root.
- Guest content goes through the members' pipeline with `ChatWriteOrigin::Guest`; refusals are 422 with stable codes.
- A dedicated presenter and a separate script entry for guests (allow-list, no member-only code shipped).
- One realtime topic per guest; recipients decided per publish, so removal is immediate.
- Lock order channel → conversation → participant rows; the guest author row is locked alone.
- No Doctrine migration class (house rule); UPGRADING "To 2.22.0" carries the DDL from the spec.

## Order of work

1. Tables, entities, `upsertInvited` / `rename`, participants facade (join / rejoin / remove / everywhere), principal
   port, `ChatGuestAccess`, request memo and state, exclusion listener, voter guards, `ChatGuestVoter`; unit +
   integration + concurrency + worker tests; the security matrix skeleton (route snapshot).
2. Guest messages facade: floor pages, threads, post / edit / delete with the pipeline origin, refusals, budgets,
   idempotency, read cursors, leave; mentions (guest token, handles, candidates); moderation attribute; events;
   GDPR and purge.
3. Guest surface: controller, routes, Twig, `guest-dock.ts`, CSS, CSP nonce, translations; realtime topic, token
   route, guest payloads, revocation hints; `ChatGuestUnreadInterface`.
4. Members' side: badge, header note, members panel guests section, mention autocomplete, client API fields, OpenAPI.
5. Docs: USAGE "Guest participants" (host wiring with a Beacon-like example), CONFIGURATION, SECURITY (threat notes),
   CONCURRENCY (lock order, races), API, UPGRADING (To 2.22.0 + DDL), CHANGELOG; house audit, fixes, draft PR.
