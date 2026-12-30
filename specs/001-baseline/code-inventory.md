# Chat Kit Bundle — baseline code inventory

**Package**: `nowo-tech/chat-kit-bundle`  
**Last audited**: 2026-12-30 (2.50.0: every file of `git ls-files src` listed once, 662 files; earlier: 2026-12-17 (2.20.1: +75 units of 2.16-2.20, bot cards, card actions, owned channels, runtime settings, after-commit events, `webUrl`, message origin, see the last section; 2026-11-29 2.12.0: 428 production files; 2.10.0: 385 production files, +2 units of 2.9.0 and 2.10.0, see the last section; 2.7.0: 381 production files; 2.6.0: 342 production files, `git ls-files src` minus the Vitest suite, `assets/README.md` and the build output `nowo-chat.js`; the 5 rows of files removed in 2.0.0 are gone))  
**Files**: **662/662** files of `src/`, the Vitest suite, the assets README and the build output included.  
**Audit command**: `git ls-files src | wc -l`

## Scope notes

- Vitest files under `src/Resources/assets/tests/` are test code, not shipped behaviour; they are listed in the last section.
- `src/Resources/public/js/nowo-chat.js` is the Vite **build output** of `index.ts` / `iife.ts` (`FR-BUILD-001`).
- Covers the 1.2 "hide the dock to the side" feature (`FR-TS-007`, `FR-TWIG-003`, `FR-THEME-003`): no new file, existing units extended.
- Covers 1.3: dock Form types (`FR-TWIG-004`), page mark-read script `page.ts` (`FR-TS-008`), page layout global and asset blocks (`FR-TWIG-002`).
- Covers 1.33 (message menu and context menu, `FR-MENU-001`): one new unit `message-menu.ts`; `ChatApiController`, `ChatMarkdownRenderer`, `ChatPresenter`, `ChatDockExtension`, `Configuration`, `_templates.html.twig`, `thread.ts`, `dock.ts`, `api.ts`, `types.ts`, `nowo-chat.css` and the translations extended.
- Covers 1.35 (richer message menu, `FR-MENU-002`): new units `ChatEmojiCatalog`, `ChatSavedMessage`, `ChatReadMark`, their repositories, `ChatMessageActions`, `ChatReadTimes`, `ChatMessageMenu` / `ChatMessageActionsInterface`, three events, `saved.html.twig`, `message-info.ts`, `saved-page.ts`; `ChatParticipant`, `ChatUserSettings`, `ChatService`, `ChatVoter`, the controllers, `ChatPersonalData`, `ChatPurgeCommand`, `ChatApiExceptionListener`, `ChatConflictResponseFormatter`, the templates, `thread.ts`, `message-menu.ts` and the translations extended.
- Covers 1.36 (forward, threads, edit history, `FR-MENU-003`): new units `ChatMessageRevision`, `ChatThreadRead`, `ChatIdempotencyKey` and their repositories, `ChatMenuOptions`, `ChatDraft`, `ChatIdempotency`, `ChatThreads`, `ChatForwarder`, `ChatEditHistory`, `ChatForwardPolicyInterface` / `AllowAllChatForwardPolicy` / `ChatForwardRequest`, `ChatHistoryPolicyInterface` / `NoChatHistoryReaders` / `ChatHistoryRequest`, four events, `forward-dialog.ts`, `thread-panel.ts`; `ChatMessage`, `ChatService` (`post()`), `ChatMessageRepository`, `ChatVoter`, `ChatPresenter`, `ChatNotifier`, `ChatApiController`, `ChatMessageMenu`, `ChatPersonalData`, `ChatPurgeCommand`, the templates, `thread.ts`, `dock.ts`, `message-info.ts` and the translations extended.
- Covers 1.37 (message search, `specs/002-message-search/`): new units under `src/Search/` and `src/SearchKit/`, `ChatSearchController`, `ChatSearchIndexCommand`, `ChatMessageSearchType`, `search.html.twig`; `Configuration`, `NowoChatKitExtension`, `services.php`, `ChatDockExtension`, `ChatPage`, `_templates.html.twig`, `nowo-chat.css` and the translations extended.
- `src/Resources/assets/README.md` is documentation; `demo/` and `.symfony/` (Flex recipe, see `docs/INSTALLATION.md`) are out of inventory scope.

## Coverage summary

| Category | Mapped |
| --- | ---: |
| Bundle, configuration & DI | 8 |
| Domain model & persistence | 17 |
| Contracts & value objects | 11 |
| Access control | 2 |
| Messaging | 13 |
| HTTP | 6 |
| Realtime, presence & notifications | 15 |
| Privacy & retention | 2 |
| Twig, markup & theme | 9 |
| Browser (TypeScript) | 17 |
| Translations | 7 |
| Automatic replies, avatars & author badges | 11 |
| Links (pinned links and links panel) | 14 |
| Mentions, references & quick replies | 13 |
| Channels, sidebar & preferences | 14 |
| Support tickets | 12 |
| Application ports (framework-free twins, messaging by id) | 20 |
| User reference modes (relation, id, string) | 10 |
| Private entity manager, savepoints & write concurrency | 14 |
| Retention policy | 8 |
| Browser (TypeScript) — feature modules | 15 |
| Message search (1.37) | 17 |
| Sources added 1.34–2.2 (sweep 2026-11-22) | 54 |
| Client API v1 (2.4) | 16 |
| Typed cards and host slots (2.6) | 17 |
| Typed card updates (2.8) | 2 |
| Attachments and the secret hand-off (2.7) | 39 |
| Client API module gate and on-demand dialog (2.9, 2.10) | 2 |
| Notification previews, desktop heartbeat, request ids (2.11) | 17 |
| Files, previews and link unfurls (2.12) | 28 |
| Sources added 2.16–2.20 (REQ audit remediation 2026-12-17) | 75 |
| Contacts and direct conversations (2.28) | 4 |
| Generic card lines (2.29) | 1 |
| Sources added 2.21 to 2.51 | 105 |
| Vitest suite and test fixtures | 60 |
| **Total** | **675** |

## Bundle, configuration & DI

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/DependencyInjection/Compiler/RealtimeTransportPass.php` | US-05 | FR-DI-002 |
| `src/DependencyInjection/Compiler/TwigPathsPass.php` | US-01, US-08 | FR-BUNDLE-001 |
| `src/DependencyInjection/Configuration.php` | US-01, US-08 | FR-CFG-001 |
| `src/DependencyInjection/NowoChatKitExtension.php` | US-01 | FR-CFG-002, FR-DI-001 |
| `src/NowoChatKitBundle.php` | US-01 | FR-BUNDLE-001 |
| `src/Resources/config/routes.php` | US-01 | FR-ROUTE-001 |
| `src/Doctrine/TablePrefixListener.php` | US-01 | FR-ORM-001 |
| `src/Resources/config/services.php` | US-01 | FR-DI-001 |

## Domain model & persistence

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Entity/ChatConversation.php` | US-02, US-03, US-04 | FR-MODEL-001 |
| `src/Entity/ChatMessage.php` | US-02 | FR-MODEL-001 |
| `src/Entity/ChatParticipant.php` | US-02, US-05 | FR-MODEL-002 |
| `src/Entity/ChatReaction.php` | US-02 | FR-MODEL-002 |
| `src/Entity/ChatSavedMessage.php` | US-02 | FR-MENU-002 |
| `src/Entity/ChatReadMark.php` | US-02 | FR-MENU-002 |
| `src/Entity/ChatUserSettings.php` | US-05, US-06 | FR-MODEL-002 |
| `src/Entity/PublicIdTrait.php` | US-02 | FR-MODEL-001 |
| `src/Enum/ConversationKind.php` | US-02, US-03, US-04 | FR-MODEL-001 |
| `src/Enum/SupportStatus.php` | US-04 | FR-MODEL-001 |
| `src/Repository/ChatConversationRepository.php` | US-02, US-04 | FR-MODEL-003 |
| `src/Repository/ChatMessageRepository.php` | US-02, US-09 | FR-MODEL-003 |
| `src/Repository/ChatParticipantRepository.php` | US-02, US-05 | FR-MODEL-003 |
| `src/Repository/ChatReactionRepository.php` | US-02 | FR-MODEL-003 |
| `src/Repository/ChatSavedMessageRepository.php` | US-02 | FR-MENU-002 |
| `src/Repository/ChatReadMarkRepository.php` | US-02 | FR-MENU-002 |
| `src/Repository/ChatUserSettingsRepository.php` | US-05, US-06 | FR-MODEL-003 |

## Contracts & value objects

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Channel/NullChannelProvider.php` | US-03 | FR-DI-001, FR-CONTRACT-003 |
| `src/Contract/ChatAccessPolicyInterface.php` | US-01, US-02, US-04 | FR-CONTRACT-002 |
| `src/Contract/ChatDigestSenderInterface.php` | US-06 | FR-CONTRACT-004 |
| `src/Contract/ChatDirectoryInterface.php` | US-01, US-02 | FR-CONTRACT-001 |
| `src/Contract/ChatLinkPreviewProviderInterface.php` | US-10 | FR-CONTRACT-004 |
| `src/Contract/ChatPushSenderInterface.php` | US-06 | FR-CONTRACT-004 |
| `src/Model/ChatChannel.php` | US-03 | FR-MODEL-004 |
| `src/Model/ChatContact.php` | US-02 | FR-MODEL-004 |
| `src/Model/ChatDigestItem.php` | US-06 | FR-MODEL-004 |
| `src/Model/ChatLinkPreview.php` | US-10 | FR-MODEL-004 |
| `src/Model/ChatUserInterface.php` | US-01 | FR-MODEL-004 |

## Access control

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Security/ChatAccess.php` | US-02, US-03, US-04 | FR-AUTHZ-001 |
| `src/Security/ChatVoter.php` | US-02, US-03, US-04 | FR-AUTHZ-002 |

## Messaging

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Event/ChatMessageDeletedEvent.php` | US-02, US-04 | FR-EVT-001 |
| `src/Event/ChatMessageSavedEvent.php` | US-02 | FR-MENU-002, FR-EVT-001 |
| `src/Event/ChatMessageUnsavedEvent.php` | US-02 | FR-MENU-002, FR-EVT-001 |
| `src/Event/ChatConversationMarkedUnreadEvent.php` | US-02 | FR-MENU-002, FR-EVT-001 |
| `src/Event/ChatMessageSentEvent.php` | US-02 | FR-EVT-001 |
| `src/Event/ChatSupportStatusChangedEvent.php` | US-04 | FR-EVT-001 |
| `src/Service/ChatMarkdownRenderer.php` | US-02 | FR-MSG-002, FR-MENU-001 |
| `src/Service/ChatPresenter.php` | US-02, US-07 | FR-MSG-003 |
| `src/Service/ChatService.php` | US-02, US-03, US-04 | FR-MSG-001, FR-CAPW-004 |
| `src/Service/ChatMessageActions.php` | US-02 | FR-MENU-002 |
| `src/Service/ChatReadTimes.php` | US-02 | FR-MENU-002 |
| `src/Service/ChatMessageMenu.php` | US-02 | FR-MENU-002, FR-PORT-003 |
| `src/Service/ChatSupportInbox.php` | US-04 | FR-SUPPORT-001 |

## HTTP

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Controller/ChatApiController.php` | US-02 … US-05, US-10 | FR-API-001, FR-MENU-001 |
| `src/Controller/ChatPageController.php` | US-07 | FR-PAGE-001 |
| `src/Form/ChatPageMessageType.php` | US-07 | FR-PAGE-001 |
| `src/Http/ChatApiException.php` | US-02 | FR-API-002 |
| `src/Http/ChatApiExceptionListener.php` | US-02 | FR-API-002 |
| `src/View/ChatPage.php` | US-07 | FR-PAGE-001, FR-TWIG-002 |

