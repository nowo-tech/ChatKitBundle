# Plan: bot cards, thread replies and card actions (2.16.0)

## Units

- New: `Contract/ChatBotCardsInterface` (alias of `Card/ChatBotCards`), `Contract/ChatBotIdentityProviderInterface`,
  `Contract/ChatCardActionHandlerInterface`, `Card/ChatBots`, `Card/ChatCardActions`, `Card/ChatCardActionRefused`,
  `Controller/ChatCardActionsController`, `Model/ChatBotIdentity`, `Model/ChatCardActionOption`,
  `Model/ChatCardActionResult`, dock `card-actions.ts`.
- Extended: `ChatMessage` (`KIND_CARD`, `botCard()`, `replaceCard()`, revision in `meta`), `ChatService`
  (`postBotCard()`, `replaceBotCard()`), `ChatReferences` (bot-only types, action buttons), `ChatPresenter`, push,
  previews, search, client API, `ChatCardActionKind` (`Post`, `Select`), `ChatCardAction`, `Configuration` (`bots`).

## Decisions

- The bot identity is a snapshot in `meta` (rendering needs no service; a renamed bot keeps old messages as posted).
- No author row: the bot cannot be mistaken for a person and no member can act as it; no route posts as a bot.
- Bot-only card types close the spoofing path of a person typing the token.
- Actions are checked against the viewer's own render first (an action not shown is not allowed), then the host's
  `isAllowed()`; the `select` value against the options listed now.
- Double submits: a required `Idempotency-Key`, claimed and completed in the same ChatKit transaction as the run.
- Updates: the conversation row lock serialises writers, the optional revision makes a stale writer fail.
- No migration: `kind` is `varchar(16)`, the snapshot and the revision live in the JSON `meta`.

## 2.17 (FR-017): five actions and the "More" menu

- The cap stays in the `ChatCard` model (first 5 kept), so the render, the client API and the action route's
  "offered by the viewer's render" check all agree; the sixth is refused without a new code path.
- Host refusals are filtered in `ChatCards::render()` (handled kinds only; links stay the provider's decision; no
  handler → unchanged). The route keeps its own `isAllowed()` check (defence in depth).
- Overflow is pure markup + CSS: every action inline with its slot, repeated from the third on inside the menu; a
  container query picks N (3, or 2 under 20rem). No width sniffing in script. The menu follows the Modern Web Guidance
  `menu` pattern (invoker command / `popovertarget`, `popover="auto"`, `focusgroup="menu nomemory"` with a script
  fallback, anchor positioning with a script fallback, all inline without the Popover API).
- Menu items carry the same `data-card-*` attributes as inline actions, so `wireCardRuns()` wires both identically.

## 2.18 (FR-018): audit ZJS follow-ups

- Batching is an opt-in sub-interface, so existing handlers keep working; the routes keep the per-action
  `isAllowed()` (defence in depth). "Log once" is a local flag per `render()` call, never a memo across requests
  (worker mode).
- Menu placement follows Modern Web Guidance `menu` (script fallback: below, flip, clamp; CSS `max-block-size`).
  Outside-focus close is one document `focusin` listener for all card menus, tracking the open ones.
