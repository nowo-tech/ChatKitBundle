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
