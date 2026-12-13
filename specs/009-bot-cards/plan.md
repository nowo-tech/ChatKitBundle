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
