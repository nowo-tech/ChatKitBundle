# Tasks: bot cards, thread replies and card actions (2.16.0)

- [x] T001 Config `bots`, `ChatBots`, `ChatBotIdentity`, `ChatBotIdentityProviderInterface`
- [x] T002 `ChatMessage` bot card, `ChatService::postBotCard()` / `replaceBotCard()`, `ChatBotCardsInterface`
- [x] T003 Presenter, push, previews, search, client API: the bot as author
- [x] T004 `post` / `select` kinds, `ChatCardActionHandlerInterface`, `ChatCardActions`, controller routes
- [x] T005 Dock: `card-actions.ts`, API client, CSS, translations
- [x] T006 Tests: unit, integration, functional, Vitest
- [x] T007 Docs: USAGE, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG, API.md, OpenAPI
- [x] T008 Audit ZJK: automatic replies validated on save and post, bot-only types honoured only in their bot's card
      messages (render, previews, push, search, actions) (ZJK-1); replay before the card check (ZJK-2); `handle()`
      atomicity documented (ZJK-3)
- [x] T009 FR-017 (2.17.0): `ChatCard::MAX_ACTIONS` 5; `ChatCards::render()` drops the `post` / `select` actions the
      handler's `isAllowed()` refuses; dock "More" overflow menu (`ChatReferences` slots and menu markup,
      `wireCardMenus()`, container-query CSS, `chat.card_more*` translations); tests (PHP cap, sixth refused,
      `isAllowed()` across all five, overflow run; Vitest keyboard path and overflow run; Playwright 390 px layout);
      docs (USAGE, API.md, OpenAPI, CHANGELOG)
- [x] T010 FR-018 (2.18.0): batch permission interface and log-once (ZJS-L1); menu flip / clamp (ZJS-L2),
      `aria-labelledby` and outside-focus close (ZJS-I1), select placement (ZJS-I2), thread panel card runs (ZJS-I3);
      tests (ZJS-I4); docs (USAGE, CHANGELOG, UPGRADING)