## Realtime, presence & notifications

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Digest/ChatDigestDispatcher.php` | US-06 | FR-DIGEST-001 |
| `src/Digest/ChatDigestScheduler.php` | US-06 | FR-DIGEST-001 |
| `src/Digest/NullChatDigestSender.php` | US-06 | FR-DIGEST-001 |
| `src/Digest/SendChatDigestMessage.php` | US-06 | FR-DIGEST-001 |
| `src/LinkPreview/NullLinkPreviewProvider.php` | US-10 | FR-PREVIEW-001 |
| `src/Push/ChatPushDispatcher.php` | US-06 | FR-PUSH-001 |
| `src/Push/DeliverChatPushMessage.php` | US-06 | FR-PUSH-001 |
| `src/Push/NullChatPushSender.php` | US-06 | FR-PUSH-001 |
| `src/Realtime/ChatNotifier.php` | US-05 | FR-RT-001 |
| `src/Realtime/ChatPresence.php` | US-05 | FR-RT-003 |
| `src/Realtime/ChatPublisher.php` | US-05 | FR-RT-001 |
| `src/Realtime/ChatRecipients.php` | US-05 | FR-RT-001 |
| `src/Realtime/ChatTopics.php` | US-05 | FR-RT-001 |
| `src/Realtime/MercureChatRealtime.php` | US-05 | FR-RT-002 |
| `src/Realtime/NullChatRealtime.php` | US-05 | FR-RT-002 |

## Privacy & retention

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Command/ChatPurgeCommand.php` | US-09 | FR-RET-001 |
| `src/Privacy/ChatPersonalData.php` | US-09 | FR-PRIV-001 |

## Twig, markup & theme

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Form/ChatDockComposerType.php` | US-02, US-08 | FR-TWIG-004 |
| `src/Form/ChatDockEditType.php` | US-02, US-08 | FR-TWIG-004 |
| `src/Form/ChatDockSearchType.php` | US-02, US-08 | FR-TWIG-004 |
| `src/Resources/public/css/nowo-chat.css` | US-08 | FR-THEME-001, FR-THEME-002, FR-THEME-003 |
| `src/Resources/views/_templates.html.twig` | US-08 | FR-TWIG-002, FR-TWIG-003 |
| `src/Resources/views/dock.html.twig` | US-01 | FR-TWIG-002 |
| `src/Resources/views/page.html.twig` | US-07 | FR-TWIG-002, FR-PAGE-001 |
| `src/Resources/views/saved.html.twig` | US-07 | FR-MENU-002 |
| `src/Twig/ChatDockExtension.php` | US-01, US-08 | FR-TWIG-001, FR-TWIG-004 |

## Browser (TypeScript)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Resources/assets/src/api.ts` | US-02 | FR-TS-004 |
| `src/Resources/assets/src/dock.ts` | US-02 … US-05, US-08, US-10 | FR-TS-002, FR-TS-006, FR-TS-007 |
| `src/Resources/assets/src/dom.ts` | US-08 | FR-TS-005 |
| `src/Resources/assets/src/emoji.ts` | US-02 | FR-TS-005 |
| `src/Resources/assets/src/format.ts` | US-02 | FR-TS-005 |
| `src/Resources/assets/src/iife.ts` | US-01 | FR-TS-001, FR-BUILD-001 |
| `src/Resources/assets/src/logger.ts` | US-01 | FR-TS-011 |
| `src/Resources/assets/src/index.ts` | US-01 | FR-TS-001, FR-BUILD-001 |
| `src/Resources/assets/src/page.ts` | US-07 | FR-TS-008 |
| `src/Resources/assets/src/message-info.ts` | US-02 | FR-MENU-002 |
| `src/Resources/assets/src/saved-page.ts` | US-07 | FR-MENU-002 |
| `src/Resources/assets/src/realtime.ts` | US-05 | FR-TS-004 |
| `src/Resources/assets/src/sounds.ts` | US-05 | FR-TS-005 |
| `src/Resources/assets/src/state.ts` | US-05, US-08 | FR-TS-005, FR-TS-007 |
| `src/Resources/assets/src/templates.ts` | US-08 | FR-TS-005 |
| `src/Resources/assets/src/thread.ts` | US-02, US-04, US-05 | FR-TS-003, FR-MENU-001 |
| `src/Resources/assets/src/types.ts` | US-02, US-08 | FR-TS-005, FR-TS-007 |

## Translations

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Resources/translations/NowoChatKitBundle.de.yaml` | US-01 | FR-I18N-001 |
| `src/Resources/translations/NowoChatKitBundle.en.yaml` | US-01 | FR-I18N-001 |
| `src/Resources/translations/NowoChatKitBundle.es.yaml` | US-01 | FR-I18N-001 |
| `src/Resources/translations/NowoChatKitBundle.fr.yaml` | US-01 | FR-I18N-001 |
| `src/Resources/translations/NowoChatKitBundle.it.yaml` | US-01 | FR-I18N-001 |
| `src/Resources/translations/NowoChatKitBundle.nl.yaml` | US-01 | FR-I18N-001 |
| `src/Resources/translations/NowoChatKitBundle.pt.yaml` | US-01 | FR-I18N-001 |

## Automatic replies, avatars & author badges

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/AutoReply/ChatAutoReplier.php` | US-02, US-03 | FR-AUTOREPLY-001 |
| `src/Avatar/AvatarUrlPolicy.php` | US-02, US-08 | FR-AVATAR-001 |
| `src/Avatar/ChatAvatars.php` | US-02, US-08 | FR-AVATAR-001 |
| `src/Avatar/NullChatAvatarUrlResolver.php` | US-08 | FR-AVATAR-001 |
| `src/Contract/ChatAvatarUrlResolverInterface.php` | US-08 | FR-AVATAR-001 |
| `src/Badge/ChatAuthorBadges.php` | US-02, US-08 | FR-BADGE-001 |
| `src/Badge/NoChatAuthorBadges.php` | US-08 | FR-BADGE-001 |
| `src/Contract/ChatAuthorBadgeProviderInterface.php` | US-08 | FR-BADGE-001 |
| `src/Enum/ChatAuthorBadgeVariant.php` | US-08 | FR-BADGE-001 |
| `src/Model/ChatAuthorBadge.php` | US-08 | FR-BADGE-001 |
| `src/Model/ChatAuthorRef.php` | US-08 | FR-BADGE-001 |

## Links (pinned links and links panel)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Link/ChatLinkUrls.php` | US-10 | FR-LINK-001 |
| `src/Link/ChatLinks.php` | US-10 | FR-LINK-001 |
| `src/Model/ChatLinkProvider.php` | US-10 | FR-LINK-001 |
| `src/Model/ChatLinkView.php` | US-10 | FR-LINK-001, FR-EVT-002 |
| `src/Entity/ChatConversationLink.php` | US-10 | FR-LINK-002 |
| `src/Entity/ChatMessageLink.php` | US-10 | FR-LINK-002 |
| `src/Repository/ChatConversationLinkRepository.php` | US-10 | FR-LINK-002 |
| `src/Repository/ChatMessageLinkRepository.php` | US-10 | FR-LINK-002 |
| `src/Controller/ChatLinksController.php` | US-10 | FR-LINK-003 |
| `src/Contract/ChatLinkPolicyInterface.php` | US-10 | FR-LINK-003 |
| `src/Command/ChatLinksBackfillCommand.php` | US-10 | FR-LINK-004 |
| `src/Event/ChatLinkAddedEvent.php` | US-10 | FR-EVT-002 |
| `src/Event/ChatLinkUpdatedEvent.php` | US-10 | FR-EVT-002 |
| `src/Event/ChatLinkRemovedEvent.php` | US-10 | FR-EVT-002 |

## Mentions, references & quick replies

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Service/ChatMentions.php` | US-02, US-03 | FR-MENTION-001 |
| `src/Entity/ChatMessageMention.php` | US-02, US-03 | FR-MENTION-001 |
| `src/Repository/ChatMessageMentionRepository.php` | US-02, US-03 | FR-MENTION-001 |
| `src/Event/ChatMentionEvent.php` | US-02, US-03 | FR-MENTION-001, FR-EVT-002 |
| `src/Event/ChatMentionsErasedEvent.php` | US-09 | FR-MENTION-001, FR-EVT-002 |
| `src/Privacy/ChatMentionErasure.php` | US-09 | FR-MENTION-001 |
| `src/Contract/ChatChannelMentionPolicyInterface.php` | US-03 | FR-MENTION-001, FR-CHANNEL-001 |
| `src/Service/ChatReferences.php` | US-10 | FR-REF-001 |
| `src/Contract/ChatReferenceProviderInterface.php` | US-10 | FR-REF-001 |
| `src/Model/ChatReference.php` | US-10 | FR-REF-001 |
| `src/Model/ChatReferenceScope.php` | US-10 | FR-REF-001 |
| `src/Entity/ChatQuickReply.php` | US-02 | FR-QUICKREPLY-001 |
| `src/Repository/ChatQuickReplyRepository.php` | US-02 | FR-QUICKREPLY-001 |

## Channels, sidebar & preferences

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Contract/ChatChannelWritePolicyInterface.php` | US-03 | FR-CHANNEL-001 |
| `src/Contract/ChatPinPolicyInterface.php` | US-03 | FR-CHANNEL-001 |
| `src/Event/ChatChannelOpeningEvent.php` | US-03 | FR-CHANNEL-001, FR-EVT-002 |
| `src/Service/ChatChannelDeniedException.php` | US-03 | FR-CHANNEL-001 |
| `src/Model/ChatChannelKey.php` | US-03 | FR-CHANNEL-002 |
| `src/Doctrine/ChannelKeyCollationListener.php` | US-03 | FR-CHANNEL-002 |
| `src/Sidebar/ChatSidebar.php` | US-08 | FR-SIDEBAR-001 |
| `src/Controller/ChatSidebarController.php` | US-08 | FR-SIDEBAR-001 |
| `src/Contract/ChatSidebarSectionProviderInterface.php` | US-08 | FR-SIDEBAR-001 |
| `src/Model/ChatSidebarAction.php` | US-08 | FR-SIDEBAR-001 |
| `src/Model/ChatSidebarItem.php` | US-08 | FR-SIDEBAR-001 |
| `src/Model/ChatSidebarSection.php` | US-08 | FR-SIDEBAR-001 |
| `src/Form/ChatPreferencesType.php` | US-08 | FR-PREFS-001 |
| `src/Form/ChatDockStatusType.php` | US-08 | FR-PREFS-001, FR-TWIG-004 |

