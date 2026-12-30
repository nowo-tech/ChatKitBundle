# Feature specification: bot cards, thread replies and card actions (2.16.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.16.0); FR-017 in 2.17.0; FR-018 in 2.18.0 (unreleased)
**Request**: the host application `specs/275-issue-alerts-chat-channels` T008 (issue alerts in organisation chat channels): post an
alert card as a bot, follow-ups as thread replies, *Resolve* / *Assign* from the card, the card kept current in place.
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) · **Reference**: [`docs/USAGE.md`](../../docs/USAGE.md#bot-cards-and-card-actions-216)

## Summary

The host posts typed cards as a configured bot (never a person), optionally as a thread reply, updates them in place,
and readers act on them through `post` / `select` actions that the host's handler authorises and runs. Cards stay
rendered per viewer by the host's card provider (2.6).

## User scenarios

- **US-01 (P1)**: a new issue posts an alert card in the project channel as *Project alerts* (Bot badge).
- **US-02 (P1)**: a regression posts a follow-up card in the thread of the first alert.
- **US-03 (P1)**: a triager resolves or assigns the issue from the card; every open viewer sees the new state.
- **US-04 (P2)**: the alert card shows the issue's current status without new messages (in-place update).
- **US-05 (P2)**: each tenant names its bot.
- **US-06 (P1, 2.17)**: a triager acts on an issue card with *Resolve*, *Archive*, *Assign*, *Analyze with AI* and
  *Open issue*; on a phone (390 px) two show inline and the rest are one keyboard-reachable "More" menu away.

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

- **FR-017** (2.17, host application spec 275 FR-017): a card holds **at most 5 actions** (`ChatCard::MAX_ACTIONS`, was 3),
  enforced where the cap lives (the `ChatCard` model keeps the first 5; a sixth is never rendered and the action route
  refuses it with `card_action_forbidden`). `post` / `select` actions the type's handler `isAllowed()` refuses for the
  reader are dropped at render (`ChatCards::render()`), so they never show, inline, in the menu or in the client API.
  The dock shows the first N inline (N = 3, or 2 when the card is narrow, by a CSS container query) and the rest in an
  accessible **More** menu (button with `aria-haspopup` / `aria-expanded`, `popover="auto"`, `focusgroup="menu"`;
  Enter / Space / arrows / Home / End / Escape with focus return; works at 390 px). A menu item follows exactly the
  inline path (same route, CSRF header, required `Idempotency-Key`, `isAllowed()`, select options, `handle()`). The
  client API v1 keeps `card.actions` flat; clients render their own overflow.

- **FR-018** (2.18, audit ZJS follow-ups): render-time permission checks can be batched
  (`ChatCardActionBatchHandlerInterface::allowedActions()`, once per card type and batch; deny by default) and a
  failing handler is logged once per render (ZJS-L1). Without anchor positioning the "More" menu flips above its
  trigger and is clamped inside the viewport; CSS caps its height (ZJS-L2). The menu is named by its trigger
  (`aria-labelledby`) and closes on outside focus (ZJS-I1). A menu `select` is inserted after the menu (ZJS-I2). Card
  `post` / `select` actions run from the thread panel (ZJS-I3). Tests cover a refused `select` (options and value 403)
  and two readers of one card (ZJS-I4).

## Success criteria

- **SC-001**: tests cover authorization denials, CSRF failure, cross-conversation root / message / card ids, a value
  not offered, the update race, replays and handler failures; PHP line coverage stays at the gate (≥ 99%).
- **SC-002**: no migration, no BC break (new interfaces, new enum cases, trailing defaulted constructor arguments).
