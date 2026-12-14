# Feature specification: bot cards, thread replies and card actions (2.16.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.16.0, unreleased)
**Request**: Beacon `specs/275-issue-alerts-chat-channels` T008 (issue alerts in organisation chat channels): post an
alert card as a bot, follow-ups as thread replies, *Resolve* / *Assign* from the card, the card kept current in place.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) · **Reference**: [`docs/USAGE.md`](../../docs/USAGE.md#bot-cards-and-card-actions-216)

## Summary

The host posts typed cards as a configured bot (never a person), optionally as a thread reply, updates them in place,
and readers act on them through `post` / `select` actions that the host's handler authorises and runs. Cards stay
rendered per viewer by the host's card provider (2.6).

## User scenarios

- **US-01 (P1)**: a new issue posts an alert card in the project channel as *Beacon alerts* (Bot badge).
- **US-02 (P1)**: a regression posts a follow-up card in the thread of the first alert.
- **US-03 (P1)**: a triager resolves or assigns the issue from the card; every open viewer sees the new state.
- **US-04 (P2)**: the alert card shows the issue's current status without new messages (in-place update).
- **US-05 (P2)**: each tenant names its bot.

## Functional requirements

- **FR-BOT-001**: `bots.<key>: {name, avatar_url, card_types}` per profile; a bot's card types are bot-only (people get
  `card_not_allowed`, whatever `canShare()` answers).
- **FR-BOT-002**: `ChatBotCardsInterface::post(conversationUuid, botKey, type, id, ?threadRootUuid): ChatMessageView`;
  `kind: card`, no author, the bot identity stored with the message; refusals `unknown_bot`, `invalid_card`,
  `card_not_allowed`, `not_threadable`, `ChatNotFoundException` (conversation, root of another conversation / deleted /
  look-alike).
- **FR-BOT-003**: `ChatBotIdentityProviderInterface::identity(botKey, conversationUuid, ?channelKey): ?ChatBotIdentity`
  renames a configured bot (same key only); failures are logged and skipped.
- **FR-BOT-004**: `ChatBotCardsInterface::update(conversationUuid, messageUuid, type, id, ?expectedRevision)` replaces a
  bot card in place under the conversation lock; `not_bot_card`, `card_conflict` (stale revision), `not_found`;
  `message_updated` sent; `cardRevision` grows by one.
- **FR-ACT-001**: `ChatCardAction::post()` / `::select()`; `ChatCardActionHandlerInterface` (`cardType`, `isAllowed`,
  `options`, `handle`), one per type.
- **FR-ACT-002**: dock routes `GET …/cards/{type}/{id}/actions/{action}/options` and `POST …/actions/{action}`:
  CSRF, action rate limit, required `Idempotency-Key`; deny by default (readable conversation, message of it holding
  the card, action offered by the viewer's render with the kind, `isAllowed()`); `select` value re-checked against the
  current options; one run per key; handler failures `card_action_failed`; card refreshed after a run.
- **FR-ACT-003**: bot names show as the author in the timeline, list, push, notification previews and search; the
  client API exposes `author.bot`, `author.botKey`, `cardRevision`.

## Success criteria

- **SC-001**: tests cover authorization denials, CSRF failure, cross-conversation root / message / card ids, a value
  not offered, the update race, replays and handler failures; PHP line coverage stays at the gate (≥ 99%).
- **SC-002**: no migration, no BC break (new interfaces, new enum cases, trailing defaulted constructor arguments).