## Support tickets

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Support/ChatSupportTickets.php` | US-04 | FR-SUPPORT-002 |
| `src/Support/ChatSupportPolicy.php` | US-04 | FR-SUPPORT-002 |
| `src/Support/ChatSupportTopics.php` | US-04 | FR-SUPPORT-002 |
| `src/Support/ConfiguredSupportTopicProvider.php` | US-04 | FR-SUPPORT-002 |
| `src/Contract/ChatSupportTopicProviderInterface.php` | US-04 | FR-SUPPORT-002 |
| `src/Model/ChatSupportTopic.php` | US-04 | FR-SUPPORT-002 |
| `src/Support/ChatTicketNumbers.php` | US-04 | FR-SUPPORT-003 |
| `src/Entity/ChatTicketCounter.php` | US-04 | FR-SUPPORT-003 |
| `src/Event/SupportTicketCreatedEvent.php` | US-04 | FR-EVT-002 |
| `src/Event/SupportTicketAssignedEvent.php` | US-04 | FR-EVT-002 |
| `src/Event/SupportTicketReopenedEvent.php` | US-04 | FR-EVT-002 |
| `src/Event/SupportTicketStatusChangedEvent.php` | US-04 | FR-EVT-002 |

## Application ports (framework-free twins, messaging by id)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Contract/ChatServiceInterface.php` | US-02 | FR-PORT-001 |
| `src/Security/SecurityChatUserResolver.php` | US-01 | FR-PORT-001 |
| `src/Contract/ChatChannelSourceInterface.php` | US-03 | FR-PORT-002 |
| `src/Contract/ChatParticipantResolverInterface.php` | US-01 | FR-PORT-002 |
| `src/Contract/ChatRealtimeTransportInterface.php` | US-05 | FR-PORT-002 |
| `src/Port/Ports.php` | US-01 | FR-PORT-002 |
| `src/Port/ChatChannelSourceGate.php` | US-03 | FR-PORT-002 |
| `src/Port/ChatParticipantResolverGate.php` | US-01 | FR-PORT-002 |
| `src/Port/ChatRealtimeTransportGate.php` | US-05 | FR-PORT-002 |
| `src/Port/ChatRequestContexts.php` | US-01 | FR-PORT-002 |
| `src/Model/ChatRequestContext.php` | US-01 | FR-PORT-002 |
| `src/Model/ChatSecurityUser.php` | US-01 | FR-PORT-002 |
| `src/DependencyInjection/Compiler/ChatKitPortsPass.php` | US-01 | FR-PORT-002 |
| `src/Contract/ChatMessagingInterface.php` | US-02 | FR-PORT-003 |
| `src/Contract/ChatMessageActionsInterface.php` | US-02 | FR-MENU-002, FR-PORT-003 |
| `src/Service/ChatMessaging.php` | US-02 | FR-PORT-003 |
| `src/Service/ChatNotFoundException.php` | US-02 | FR-PORT-003 |
| `src/Model/ChatConversationView.php` | US-02 | FR-PORT-003, FR-EVT-002 |
| `src/Model/ChatMessageView.php` | US-02 | FR-PORT-003, FR-EVT-002 |
| `src/Model/ChatParticipantView.php` | US-02 | FR-PORT-003 |

## User reference modes (relation, id, string)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Doctrine/ChatUserReferences.php` | US-01 | FR-USERREF-001 |
| `src/Doctrine/UserReferenceListener.php` | US-01 | FR-USERREF-001 |
| `src/Doctrine/UnresolvedChatUser.php` | US-01 | FR-USERREF-001 |
| `src/Model/ChatUserReferenceInterface.php` | US-01 | FR-USERREF-001 |
| `src/Contract/ChatUserReferenceDirectoryInterface.php` | US-01 | FR-USERREF-001 |
| `src/Model/ChatUserReference.php` | US-01 | FR-USERREF-002 |
| `src/Doctrine/StringReferenceSchemaGuard.php` | US-01 | FR-USERREF-002 |
| `src/Doctrine/ChatUserLookAlikeException.php` | US-01 | FR-USERREF-002 |
| `src/Model/ErasedChatUser.php` | US-09 | FR-USERREF-003 |
| `src/Model/ErasedChatUserReference.php` | US-09 | FR-USERREF-003 |

## Private entity manager, savepoints & write concurrency

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/DependencyInjection/Compiler/PrivateEntityManagerPass.php` | US-01 | FR-PEM-001 |
| `src/DependencyInjection/Compiler/PrivateEntityManagerReferencesPass.php` | US-01 | FR-PEM-001 |
| `src/Doctrine/ChatKitEntityManager.php` | US-01 | FR-PEM-001 |
| `src/Doctrine/ChatKitManagerRegistry.php` | US-01 | FR-PEM-001 |
| `src/Doctrine/PrivateManagerRepositoryFactory.php` | US-01 | FR-PEM-001 |
| `src/Doctrine/PrivateEntityManagerMiddleware.php` | US-01 | FR-PEM-002 |
| `src/Doctrine/PrivateEntityManagerDriver.php` | US-01 | FR-PEM-002 |
| `src/Doctrine/PrivateEntityManagerConnection.php` | US-01 | FR-PEM-002 |
| `src/Doctrine/ChatKitSavepoint.php` | US-01 | FR-PEM-003 |
| `src/Doctrine/ChatKitRows.php` | US-02, US-03 | FR-CONC-001 |
| `src/Doctrine/ChatKitRowLock.php` | US-04 | FR-CONC-001 |
| `src/Transaction/ChatKitTransactionRunner.php` | US-02 | FR-CONC-002 |
| `src/Transaction/ChatKitWrites.php` | US-02 | FR-CONC-002 |
| `src/Worker/ChatRequestBoundaryListener.php` | US-01 | FR-WORKER-001 |

## Retention policy

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Contract/RetentionPolicyProviderInterface.php` | US-09 | FR-RET-002 |
| `src/Support/NullRetentionPolicyProvider.php` | US-09 | FR-RET-002 |
| `src/Support/ChatRetention.php` | US-09 | FR-RET-002 |
| `src/Support/ChatEmojiCatalog.php` | US-02 | FR-MENU-002 |
| `src/Support/InvalidRetentionConfigurationException.php` | US-09 | FR-RET-002 |
| `src/Support/RetentionUnavailableException.php` | US-09 | FR-RET-002 |
| `src/RuntimeSetting/RuntimeSettingRetentionPolicyProvider.php` | US-09 | FR-RET-002 |
| `src/DependencyInjection/Compiler/RuntimeRetentionPass.php` | US-09 | FR-RET-002 |

## Browser (TypeScript) — feature modules

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Resources/assets/src/avatar.ts` | US-08 | FR-AVATAR-001, FR-TS-009 |
| `src/Resources/assets/src/badges.ts` | US-08 | FR-BADGE-001, FR-TS-009 |
| `src/Resources/assets/src/composer-tools.ts` | US-02 | FR-QUICKREPLY-001, FR-TS-009 |
| `src/Resources/assets/src/links.ts` | US-10 | FR-LINK-005 |
| `src/Resources/assets/src/mention.ts` | US-02, US-03 | FR-MENTION-001, FR-TS-009 |
| `src/Resources/assets/src/reference.ts` | US-10 | FR-REF-001, FR-TS-009 |
| `src/Resources/assets/src/sidebar.ts` | US-08 | FR-SIDEBAR-001, FR-TS-009 |
| `src/Resources/assets/src/status.ts` | US-08 | FR-PREFS-001, FR-TS-009 |
| `src/Resources/assets/src/support.ts` | US-04 | FR-SUPPORT-002, FR-TS-009 |
| `src/Resources/assets/src/prefs.ts` | US-08 | FR-PREFS-001, FR-TS-009 |
| `src/Resources/assets/src/public.ts` | US-08 | FR-PREFS-001, FR-TS-009 |
| `src/Resources/assets/src/motion.ts` | US-08 | FR-TS-010 |
| `src/Resources/assets/src/overlay.ts` | US-08 | FR-TS-010 |
| `src/Resources/assets/src/message-menu.ts` | US-02, US-07 | FR-MENU-001, FR-TS-009 |
| `src/Resources/views/_author_badges.html.twig` | US-08 | FR-BADGE-001, FR-TWIG-002 |

## Message search (1.37)

Spec: [`../002-message-search/spec.md`](../002-message-search/spec.md).

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Search/ChatMessageSearch.php` | 002 US-01, US-02, US-03 | FR-001, FR-003, FR-004, FR-005, FR-007, FR-010 |
| `src/Search/ChatMessageSearchSql.php` | 002 US-01, US-02 | FR-002, FR-003, FR-004 |
| `src/Search/ChatMessageSearchQuery.php` | 002 US-04 | FR-006 |
| `src/Search/ChatSearchQueryException.php` | 002 US-01 | FR-006 |
| `src/Search/ChatMessageSearchHit.php` | 002 US-01 | FR-008 |
| `src/Search/ChatMessageSearchPage.php` | 002 US-01 | FR-007 |
| `src/Search/ChatSearchScope.php` | 002 US-02 | FR-003 |
| `src/Search/ChatSearchText.php` | 002 US-01, US-03 | FR-005, FR-006, FR-008 |
| `src/Search/ChatSearchIndex.php` | 002 US-06 | FR-002 |
| `src/Search/ChatSearchSchemaListener.php` | 002 US-06 | FR-002 |
| `src/Command/ChatSearchIndexCommand.php` | 002 US-06 | FR-002 |
| `src/Command/ChatSearchBackfillCommand.php` | 002 US-06 | FR-012 |
| `src/Controller/ChatSearchController.php` | 002 US-01, US-04 | FR-001, FR-006, FR-007, FR-008 |
| `src/Form/ChatMessageSearchType.php` | 002 US-04 | FR-001 |
| `src/Resources/views/search.html.twig` | 002 US-01 | FR-001, FR-008 |
| `src/SearchKit/ChatMessageSearchProvider.php` | 002 US-05 | FR-009 |
| `src/DependencyInjection/Compiler/SearchKitRecentsPass.php` | 002 US-05 | FR-009 |

## Sources added 1.34–2.2 (sweep 2026-11-22)

The 54 files below were added by releases 1.34–2.2 without an inventory row. The second column is the class docblock summary; the requirement ids are defined in the matching sections of `spec.md` (new: FR-QUERY-001, FR-FWD-001, FR-IDEM-001, FR-THREAD-001, FR-HIST-001, FR-SEARCHKIT-001, FR-ARCH-002, FR-PRIV-002, FR-MENU-004).

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Contract/ChatAccessInterface.php` | 2.2 (DDD-host checklist B1/B8, REQ-ARCH-001): whether a user may view, post in, pin in or manage the links of a conversation, and view or handle a support ticke | FR-ARCH-002 |
| `src/Contract/ChatForwardPolicyInterface.php` | 1.36: the application's veto on forwards (`message_menu.forward`), asked once per target after ChatKit's own checks (VIEW on the source, SEND on the target) and | FR-FWD-001 |
| `src/Contract/ChatHistoryPolicyInterface.php` | 1.36: who else may read the previous texts of an edited message (`message_menu.edit_history`) — e.g. | FR-HIST-001 |
| `src/Contract/ChatMentionInboxInterface.php` | 2.0: "messages that mention me" for a host page (a dashboard Mentions list), read and marked read through ChatKit's own (private) entity manager. | FR-QUERY-001 |
| `src/Contract/ChatQueryInterface.php` | 2.2 (DDD-host checklist B7, REQ-ARCH-001): what a host lists and counts in the chat, as read models — so it neither injects ChatKit's repositories nor writes DQ | FR-QUERY-001 |
| `src/Contract/ChatSupportInboxInterface.php` | 2.2 (DDD-host checklist B1/B7): the support agents' inbox by ids — list, count, assign and change the status of support tickets without injecting the concrete S | FR-QUERY-001 |
| `src/DependencyInjection/Compiler/RemovedPortsPass.php` | 2.0 (REQ-ARCH-001 rule 3, audit lesson XR-WF-M1): fails the container build on every service that still uses one of the port interfaces deprecated in 1.27 and r | FR-ARCH-002 |
| `src/Doctrine/ChatKitManagedRows.php` | 2.0: keeps ChatKit's private entity manager in step with its own DQL bulk writes. | FR-PRIV-002 |
| `src/Doctrine/ChatReadTimesOptOutListener.php` | 1.35 (audit TK-2): turning "Share read times" off deletes the user's stored read times in the same flush (and so the same transaction), whatever wrote the setti | FR-PRIV-002 |
| `src/Entity/ChatIdempotencyKey.php` | 1.36 (REQ-RUNTIME-003 rule 7): an `Idempotency-Key` a user sent with a write (forward, thread reply, send), the hash of that request and what it created, writte | FR-IDEM-001 |
| `src/Entity/ChatMessageRevision.php` | 1.36: a previous text of an edited message (`message_menu.edit_history`): the text it had before the edit and when it was replaced. | FR-HIST-001 |
| `src/Entity/ChatThreadRead.php` | 1.36: a user's place in a thread (`message_menu.threads`): the newest reply they read, and whether they follow it. | FR-THREAD-001 |
| `src/Event/ChatConversationDeletedEvent.php` | 2.0: a conversation was deleted for good by a host call (ChatMessagingInterface::deleteConversation() or purgeChannel()), with its messages and every row that h | FR-PRIV-002 |
| `src/Event/ChatMessageEditedEvent.php` | 1.36: a message was edited, dispatched after the commit. | FR-HIST-001 |
| `src/Event/ChatMessageForwardedEvent.php` | 1.36: a message was forwarded to one conversation, dispatched after the commit (once per target). | FR-FWD-001 |
| `src/Event/ChatMessageForwardingEvent.php` | 1.36: a message is about to be forwarded to one target, dispatched once per target before anything is written. | FR-FWD-001 |
| `src/Event/ChatThreadReplyEvent.php` | 1.36: a reply was posted in a thread, dispatched after the commit (besides ChatMessageSentEvent). | FR-THREAD-001 |
| `src/Event/EventRefs.php` | 2.0: how the events turn a user into the scalar the host stores (internal). | FR-ARCH-002 |
| `src/Forward/AllowAllChatForwardPolicy.php` | 1.36: the default `ChatForwardPolicyInterface`: ChatKit's own checks decide. | FR-FWD-001 |
| `src/History/NoChatHistoryReaders.php` | 1.36: the default `ChatHistoryPolicyInterface`: only the author and moderators read previous texts. | FR-HIST-001 |
| `src/Http/ChatConflictResponseFormatter.php` | 1.34: shapes the lock-conflict answer of nowo-tech/transaction-doctrine's responder for ChatKit's own JSON API routes. | FR-IDEM-001 |
| `src/Model/ChatConversationListItem.php` | 2.2: one row of a user's conversation list (ChatQueryInterface::conversationsFor()): the conversation's view plus what is the user's own about it. | FR-QUERY-001 |
| `src/Model/ChatForwardRequest.php` | 1.36 (REQ-ARCH-001 rule 3): one target of a forward as ChatForwardPolicyInterface sees it — public ids and keys, never an entity. | FR-FWD-001 |
| `src/Model/ChatHistoryRequest.php` | 1.36 (REQ-ARCH-001 rule 3): a request to read the previous texts of a message as ChatHistoryPolicyInterface sees it — public ids and keys, never an entity. | FR-HIST-001 |
| `src/Model/ChatMentionView.php` | 2.0: read-only snapshot of one @mention of a user, for a host "Mentions" page (ChatMentionInboxInterface): scalars, public ids and the message view, no Doctrine | FR-QUERY-001 |
| `src/Model/ChatSupportTicketItem.php` | 2.2: one row of the support inbox (ChatSupportInboxInterface::tickets()): the support thread's view plus what the agent sees about it. | FR-QUERY-001 |
| `src/Port/ChatChannelPort.php` | 2.0: the channel provider as the bundle asks it inside (the 1.x `ChatChannelPort`, removed in 2.0). | FR-ARCH-002 |
| `src/Port/ChatCurrentUserPort.php` | 2.0: the current-user resolver as the bundle asks it inside (the 1.x `CurrentChatUserResolverInterface`, removed in 2.0). | FR-ARCH-002 |
| `src/Port/ChatRealtimePort.php` | 2.0: the realtime transport as the bundle asks it inside (the 1.x `ChatRealtimePort`, removed in 2.0). | FR-ARCH-002 |
| `src/Query/ChatQuery.php` | 2.2: default ChatQueryInterface (aliased to it). | FR-QUERY-001 |
| `src/Repository/ChatIdempotencyKeyRepository.php` | 1.36 (REQ-RUNTIME-003 rule 7): the `Idempotency-Key`s of forwards, thread replies and sends. | FR-IDEM-001 |
| `src/Repository/ChatMessageRevisionRepository.php` | 1.36: the previous texts of edited messages (`message_menu.edit_history`). | FR-HIST-001 |
| `src/Repository/ChatThreadReadRepository.php` | 1.36: who follows a thread and how far they read it. | FR-THREAD-001 |
| `src/Resources/assets/src/forward-dialog.ts` | Forward dialog of the message menu (target picker, `message_menu.forward`, 1.36) | FR-FWD-001 |
| `src/Resources/assets/src/search-dialog.ts` | Search dialog of the dock (message search and SearchKit groups, 1.37–1.38) | FR-SEARCHKIT-001 |
| `src/Resources/assets/src/thread-panel.ts` | Thread panel of the dock (one-level threads, `message_menu.threads`, 1.36) | FR-THREAD-001 |
| `src/Resources/views/_search_results.html.twig` | Server-rendered result rows shared by the search page and the dialog (1.37–1.38) | FR-SEARCHKIT-001 |
| `src/SearchKit/ChatConversationSearchDefinition.php` | 1.38: the SearchKit "Conversations" group (`chat_channels`): the conversations the viewer can open on ChatKit's own pages, found by their name — a direct conver | FR-SEARCHKIT-001 |
| `src/SearchKit/ChatConversationSearchProvider.php` | 1.38: the "Conversations" group (`chat_channels`) of the SearchKit palette and results page, registered only with `search_kit.enabled`, `search_kit.channels.ena | FR-SEARCHKIT-001 |
| `src/SearchKit/ChatMessageSearchDefinition.php` | 1.38: the SearchKit "Messages" group (1.37) on SearchKit's provider base (nowo-tech/search-kit-bundle ^1.10): the hooks of `EntitySearchDefinition`, built  | FR-SEARCHKIT-001 |
| `src/SearchKit/ChatSearchKitViewer.php` | 1.38: the viewer of a SearchKit search, for both chat groups (ChatMessageSearchDefinition and ChatConversationSearchDefinition): the chat participant of the sig | FR-SEARCHKIT-001 |
| `src/Security/ChatActorResolver.php` | 2.2 (DDD-host checklist B7/B8): turns the user a host query port receives — a ChatUserInterface, or the user's public id (ChatUserInterface::getChatPublicId())  | FR-ARCH-002 |
| `src/Security/ChatUuidAccess.php` | 2.2: default ChatAccessInterface (aliased to it): loads the conversation by its public uuid through ChatKit's own entity manager, compared in SQL and again byte | FR-ARCH-002 |
| `src/Service/ChatConversationPurger.php` | 2.0: deletes a whole conversation through ChatKit's own (private) entity manager, for ChatMessagingInterface::deleteConversation() and purgeChannel(). | FR-PRIV-002 |
| `src/Service/ChatDraft.php` | 1.36: one message ChatService::post() is to write — in the main timeline, as a thread reply, or as a forward. | FR-MENU-004 |
| `src/Service/ChatEditHistory.php` | 1.36 (the host application, D-20261118-02): edit history (`message_menu.edit_history`). | FR-HIST-001 |
| `src/Service/ChatForwardRefused.php` | 1.36: a forward was refused for one of its targets (no SEND there, a ticket for a non-agent, a person one may not write to, the application's veto). | FR-FWD-001 |
| `src/Service/ChatForwarder.php` | 1.36 (the host application, D-20261118-02): "Forward" (`message_menu.forward`) — copies a text message to up to `max_targets` conversations (or new direct conversations), all | FR-FWD-001 |
| `src/Service/ChatIdempotency.php` | 1.36 (REQ-RUNTIME-003 rule 7): `Idempotency-Key` for writes a client may send again after a lost answer (forward, thread reply; optional on send). | FR-IDEM-001 |
| `src/Service/ChatIdempotencyConflict.php` | 1.36: a write unit of work was refused by its `Idempotency-Key` claim (another request used the key first). | FR-IDEM-001 |
| `src/Service/ChatMentionInbox.php` | 2.0: default ChatMentionInboxInterface (aliased to it): the mention repository's queries answered as views, and the mark-read writes by user key on ChatKit's ru | FR-QUERY-001 |
| `src/Service/ChatMenuOptions.php` | 1.36: which of the message menu's data items are offered — forward, threads, edit history — and their limits (`message_menu.forward`, `message_menu.threads`, `m | FR-MENU-004 |
| `src/Service/ChatSupportDesk.php` | 2.2: default ChatSupportInboxInterface (aliased to it): the agent is resolved (ChatActorResolver) and must be a reachable support agent; the threads come from C | FR-QUERY-001 |
| `src/Service/ChatThreads.php` | 1.36 (the host application, D-20261118-02): one-level threads (`message_menu.threads`). | FR-THREAD-001 |

## Client API v1 (2.4)

| File | Role | Spec |
| --- | --- | --- |
| `src/ClientApi/ChatClientApiController.php` | 2.4: the client API v1 routes (`<prefix>/chat/v1`): me, conversations, conversation, messages, message, read, realtime; 2.5: send, thread reply, reactions, edit / delete own | FR-CAPI-001, FR-CAPW-001 |
| `src/ClientApi/ChatClientApiGuard.php` | 2.4: stateless checks of every client API request (budgets, Bearer via the host resolver, reachability, scope, context); 2.5: write scope and budgets, write event | FR-CAPI-001, FR-CAPW-002 |
| `src/ClientApi/ChatClientApiRouteLoader.php` | 2.4: routing type `nowo_chat_kit_client_api` (no route while the API is off) | FR-CAPI-001 |
| `src/ClientApi/ChatClientCall.php` | 2.4: principal + context of one request (request attribute only) | FR-CAPI-001 |
| `src/ClientApi/ChatClientCursor.php` | 2.4: opaque keyset cursor of the conversation list | FR-CAPI-001 |
| `src/ClientApi/ChatMessageTokens.php` | 2.4: message bodies as structured tokens, references resolved per reader (Q-BD-16, R2) | FR-CAPI-001 |
| `src/Contract/ChatClientPrincipalResolverInterface.php` | 2.4: host port resolving a Bearer token to a principal | FR-CAPI-001 |
| `src/Contract/ChatClientContextPolicyInterface.php` | 2.4: host port for the tenant named per request | FR-CAPI-001 |
| `src/Event/ChatClientApiDeniedEvent.php` | 2.4: a refused client API request (ids and codes only) | FR-CAPI-001 |
| `src/Contract/ChatClientTokenRevokerInterface.php` | 2.4.1: optional host port revoking the presented token on `POST logout` | FR-CAPI-012 |
| `src/Event/ChatClientLoggedOutEvent.php` | 2.4.1: a client signed out (token id, user public id, `revoked`; never the token) | FR-CAPI-012 |
| `src/Event/ChatClientApiWriteEvent.php` | 2.5: a client wrote through the client API (action, token id, conversation / message uuids, `replayed`; never the text or the token) | FR-CAPW-009 |
| `src/Model/ChatClientPrincipal.php` | 2.4: the caller of the client API | FR-CAPI-001 |
| `src/Model/ChatClientRequest.php` | 2.4: a client API request as the host ports see it | FR-CAPI-001 |
| `src/Model/ChatClientContext.php` | 2.4: a tenant a person may use | FR-CAPI-001 |
| `src/Model/ChatClientConversationRef.php` | 2.4: what the context policy learns about a conversation | FR-CAPI-001 |

## Typed cards and host slots (2.6)

| File | Role | Spec |
| --- | --- | --- |
| `src/Card/ChatCards.php` | 2.6: card, composer action and menu slot providers: isolation (deny on failure), unique keys, batched renders | FR-CARD-001, FR-SLOT-001, FR-SLOT-002 |
| `src/Contract/ChatCardProviderInterface.php` | 2.6: host port of a typed card type (`canShare()`, `render()`, `isSecret()`) | FR-CARD-001 |
| `src/Contract/ChatComposerActionProviderInterface.php` | 2.6: host port of composer actions | FR-SLOT-001 |
| `src/Contract/ChatMessageMenuSlotProviderInterface.php` | 2.6: host port of message menu slots | FR-SLOT-002 |
| `src/Enum/ChatCardState.php` | 2.6: Open or Locked | FR-CARD-003 |
| `src/Enum/ChatCardActionKind.php` | 2.6: open, request_access, host | FR-CARD-003 |
| `src/Enum/ChatMenuSlotTarget.php` | 2.6: message, selection, card | FR-SLOT-002 |
| `src/Event/ChatCardSharedEvent.php` | 2.6: a card was shared (ids only), after the commit | FR-CARD-006 |
| `src/Model/ChatCard.php` | 2.6: a card as one reader sees it (plain text, ≤ 4 facts, ≤ 3 actions) | FR-CARD-003 |
| `src/Model/ChatCardAction.php` | 2.6: a card action (same-origin path, optional dialog) | FR-CARD-003 |
| `src/Model/ChatCardFact.php` | 2.6: a card fact (plain text) | FR-CARD-003 |
| `src/Model/ChatCardScope.php` | 2.6: who asks, where (scalars: person, conversation, context, API flag) | FR-CARD-001 |
| `src/Model/ChatCardText.php` | 2.6: shared text, key and path rules of the card and slot value objects | FR-CARD-003 |
| `src/Model/ChatComposerAction.php` | 2.6: a composer action (key, label, icon, dialog path, slash alias) | FR-SLOT-001 |
| `src/Model/ChatComposerScope.php` | 2.6: the scope of composer actions and menu slots (scalars) | FR-SLOT-001, FR-SLOT-002 |
| `src/Model/ChatMenuSlot.php` | 2.6: a message menu slot (target, card types, own only, dialog path) | FR-SLOT-002 |
| `src/Resources/assets/src/slots.ts` | 2.6: dock side of cards and slots: card tray, insert-card, slot dialog, selection payload, before-send | FR-SLOT-001..003 |

## Typed card updates (2.8)

| File | Role | Spec |
| --- | --- | --- |
| `src/Contract/ChatCardUpdatesInterface.php` | 2.8: BC-promised host port: a typed card changed, open clients render it again (`changed(type, id, conversationUuid)`) | FR-CARDUP-001..004 |
| `src/Card/ChatCardUpdates.php` | 2.8: default implementation: bounded holder query in one conversation, exact token outside code, `message_updated` with reactions, never throws on database or hub failure | FR-CARDUP-001..004 |

## Attachments and the secret hand-off (2.7)

| File | Role | Spec |
| --- | --- | --- |
| `src/Attachment/ChatAttachments.php` | 2.7: the default `ChatAttachmentsInterface`: upload (bytes before any lock), send with files under the conversation lock, remove, block, signed URLs, visibility | FR-ATT-001..005 |
| `src/Attachment/ChatAttachmentScan.php` | 2.7: the mandatory scan: CAS claim, bounded stream to the host scanner, CAS verdict, backoff, fail-closed | FR-ATT-002 |
| `src/Attachment/ChatAttachmentObjects.php` | 2.7: removes the StorageKit objects of deleted and blocked files after the commit (handler of `RemoveChatAttachmentObjects`) | FR-ATT-006 |
| `src/Attachment/ChatAttachmentCleanup.php` | 2.7: files go with their message (in the caller's unit), GDPR export of uploads, after-commit removal queue | FR-ATT-006, FR-ATT-007 |
| `src/Attachment/ChatAttachmentDownloads.php` | 2.7: one signed download: signature, live access, clean state, budget; StorageKit range delivery (60 s) | FR-ATT-004 |
| `src/Attachment/ChatAttachmentFileContext.php` | 2.7: StorageKit context `chat`: `readable()` = [], write access and the host's bucket scope | FR-ATT-001 |
| `src/Attachment/ChatAttachmentOptions.php` | 2.7: the `attachments` options (limits, scan, download) and the effective size limit | FR-ATT-008 |
| `src/Attachment/ChatAttachmentRefused.php` | 2.7: a refusal with a stable code and its HTTP status | FR-ATT-001, FR-ATT-003 |
| `src/Attachment/ChatAttachmentSigner.php` | 2.7: HMAC-SHA256 URL signatures (HKDF key from `kernel.secret`) | FR-ATT-004 |
| `src/Attachment/ChatAttachmentTypes.php` | 2.7: name sanitizer, sniffing (magic and extension must agree) and the allow-list groups | FR-ATT-001 |
| `src/Attachment/ChatAttachmentViews.php` | 2.7: the clean files of a page of messages in one query | FR-ATT-005 |
| `src/Attachment/ChatAttachmentsSweepCommand.php` | 2.7: `nowo:chat:attachments:sweep`: re-queue, fail exhausted, purge stale drafts, remove objects, alert | FR-ATT-002, FR-ATT-006 |
| `src/Attachment/Message/ScanChatAttachment.php` | 2.7: Messenger message of one scan (id only) | FR-ATT-002 |
| `src/Attachment/Message/RemoveChatAttachmentObjects.php` | 2.7: Messenger message of an object removal (ids only) | FR-ATT-006 |
| `src/Contract/ChatAttachmentScannerInterface.php` | 2.7: host port of the mandatory scanner | FR-ATT-002 |
| `src/Contract/ChatAttachmentPolicyInterface.php` | 2.7: host port "may attach here" (FR-010; deny unless it allows, upload and send) | FR-ATT-011 |
| `src/Contract/ChatAttachmentScopeResolverInterface.php` | 2.7: host port of the bucket scope and owner of a conversation (QB-259-3) | FR-ATT-001 |
| `src/Contract/ChatAttachmentsInterface.php` | 2.7: attachments by public uuid for DDD hosts | FR-ATT-001..005 |
| `src/Controller/ChatAttachmentController.php` | 2.7: dock routes: upload, drafts, one file with a signed URL, remove (404 while off) | FR-ATT-001, FR-ATT-005 |
| `src/Controller/ChatFileController.php` | 2.7: `GET <prefix>/files/{uuid}/{variant}`: the signed web download | FR-ATT-004 |
| `src/Entity/ChatAttachment.php` | 2.7: the `nowo_chat_attachment` row (schema and the savepoint insert) | FR-ATT-001 |
| `src/Enum/ChatAttachmentKind.php` | 2.7: what a file is | FR-ATT-001 |
| `src/Enum/ChatAttachmentState.php` | 2.7: uploaded, scanning, clean, blocked, failed, deleted | FR-ATT-002 |
| `src/Enum/ChatScanOutcome.php` | 2.7: the scanner's answer (no fail-open value) | FR-ATT-002 |
| `src/Event/ChatAttachmentUploadedEvent.php` | 2.7: a draft was stored (ids only) | FR-ATT-009 |
| `src/Event/ChatAttachmentScannedEvent.php` | 2.7: a scan ended | FR-ATT-009 |
| `src/Event/ChatAttachmentBlockedEvent.php` | 2.7: a file was blocked (scan or host) | FR-ATT-009 |
| `src/Event/ChatAttachmentRemovedEvent.php` | 2.7: a person removed a file | FR-ATT-009 |
| `src/Event/ChatAttachmentDownloadedEvent.php` | 2.7: a download (`audit_downloads`) | FR-ATT-009 |
| `src/Event/ChatAttachmentScanOverdueEvent.php` | 2.7: the 5-minute scan alert hook (QB-259-2) | FR-ATT-002 |
| `src/Model/ChatAttachmentUrl.php` | 2.7: a signed URL and its expiry | FR-ATT-004 |
| `src/Model/ChatAttachmentView.php` | 2.7: a file view (JSON shape shared by dock and API) | FR-ATT-005 |
| `src/Model/ChatFileStream.php` | 2.7: bounded, non-copyable stream handed to the scanner | FR-ATT-002 |
| `src/Model/ChatScanSubject.php` | 2.7: one file for the scanner (never its name) | FR-ATT-002 |
| `src/Model/ChatScanVerdict.php` | 2.7: the scanner's verdict (engine, signature clipped) | FR-ATT-002 |
| `src/Model/ChatStorageTarget.php` | 2.7: bucket scope and owner of a conversation | FR-ATT-001 |
| `src/Repository/ChatAttachmentRepository.php` | 2.7: every attachment read and CAS write (DBAL, savepoints) | FR-ATT-002, FR-ATT-003 |
| `src/Resources/assets/src/attachments.ts` | 2.7: dock tray (upload, states, send when ready), file cards, signed downloads | FR-ATT-005 |
| `src/Resources/assets/src/secret-handoff.ts` | 2.7: "Send as a secret": probe, hand-off event, inline warning (D-20261126-11) | FR-HANDOFF-001 |

## Client API module gate and on-demand dialog (2.9, 2.10)

| File | Role | Spec |
| --- | --- | --- |
| `src/ClientApi/ChatModuleForbiddenException.php` | 2.9: thrown by the host's `ChatClientPrincipalResolverInterface::resolve()` for a valid token whose person lost chat access; `ChatClientApiGuard` answers `403 module_forbidden` (no oracle for unknown tokens) and still accepts logout | FR-CAPI-001 (003-client-api-v1) |
| `src/Resources/views/_search_dialog.html.twig` | 2.10: the conversation search modal markup, answered by `GET /chat/search/dialog` when the modal opens (same gates as the results, no CSRF: read only) | FR-001, FR-008 (002-message-search) |

## Notification previews, desktop heartbeat, request ids (2.11)

| File | Role | Spec |
| --- | --- | --- |
| `src/ClientApi/ChatClientNotificationsController.php` | 2.11: `GET notifications/preview/{messageUuid}` and `POST presence/desktop` of the client API v1 | FR-CAPI-001 |
| `src/ClientApi/ChatClientVisibility.php` | 2.11: the client API's conversation visibility rule (voter, then context policy), shared by both controllers | FR-CAPI-001 |
| `src/ClientApi/ChatWebContext.php` | 2.24: the web lists narrowed to the host's web context (resolver answer kept on the main request; split by `ChatClientVisibility::inContext()`) | FR-CAPI-001 |
| `src/Contract/ChatWebContextResolverInterface.php` | 2.24: optional host port, the context the person chose in the host's header for the web lists | FR-CAPI-001 |
| `src/ClientApi/ChatClientRequestId.php` | 2.11: `X-Request-Id` on every client API answer, `request_id` in error bodies | FR-CAPI-001 |
| `src/Contract/ChatNotificationPreviewPolicyInterface.php` | 2.11: host port of the preview maximum per conversation | FR-CAPI-001 |
| `src/Contract/ChatNotificationPreviewsInterface.php` | 2.11: preview and read-now check of a message for a viewer | FR-CAPI-001 |
| `src/Contract/ChatDesktopPresenceInterface.php` | 2.11: desktop heartbeat store, per person and context | FR-CAPI-001 |
| `src/Contract/ChatConversationContextInterface.php` | 2.11: optional host port of a conversation's context (Web Push dedupe) | FR-CAPI-001 |
| `src/Enum/ChatPreviewLevel.php` | 2.11: `none` < `sender` < `text`, clamp | FR-CAPI-001 |
| `src/Model/ChatNotificationPreview.php` | 2.11: a preview with only its level's fields (explicit nulls) | FR-CAPI-001 |
| `src/Event/ChatDesktopPresenceEvent.php` | 2.11: a heartbeat (ids only) | FR-CAPI-001 |
| `src/Notification/ChatNotificationPreviews.php` | 2.11: previews (same lookups for every refusal), canRead, grapheme cut | FR-CAPI-001 |
| `src/Notification/NoChatPreviewMaximum.php` | 2.11: default maximum (none) | FR-CAPI-001 |
| `src/Notification/NoChatConversationContext.php` | 2.11: default conversation context (none) | FR-CAPI-001 |
| `src/Realtime/ChatDesktopPresence.php` | 2.11: default heartbeat store in `presence_cache_pool` | FR-CAPI-001 |
| `src/DependencyInjection/Compiler/PresenceCachePoolPass.php` | 2.11: `presence_cache_pool` must be a PSR-6 pool | FR-CAPI-001 |

## Files, previews and link unfurls (2.12)

| File | Role | Spec |
| --- | --- | --- |
| `src/Contract/ChatAttachmentStorageInterface.php` | 2.12: host port of where chat file bytes live (`put`, `open`, `deliver`, `delete`, `exists`) | FR-STORE-001 (008-files-previews-unfurls) |
| `src/Contract/ChatAttachmentPreviewProviderInterface.php` | 2.12: host port of attachment previews (batched `previews()`, `render()`) | FR-PREV-001 (008-files-previews-unfurls) |
| `src/Contract/ChatSharedFilesInterface.php` | 2.12: ChatKit's service of the files shared in a conversation (not a host port) | FR-FILES-001 (008-files-previews-unfurls) |
| `src/Contract/ChatLinkUnfurlFetcherInterface.php` | 2.12: host port that fetches Open Graph data through its outbound URL guard | FR-UNF-001 (008-files-previews-unfurls) |
| `src/Model/ChatAttachmentPut.php` | 2.12: the bytes handed to `put()` (conversation kind, channel key, target) | FR-STORE-001 (008-files-previews-unfurls) |
| `src/Model/ChatStoredFile.php` | 2.12: `put()`'s answer: key, stored size and SHA-256 | FR-STORE-001 (008-files-previews-unfurls) |
| `src/Model/ChatStoredFileRef.php` | 2.12: a stored file by key, attachment and conversation | FR-STORE-001 (008-files-previews-unfurls) |
| `src/Model/ChatFileDeliveryRequest.php` | 2.12: how ChatKit wants a checked download delivered (range, inline, TTL) | FR-STORE-002 (008-files-previews-unfurls) |
| `src/Model/ChatFileDelivery.php` | 2.12: `deliver()`'s answer without an HTTP type: redirect, stream or partial | FR-STORE-002 (008-files-previews-unfurls) |
| `src/Model/ChatAttachmentPreview.php` | 2.12: how a preview is framed (`frame` / `image`, size) | FR-PREV-001 (008-files-previews-unfurls) |
| `src/Model/ChatAttachmentPreviewSubject.php` | 2.12: a clean file a preview is asked for (with the stored SHA-256) | FR-PREV-001 (008-files-previews-unfurls) |
| `src/Model/ChatPreviewDocument.php` | 2.12: `render()`'s answer without an HTTP type: an HTML page (own policy) or an image | FR-PREV-002 (008-files-previews-unfurls) |
| `src/Model/ChatSharedFilesPage.php` | 2.12: one page of shared files and its cursor | FR-FILES-001 (008-files-previews-unfurls) |
| `src/Model/ChatLinkUnfurl.php` | 2.12: the fetcher's Open Graph answer | FR-UNF-001 (008-files-previews-unfurls) |
| `src/Model/ChatLinkUnfurlRequest.php` | 2.12: one link to fetch (url, host, conversation, message, author) | FR-UNF-001 (008-files-previews-unfurls) |
| `src/Attachment/StorageKitChatAttachmentStorage.php` | 2.12: the default storage adapter over StorageKit's generic-file ports | FR-STORE-001 (008-files-previews-unfurls) |
| `src/Attachment/ChatAttachmentPreviews.php` | 2.12: batched signed previews, built-in image thumbnails, the `preview` variant and its CSP | FR-PREV-002 (008-files-previews-unfurls) |
| `src/Attachment/ChatSharedFiles.php` | 2.12: the Files and links tab's files (per-reader rules, keyset cursor) | FR-FILES-001 (008-files-previews-unfurls) |
| `src/ClientApi/ChatClientFilesController.php` | 2.12: client API `files`, `links`, `unfurls` and *Remove preview* | FR-FILES-002, FR-UNF-003 (008-files-previews-unfurls) |
| `src/Controller/ChatUnfurlsController.php` | 2.12: web unfurl cards and *Remove preview* | FR-UNF-003 (008-files-previews-unfurls) |
| `src/Entity/ChatMessageUnfurl.php` | 2.12: cached card per message and link (`nowo_chat_message_unfurl`) | FR-UNF-002 (008-files-previews-unfurls) |
| `src/Repository/ChatMessageUnfurlRepository.php` | 2.12: unfurl rows (insert-once, removal, per-message reads) | FR-UNF-002 (008-files-previews-unfurls) |
| `src/Unfurl/ChatLinkUnfurls.php` | 2.12: queues and stores unfurls after send / edit, cards for readers, removal | FR-UNF-002 (008-files-previews-unfurls) |
| `src/Unfurl/ChatUnfurlText.php` | 2.12: plain-text sanitizer of cards; root-relative images only | FR-UNF-004 (008-files-previews-unfurls) |
| `src/Unfurl/Message/UnfurlChatMessageLinks.php` | 2.12: Messenger message of one message's unfurl fetch | FR-UNF-002 (008-files-previews-unfurls) |
| `src/Resources/assets/src/previews.ts` | 2.12: dock previews (sandboxed frames, thumbnails, `<dialog>` lightbox) | FR-PREV-004 (008-files-previews-unfurls) |
| `src/Resources/assets/src/files-panel.ts` | 2.12: the Files and links panel (kinds, links, paging) | FR-FILES-003 (008-files-previews-unfurls) |
| `src/Resources/assets/src/unfurls.ts` | 2.12: link cards (http(s) only, local images), *Remove preview* | FR-UNF-004 (008-files-previews-unfurls) |

## Sources added 2.16–2.20 (REQ audit remediation 2026-12-17)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Card/ChatBotCards.php` | 2.16-2.20: server-side bot card posting and updating by public uuid | FR-BOT-002, FR-BOT-004 (009-bot-cards) |
| `src/Card/ChatBots.php` | 2.16-2.20: bot keys per conversation and the bot-only card types | FR-BOT-001 (009-bot-cards) |
| `src/Card/ChatCardActionRefused.php` | 2.16-2.20: refusal of a card action (`card_action_forbidden`, `_invalid_value`, `_failed`) | FR-ACT-001 (009-bot-cards) |
| `src/Card/ChatCardActions.php` | 2.16-2.20: card action checks (deny by default) and handler dispatch | FR-ACT-001, FR-ACT-002 (009-bot-cards) |
| `src/Channel/ChatChannelActionException.php` | 2.16-2.20: channel action refusal with a stable code | Lifecycle (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelImporter.php` | 2.16-2.20: imports a host channel into a ChatKit-owned one keeping key and uuid | Migrating host channels (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelInput.php` | 2.16-2.20: stateless validation of channel input (422, never 500) | Lifecycle (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelManager.php` | 2.16-2.20: create, rename, privacy, archive, leave, rules, promote / demote | Lifecycle, Roles (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelName.php` | 2.16-2.20: channel name rules (look-alike check) | Lifecycle (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelRequestMemo.php` | 2.16-2.20: per-request memo of channel answers (worker mode safe) | Permissions, REQ-RUNTIME-002 (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelResolver.php` | 2.16-2.20: resolution order host vs ChatKit-owned channels and companion policies | Coexistence with host channels (010-chatkit-owned-channels) |
| `src/Channel/ChatChannelViews.php` | 2.16-2.20: `channel` block of a conversation and `ChannelRule` views | Host ports (010-chatkit-owned-channels) |
| `src/Channel/ChatChannels.php` | 2.16-2.20: `ChatChannelsInterface` facade by uuid (web, client API, MCP) | Host ports (010-chatkit-owned-channels) |
| `src/Channel/ChatOwnedChannels.php` | 2.16-2.20: bridges owned channels to the host policy and group port | Coexistence with host channels (010-chatkit-owned-channels) |
| `src/ClientApi/ChatClientChannelsController.php` | 2.16-2.20: client API channel routes (channels and client writes on) | Lifecycle (010-chatkit-owned-channels) |
| `src/Command/ChatChannelsImportCommand.php` | 2.16-2.20: idempotent `--dry-run` capable import of host channels | Migrating host channels (010-chatkit-owned-channels) |
| `src/Contract/ChatBotCardsInterface.php` | 2.16-2.20: server-only bot card port | FR-BOT-002, FR-BOT-004 (009-bot-cards) |
| `src/Contract/ChatBotIdentityProviderInterface.php` | 2.16-2.20: bot identity port (name, avatar per tenant) | FR-BOT-003 (009-bot-cards) |
| `src/Contract/ChatCardActionBatchHandlerInterface.php` | 2.16-2.20: batched card action handler (options per page of cards) | FR-ACT-001, FR-ACT-002 (009-bot-cards) |
| `src/Contract/ChatCardActionHandlerInterface.php` | 2.16-2.20: card action handler, one per card type | FR-ACT-001 (009-bot-cards) |
| `src/Contract/ChatChannelImportSourceInterface.php` | 2.16-2.20: host port listing channels to import in byte order | Migrating host channels (010-chatkit-owned-channels) |
| `src/Contract/ChatChannelPolicyInterface.php` | 2.16-2.20: host policy port for owned channels (scopes) | Host ports (010-chatkit-owned-channels) |
| `src/Contract/ChatChannelsInterface.php` | 2.16-2.20: channels facade port with acting person and origin | Host ports (010-chatkit-owned-channels) |
| `src/Contract/ChatGroupSourceInterface.php` | 2.16-2.20: optional host group port for membership rules | Host ports (010-chatkit-owned-channels) |
| `src/Contract/ChatMessageActionsWithOriginInterface.php` | 2.16-2.20: message actions with a per-message origin | CK-MCP-ORIGIN (001-baseline) |
| `src/Contract/ChatMessagingWithOriginInterface.php` | 2.16-2.20: send / edit with an origin (`mcp`, `api`, `import`) | CK-MCP-ORIGIN (001-baseline) |
| `src/Contract/ChatServiceWithOriginInterface.php` | 2.16-2.20: `ChatService` send / edit with an origin | CK-MCP-ORIGIN (001-baseline) |
| `src/Contract/ChatWebUrlResolverInterface.php` | 2.16-2.20: host port that builds `webUrl` for client API items | FR-CAPI-014 (003-client-api-v1) |
| `src/Controller/ChatCardActionsController.php` | 2.16-2.20: dock routes for card action options and actions | FR-ACT-002 (009-bot-cards) |
| `src/Controller/ChatChannelsController.php` | 2.16-2.20: web channel routes (origin `web`) | Lifecycle (010-chatkit-owned-channels) |
| `src/DependencyInjection/Compiler/AfterCommitEventsPass.php` | 2.16-2.20: wires ChatKit event dispatching through the after-commit dispatcher | FR-CONC-002 (001-baseline) |
| `src/Entity/ChatChannel.php` | 2.16-2.20: owned channel row (`nowo_chat_channel`) | Data model (010-chatkit-owned-channels) |
| `src/Entity/ChatChannelRule.php` | 2.16-2.20: owned channel membership rule (`nowo_chat_channel_rule`) | Data model (010-chatkit-owned-channels) |
| `src/Enum/ChatChannelCapacity.php` | 2.16-2.20: channel capacity values | Data model (010-chatkit-owned-channels) |
| `src/Enum/ChatChannelChange.php` | 2.16-2.20: kinds of channel change carried by the changed event | Lifecycle (010-chatkit-owned-channels) |
| `src/Enum/ChatChannelOrigin.php` | 2.16-2.20: where a channel comes from (host or ChatKit) | Coexistence with host channels (010-chatkit-owned-channels) |
| `src/Enum/ChatChannelRole.php` | 2.16-2.20: channel roles (admin, member) | Roles (010-chatkit-owned-channels) |
| `src/Enum/ChatChannelRuleKind.php` | 2.16-2.20: rule kinds (person, group) | Data model (010-chatkit-owned-channels) |
| `src/Enum/ChatChannelVisibility.php` | 2.16-2.20: public or private channel | Privacy (010-chatkit-owned-channels) |
| `src/Event/ChatChannelChangedEvent.php` | 2.16-2.20: channel change event (ids only, after commit) | Lifecycle (010-chatkit-owned-channels) |
| `src/Event/ChatChannelDeniedEvent.php` | 2.16-2.20: channel refusal security signal (ids only) | Permissions (010-chatkit-owned-channels) |
| `src/Event/ChatImmediateEventInterface.php` | 2.16-2.20: marks events dispatched at once, not after commit | FR-CONC-002 (001-baseline) |
| `src/Model/ChatBotIdentity.php` | 2.16-2.20: bot display name and same-origin avatar (not a person) | FR-BOT-003 (009-bot-cards) |
| `src/Model/ChatCardActionOption.php` | 2.16-2.20: one option of a card action (value, label) | FR-ACT-002 (009-bot-cards) |
| `src/Model/ChatCardActionResult.php` | 2.16-2.20: answer of a card action handler | FR-ACT-001 (009-bot-cards) |
| `src/Model/ChatChannelDecision.php` | 2.16-2.20: policy decision for a channel action | Host ports (010-chatkit-owned-channels) |
| `src/Model/ChatChannelDraft.php` | 2.16-2.20: validated input to create a channel | Lifecycle (010-chatkit-owned-channels) |
| `src/Model/ChatChannelImport.php` | 2.16-2.20: channel to import (key, uuid, rules) | Migrating host channels (010-chatkit-owned-channels) |
| `src/Model/ChatChannelImportRule.php` | 2.16-2.20: one rule of an imported channel | Migrating host channels (010-chatkit-owned-channels) |
| `src/Model/ChatChannelScope.php` | 2.16-2.20: scope a host policy applies to | Host ports (010-chatkit-owned-channels) |
| `src/Model/ChatGroupRef.php` | 2.16-2.20: group reference (type, id) for membership rules | Host ports (010-chatkit-owned-channels) |
| `src/Model/ChatGroupView.php` | 2.16-2.20: group picker entry (two-level) | Host ports (010-chatkit-owned-channels) |
| `src/Model/ChatMessageOrigin.php` | 2.16-2.20: how a message was written (null = a person) | CK-MCP-ORIGIN (001-baseline) |
| `src/Model/ChatWebUrlTarget.php` | 2.16-2.20: target of a `webUrl` (conversation, message, thread root) | FR-CAPI-014 (003-client-api-v1) |
| `src/Repository/ChatChannelRepository.php` | 2.16-2.20: owned channel rows (binary collation reads) | Data model (010-chatkit-owned-channels) |
| `src/Repository/ChatChannelRuleRepository.php` | 2.16-2.20: owned channel rule rows | Data model (010-chatkit-owned-channels) |
| `src/Resources/assets/src/card-actions.ts` | 2.16-2.20: dock card action buttons and option pickers | FR-ACT-002 (009-bot-cards) |
| `src/Resources/assets/src/channels.ts` | 2.16-2.20: dock channel dialogs and actions | Lifecycle (010-chatkit-owned-channels) |
| `src/Resources/assets/src/origin.ts` | 2.16-2.20: origin badge helpers | CK-MCP-ORIGIN (001-baseline) |
| `src/Resources/views/_origin_badge.html.twig` | 2.16-2.20: origin badge partial | CK-MCP-ORIGIN (001-baseline) |
| `src/Security/ChatChannelVoter.php` | 2.16-2.20: voter for channel actions (request memoised only) | Permissions (010-chatkit-owned-channels) |
| `src/Service/ChatChannelConversations.php` | 2.16-2.20: conversation rows of channels (members come from the host) | Coexistence with host channels (010-chatkit-owned-channels) |
| `src/Settings/ChatKitConfig.php` | 2.16-2.20: effective runtime settings value object | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/ChatKitConfigProviderInterface.php` | 2.16-2.20: runtime settings provider port | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/ChatKitConfigRetentionPolicyProvider.php` | 2.16-2.20: retention from the runtime settings source | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/ChatKitSettings.php` | 2.16-2.20: declared runtime settings list | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/ChatKitSettingsSection.php` | 2.16-2.20: `chat_kit` Instance Settings section | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/ConfiguredChatKitConfigProvider.php` | 2.16-2.20: provider over bundle configuration and env | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/GuardedChatKitConfigProvider.php` | 2.16-2.20: provider decorator keeping links under the env-only policy | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/InstanceSettingsChatKitConfigProvider.php` | 2.16-2.20: provider over Instance Settings | REQ-RUNTIME-004 (001-baseline) |
| `src/Settings/LinkUrlPolicy.php` | 2.16-2.20: env-only guard of links that may come from the database | REQ-RUNTIME-004 (001-baseline) |
| `src/Transaction/ChatAfterCommit.php` | 2.16-2.20: defers realtime, push and digest dispatch until the outer transaction commits | FR-CONC-002 (001-baseline) |
| `src/Transaction/ChatAfterCommitEventDispatcher.php` | 2.16-2.20: dispatches ChatKit events through ChatAfterCommit | FR-CONC-002 (001-baseline) |
| `src/WebUrl/ChatWebUrls.php` | 2.16-2.20: `webUrl` building with reader access checks | FR-CAPI-014 (003-client-api-v1) |
| `src/WebUrl/NullChatWebUrlResolver.php` | 2.16-2.20: default resolver: `webUrl: null` | FR-CAPI-014 (003-client-api-v1) |

## Contacts and direct conversations (2.28)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/ClientApi/ChatClientDirectController.php` | 2.28: `GET contacts` and `POST direct` of the client API v1 | FR-DIR-001..006 (013-client-api-direct) |
| `src/ClientApi/ChatClientPeople.php` | 2.28: whom the caller may find and write to in the request's context | FR-DIR-001..004, FR-DIR-009 (013-client-api-direct) |
| `src/ClientApi/ChatClientDirectOpener.php` | 2.28: opens a direct conversation under an `Idempotency-Key` | FR-DIR-005 (013-client-api-direct) |
| `src/Contract/ChatContextDirectoryInterface.php` | 2.28: optional host port of the people of a context | FR-DIR-002 (013-client-api-direct) |

## Generic card lines (2.29)

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Contract/ChatCardPreviewLineInterface.php` | 2.29: optional generic line of a secret card type | FR-CPV-002..006 (014-card-previews) |

## Sources added 2.21 to 2.51

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Channel/ChatChannelExplorer.php` | 2.21 | FR-CHANNEL-003 |
| `src/Channel/ChatChannelRowMap.php` | 2.23 | FR-CHANNEL-003 |
| `src/Channel/ChatChannelSettingsLinks.php` | 2.46 | FR-CHANNEL-004 |
| `src/Channel/ChatChannelTrash.php` | 2.40 | FR-CD-001..008 (025-channel-delete) |
| `src/Channel/ChatChannelUndeletableScope.php` | 2.43 | FR-CD-003 (025-channel-delete) |
| `src/Channel/ChatImportedDirectChannels.php` | 2.47 | FR-CHANNEL-005 |
| `src/Channel/ChatImportedDirectException.php` | 2.47 | FR-CHANNEL-005 |
| `src/ClientApi/AllowAllChatClientFeaturePolicy.php` | 2.38 | FR-CFP-001 (023-client-feature-policy) |
| `src/ClientApi/ChatClientCards.php` | 2.30 | FR-CCA-001..006 (015-client-card-actions-read-markers) |
| `src/ClientApi/ChatClientCardsController.php` | 2.30 | FR-CCA-001..006 (015-client-card-actions-read-markers) |
| `src/ClientApi/ChatClientFeatureGate.php` | 2.38 | FR-CFP-003..005 (023-client-feature-policy) |
| `src/ClientApi/ChatClientForwardController.php` | 2.33 | FR-CFW-001..011 (018-client-forward) |
| `src/ClientApi/ChatClientLinksController.php` | 2.35 | FR-CLK-001..007 (020-client-links) |
| `src/ClientApi/ChatClientMessageToolsController.php` | 2.32 | FR-CMT-001..011 (017-client-message-tools) |
| `src/ClientApi/ChatClientPersonController.php` | 2.34 | FR-CPS-001..013 (019-client-person) |
| `src/ClientApi/ChatClientSearchController.php` | 2.31 | FR-CS-001..007 (016-client-search) |
| `src/ClientApi/ChatClientSupportAgentController.php` | 2.37 | FR-CAI-001..014 (022-client-agent-inbox) |
| `src/ClientApi/ChatClientSupportController.php` | 2.36 | FR-CST-001..011 (021-client-own-tickets) |
| `src/Command/ChatImportSweepCommand.php` | 2.50 | FR-IMPORT-003 |
| `src/Command/ChatSortKeyBackfillCommand.php` | 2.45 | FR-SORT-001 |
| `src/Contract/ChatChannelBatchDeletePolicyInterface.php` | 2.43 | FR-CD-003 (025-channel-delete) |
| `src/Contract/ChatChannelDeletePolicyInterface.php` | 2.40 | FR-CD-003 (025-channel-delete) |
| `src/Contract/ChatChannelDeleteRef.php` | 2.43 | FR-CD-003 (025-channel-delete) |
| `src/Contract/ChatChannelDiscoveryInterface.php` | 2.21 | FR-CHANNEL-003 |
| `src/Contract/ChatChannelExplorePolicyInterface.php` | 2.22 | FR-CHANNEL-003 |
| `src/Contract/ChatChannelHistoryInterface.php` | 2.45 | FR-IMPORT-002 |
| `src/Contract/ChatChannelScopeLabelInterface.php` | 2.26 | FR-CHANNEL-003 |
| `src/Contract/ChatChannelSettingsLinksInterface.php` | 2.46 | FR-CHANNEL-004 |
| `src/Contract/ChatChannelThreadReplyPolicyInterface.php` | 2.42 | FR-015 (027-thread-broadcast) |
| `src/Contract/ChatChannelVisibilityPolicyInterface.php` | 2.22 | FR-CHANNEL-003 |
| `src/Contract/ChatClientFeaturePolicyInterface.php` | 2.38 | FR-CFP-001, FR-CFP-003 (023-client-feature-policy) |
| `src/Contract/ChatGuestAuthorsInterface.php` | 2.25 | FR-IMPORT-001 |
| `src/Contract/ChatHeldContentInterface.php` | 2.51 | FR-008 (028-legal-hold) |
| `src/Contract/ChatHistoryReplacePolicyInterface.php` | 2.45 | FR-IMPORT-002 |
| `src/Contract/ChatImportChannelAdvanceInterface.php` | 2.45 | FR-IMPORT-002 |
| `src/Contract/ChatImportInterface.php` | 2.25 | FR-IMPORT-001 |
| `src/Contract/ChatImportPolicyInterface.php` | 2.25 | FR-IMPORT-001 |
| `src/Contract/ChatImportedDirectChannelsInterface.php` | 2.47 | FR-CHANNEL-005 |
| `src/Contract/ChatMessageActionsWithBroadcastInterface.php` | 2.42 | FR-002 (027-thread-broadcast) |
| `src/Contract/ChatPurgeHoldInterface.php` | 2.51 | FR-001 (028-legal-hold) |
| `src/DependencyInjection/Compiler/UnavailableBuiltInActionsPass.php` | 2.26 | FR-SIDEBAR-002 |
| `src/Doctrine/ChatMessageSortKeyListener.php` | 2.45 | FR-SORT-001 |
| `src/Entity/ChatGuestAuthor.php` | 2.25 | FR-IMPORT-001 |
| `src/Entity/ChatImport.php` | 2.25 | FR-IMPORT-001 |
| `src/Entity/ChatImportChannel.php` | 2.25 | FR-IMPORT-001 |
| `src/Entity/ChatImportRef.php` | 2.25 | FR-IMPORT-001 |
| `src/Entity/ChatMessageHeld.php` | 2.51 | FR-005 (028-legal-hold) |
| `src/Enum/ChatChannelKind.php` | 2.47 | FR-CHANNEL-005 |
| `src/Enum/ChatImportNativeMode.php` | 2.45 | FR-IMPORT-002 |
| `src/Event/ChatGuestErasedEvent.php` | 2.25 | FR-IMPORT-001 |
| `src/Event/ChatImportFinishedEvent.php` | 2.25 | FR-IMPORT-001 |
| `src/Event/ChatImportedEvent.php` | 2.25 | FR-IMPORT-001 |
| `src/History/ChatSortKeys.php` | 2.45 | FR-SORT-001 |
| `src/Hold/ChatHeldContent.php` | 2.51 | FR-008 (028-legal-hold) |
| `src/Hold/ChatHeldPreviews.php` | 2.51 | FR-013 (028-legal-hold) |
| `src/Enum/ChatRefusalReason.php` | 2.51 | FR-014 (028-legal-hold) |
| `src/Model/ChatHeldCounts.php` | 2.51 | FR-015 (028-legal-hold) |
| `src/DependencyInjection/Compiler/PurgeHoldPass.php` | 2.51 | FR-016 (028-legal-hold) |
| `src/Hold/ChatHeldMessages.php` | 2.51 | FR-005..007 (028-legal-hold) |
| `src/Hold/ChatHeldShelf.php` | 2.51 | FR-017 (028-legal-hold) |
| `src/Hold/ChatHoldAwarePurge.php` | 2.51 | FR-002, FR-009 (028-legal-hold) |
| `src/Hold/ChatPurgeHolds.php` | 2.51 | FR-001, FR-010 (028-legal-hold) |
| `src/Import/ChatGuestAuthors.php` | 2.25 | FR-IMPORT-001 |
| `src/Import/ChatImportChunkWriter.php` | 2.25 | FR-IMPORT-001 |
| `src/Import/ChatImportException.php` | 2.25 | FR-IMPORT-001 |
| `src/Import/ChatImportHistory.php` | 2.45 | FR-IMPORT-002 |
| `src/Import/ChatImportRules.php` | 2.25 | FR-IMPORT-001 |
| `src/Import/ChatImportSweeper.php` | 2.50 | FR-IMPORT-003 |
| `src/Import/ChatImporter.php` | 2.25 | FR-IMPORT-001 |
| `src/LinkPreview/ChatLinkPreviewUrls.php` | 2.35 | FR-CLK-005 (020-client-links) |
| `src/Model/ChatChannelRef.php` | 2.23 | FR-CHANNEL-003 |
| `src/Model/ChatChannelView.php` | 2.46 | FR-CHANNEL-004 |
| `src/Model/ChatClientFeatures.php` | 2.38 | FR-CFP-002 (023-client-feature-policy) |
| `src/Model/ChatDiscoveredChannel.php` | 2.21 | FR-CHANNEL-003 |
| `src/Model/ChatHostLink.php` | 2.46 | FR-CHANNEL-004 |
| `src/Model/ChatImportedDirectChannelView.php` | 2.47 | FR-CHANNEL-005 |
| `src/Model/ChatImportedDirectDiscardResult.php` | 2.47 | FR-CHANNEL-005 |
| `src/Model/ChatSupportScope.php` | 2.37 | FR-CAI-013 (022-client-agent-inbox) |
| `src/Model/ChatThreadContextView.php` | 2.42 | FR-016 (027-thread-broadcast) |
| `src/Model/Import/ChatImportAuthor.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportChannel.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportChannelView.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportChunkView.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportFile.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportGuest.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportMember.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportMessage.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportReaction.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportReport.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportRunView.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatImportStart.php` | 2.25 | FR-IMPORT-001 |
| `src/Model/Import/ChatReplaceDecision.php` | 2.45 | FR-IMPORT-002 |
| `src/Repository/ChatGuestAuthorRepository.php` | 2.25 | FR-IMPORT-001 |
| `src/Repository/ChatImportChannelRepository.php` | 2.25 | FR-IMPORT-001 |
| `src/Repository/ChatImportRefRepository.php` | 2.25 | FR-IMPORT-001 |
| `src/Repository/ChatImportRepository.php` | 2.25 | FR-IMPORT-001 |
| `src/Repository/ChatMessageHeldRepository.php` | 2.51 | FR-005 (028-legal-hold) |
| `src/Resources/assets/README.md` | Front end notes | FR-BUILD-001 |
| `src/Resources/assets/src/confirm-dialog.ts` | 2.39 | FR-IIC-014 (024-import-into-channel) |
| `src/Resources/assets/src/empty-state.ts` | 2.26 | FR-SIDEBAR-002 |
| `src/Resources/assets/src/list-filter.ts` | 2.26 | FR-SIDEBAR-002 |
| `src/Resources/assets/src/web-context.ts` | 2.27 | FR-WEBCTX-001 |
| `src/Resources/public/js/nowo-chat.js` | Vite build output | FR-BUILD-001 |
| `src/Search/ChatMessageSearchRun.php` | 2.31 | FR-CS-004 (016-client-search) |
| `src/Sidebar/ChatSidebarBuiltIns.php` | 2.26 | FR-SIDEBAR-002 |

## Vitest suite and test fixtures

| Source path | Spec section | Requirement ID(s) |
| --- | --- | --- |
| `src/Resources/assets/tests/api.test.ts` | Vitest tests | FR-TS-004 |
| `src/Resources/assets/tests/attachments.test.ts` | Vitest tests | FR-ATT-005 |
| `src/Resources/assets/tests/avatar.test.ts` | Vitest tests | FR-AVATAR-001 |
| `src/Resources/assets/tests/badges.test.ts` | Vitest tests | FR-BADGE-001 |
| `src/Resources/assets/tests/card-actions.test.ts` | Vitest tests | FR-ACT-002 (009-bot-cards) |
| `src/Resources/assets/tests/channels.test.ts` | Vitest tests | FR-CHANNEL-003 |
| `src/Resources/assets/tests/composer-tools.test.ts` | Vitest tests | FR-QUICKREPLY-001 |
| `src/Resources/assets/tests/confirm-dialog.test.ts` | Vitest tests | FR-IIC-014 (024-import-into-channel) |
| `src/Resources/assets/tests/dock.test.ts` | Vitest tests | FR-TS-002 |
| `src/Resources/assets/tests/dom.test.ts` | Vitest tests | FR-TS-005 |
| `src/Resources/assets/tests/emoji.test.ts` | Vitest tests | FR-TS-005 |
| `src/Resources/assets/tests/files-panel.test.ts` | Vitest tests | FR-FILES-003 (008-files-previews-unfurls) |
| `src/Resources/assets/tests/fixtures/avatar-urls.json` | Test helper or fixture | FR-AVATAR-001 |
| `src/Resources/assets/tests/fixtures/templates.html` | Test helper or fixture | FR-TS-005 |
| `src/Resources/assets/tests/format-choice.test.ts` | Vitest tests | FR-I18N-001 |
| `src/Resources/assets/tests/format.test.ts` | Vitest tests | FR-TS-005 |
| `src/Resources/assets/tests/forward-dialog.test.ts` | Vitest tests | FR-FWD-001 |
| `src/Resources/assets/tests/iife.test.ts` | Vitest tests | FR-TS-001 |
| `src/Resources/assets/tests/index.test.ts` | Vitest tests | FR-TS-001 |
| `src/Resources/assets/tests/links.test.ts` | Vitest tests | FR-LINK-005 |
| `src/Resources/assets/tests/logger-once.test.ts` | Vitest tests | FR-TS-011 |
| `src/Resources/assets/tests/logger.test.ts` | Vitest tests | FR-TS-011 |
| `src/Resources/assets/tests/mention.test.ts` | Vitest tests | FR-MENTION-001 |
| `src/Resources/assets/tests/message-info.test.ts` | Vitest tests | FR-MENU-002 |
| `src/Resources/assets/tests/message-menu.test.ts` | Vitest tests | FR-MENU-001 |
| `src/Resources/assets/tests/motion.test.ts` | Vitest tests | FR-TS-010 |
| `src/Resources/assets/tests/origin.test.ts` | Vitest tests | CK-MCP-ORIGIN (001-baseline) |
| `src/Resources/assets/tests/overlay.test.ts` | Vitest tests | FR-TS-010 |
| `src/Resources/assets/tests/page-mode.test.ts` | Vitest tests | FR-TS-002 |
| `src/Resources/assets/tests/page.test.ts` | Vitest tests | FR-TS-008 |
| `src/Resources/assets/tests/prefs.test.ts` | Vitest tests | FR-PREFS-001 |
| `src/Resources/assets/tests/previews.test.ts` | Vitest tests | FR-PREV-004 (008-files-previews-unfurls) |
| `src/Resources/assets/tests/public.test.ts` | Vitest tests | FR-PREFS-001 |
| `src/Resources/assets/tests/realtime.test.ts` | Vitest tests | FR-TS-004 |
| `src/Resources/assets/tests/reference.test.ts` | Vitest tests | FR-REF-001 |
| `src/Resources/assets/tests/saved-page.test.ts` | Vitest tests | FR-MENU-002 |
| `src/Resources/assets/tests/search-dialog.test.ts` | Vitest tests | FR-SEARCHKIT-001 |
| `src/Resources/assets/tests/secret-handoff.test.ts` | Vitest tests | FR-HANDOFF-001 |
| `src/Resources/assets/tests/setup.ts` | Test helper or fixture | FR-TS-005 |
| `src/Resources/assets/tests/sidebar-dock.test.ts` | Vitest tests | FR-SIDEBAR-001 |
| `src/Resources/assets/tests/sidebar.test.ts` | Vitest tests | FR-SIDEBAR-001 |
| `src/Resources/assets/tests/slack-sidebar.test.ts` | Vitest tests | FR-SIDEBAR-002 |
| `src/Resources/assets/tests/slots.test.ts` | Vitest tests | FR-SLOT-001..003 |
| `src/Resources/assets/tests/sounds.test.ts` | Vitest tests | FR-TS-005 |
| `src/Resources/assets/tests/state.test.ts` | Vitest tests | FR-TS-005 |
| `src/Resources/assets/tests/status.test.ts` | Vitest tests | FR-PREFS-001 |
| `src/Resources/assets/tests/support.test.ts` | Vitest tests | FR-SUPPORT-002 |
| `src/Resources/assets/tests/support.ts` | Test helper or fixture | FR-TS-005 |
| `src/Resources/assets/tests/templates.test.ts` | Vitest tests | FR-TS-005 |
| `src/Resources/assets/tests/theme-contrast.test.ts` | Vitest tests | FR-THEME-001 |
| `src/Resources/assets/tests/thread-attachments.test.ts` | Vitest tests | FR-HANDOFF-001 |
| `src/Resources/assets/tests/thread-broadcast.test.ts` | Vitest tests | FR-010 (027-thread-broadcast) |
| `src/Resources/assets/tests/thread-cards.test.ts` | Vitest tests | FR-SLOT-001..003 |
| `src/Resources/assets/tests/thread-pane-view.test.ts` | Vitest tests | FR-001..010 (026-thread-pane) |
| `src/Resources/assets/tests/thread-pane.test.ts` | Vitest tests | FR-001..010 (026-thread-pane) |
| `src/Resources/assets/tests/thread-panel.test.ts` | Vitest tests | FR-THREAD-001 |
| `src/Resources/assets/tests/thread-web-context.test.ts` | Vitest tests | FR-WEBCTX-001 |
| `src/Resources/assets/tests/thread.test.ts` | Vitest tests | FR-TS-003 |
| `src/Resources/assets/tests/unfurls.test.ts` | Vitest tests | FR-UNF-004 (008-files-previews-unfurls) |
| `src/Resources/assets/tests/web-context.test.ts` | Vitest tests | FR-WEBCTX-001 |
