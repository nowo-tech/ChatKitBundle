<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\AutoReply\ChatAutoReplier;
use Nowo\ChatKitBundle\Avatar\ChatAvatars;
use Nowo\ChatKitBundle\Avatar\NullChatAvatarUrlResolver;
use Nowo\ChatKitBundle\Badge\ChatAuthorBadges;
use Nowo\ChatKitBundle\Badge\NoChatAuthorBadges;
use Nowo\ChatKitBundle\Card\ChatBotCards;
use Nowo\ChatKitBundle\Card\ChatBots;
use Nowo\ChatKitBundle\Card\ChatCardActions;
use Nowo\ChatKitBundle\Card\ChatCardUpdates;
use Nowo\ChatKitBundle\Channel\ChatChannelRowMap;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Channel\ChatChannelSettingsLinks;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Channel\ChatImportedDirectChannels;
use Nowo\ChatKitBundle\Channel\NullChannelProvider;
use Nowo\ChatKitBundle\ClientApi\ChatClientApiController;
use Nowo\ChatKitBundle\ClientApi\ChatClientApiGuard;
use Nowo\ChatKitBundle\ClientApi\ChatClientApiRouteLoader;
use Nowo\ChatKitBundle\ClientApi\ChatClientCards;
use Nowo\ChatKitBundle\ClientApi\ChatClientCardsController;
use Nowo\ChatKitBundle\ClientApi\ChatClientChannelsController;
use Nowo\ChatKitBundle\ClientApi\ChatClientDirectController;
use Nowo\ChatKitBundle\ClientApi\ChatClientFeatureGate;
use Nowo\ChatKitBundle\ClientApi\ChatClientFilesController;
use Nowo\ChatKitBundle\ClientApi\ChatClientForwardController;
use Nowo\ChatKitBundle\ClientApi\ChatClientLinksController;
use Nowo\ChatKitBundle\ClientApi\ChatClientMessageToolsController;
use Nowo\ChatKitBundle\ClientApi\ChatClientNotificationsController;
use Nowo\ChatKitBundle\ClientApi\ChatClientPeople;
use Nowo\ChatKitBundle\ClientApi\ChatClientPersonController;
use Nowo\ChatKitBundle\ClientApi\ChatClientRequestId;
use Nowo\ChatKitBundle\ClientApi\ChatClientSearchController;
use Nowo\ChatKitBundle\ClientApi\ChatClientSupportAgentController;
use Nowo\ChatKitBundle\ClientApi\ChatClientSupportController;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatAccessInterface;
use Nowo\ChatKitBundle\Contract\ChatAuthorBadgeProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatAvatarUrlResolverInterface;
use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Contract\ChatCardUpdatesInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatConversationContextInterface;
use Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface;
use Nowo\ChatKitBundle\Contract\ChatDigestSenderInterface;
use Nowo\ChatKitBundle\Contract\ChatForwardPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatGuestAuthorsInterface;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatHistoryPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Contract\ChatLinkPreviewProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatMentionInboxInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageActionsInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageActionsWithBroadcastInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageActionsWithOriginInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingWithOriginInterface;
use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewsInterface;
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use Nowo\ChatKitBundle\Contract\ChatPushSenderInterface;
use Nowo\ChatKitBundle\Contract\ChatQueryInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceWithOriginInterface;
use Nowo\ChatKitBundle\Contract\ChatSupportInboxInterface;
use Nowo\ChatKitBundle\Contract\ChatSupportTopicProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface;
use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PresenceCachePoolPass;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PrivateEntityManagerReferencesPass;
use Nowo\ChatKitBundle\Digest\ChatDigestDispatcher;
use Nowo\ChatKitBundle\Digest\ChatDigestScheduler;
use Nowo\ChatKitBundle\Digest\NullChatDigestSender;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Doctrine\StringReferenceSchemaGuard;
use Nowo\ChatKitBundle\Doctrine\TablePrefixListener;
use Nowo\ChatKitBundle\Doctrine\UserReferenceListener;
use Nowo\ChatKitBundle\Forward\AllowAllChatForwardPolicy;
use Nowo\ChatKitBundle\History\NoChatHistoryReaders;
use Nowo\ChatKitBundle\Hold\ChatHeldContent;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Http\ChatApiExceptionListener;
use Nowo\ChatKitBundle\Http\ChatConflictResponseFormatter;
use Nowo\ChatKitBundle\Import\ChatGuestAuthors;
use Nowo\ChatKitBundle\Import\ChatImportChunkWriter;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportHistory;
use Nowo\ChatKitBundle\Import\ChatImportSweeper;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Link\ChatLinkUrls;
use Nowo\ChatKitBundle\LinkPreview\NullLinkPreviewProvider;
use Nowo\ChatKitBundle\Notification\ChatNotificationPreviews;
use Nowo\ChatKitBundle\Notification\NoChatConversationContext;
use Nowo\ChatKitBundle\Notification\NoChatPreviewMaximum;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Nowo\ChatKitBundle\Port\ChatRealtimePort;
use Nowo\ChatKitBundle\Push\ChatPushDispatcher;
use Nowo\ChatKitBundle\Push\NullChatPushSender;
use Nowo\ChatKitBundle\Query\ChatQuery;
use Nowo\ChatKitBundle\Realtime\ChatDesktopPresence;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Realtime\MercureChatRealtime;
use Nowo\ChatKitBundle\Realtime\NullChatRealtime;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatMessageSearchSql;
use Nowo\ChatKitBundle\Search\ChatSearchIndex;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatUuidAccess;
use Nowo\ChatKitBundle\Security\SecurityChatUserResolver;
use Nowo\ChatKitBundle\Service\ChatChannelConversations;
use Nowo\ChatKitBundle\Service\ChatConversationPurger;
use Nowo\ChatKitBundle\Service\ChatMentionInbox;
use Nowo\ChatKitBundle\Service\ChatMentions;
use Nowo\ChatKitBundle\Service\ChatMenuOptions;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatMessageMenu;
use Nowo\ChatKitBundle\Service\ChatMessaging;
use Nowo\ChatKitBundle\Service\ChatReadTimes;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatSupportDesk;
use Nowo\ChatKitBundle\Settings\ChatKitConfigRetentionPolicyProvider;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Nowo\ChatKitBundle\Support\ConfiguredSupportTopicProvider;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Twig\ChatDockExtension;
use Nowo\ChatKitBundle\WebUrl\ChatWebUrls;
use Nowo\ChatKitBundle\WebUrl\NullChatWebUrlResolver;
use Nowo\ChatKitBundle\Worker\ChatRequestBoundaryListener;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponseFormatterInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\Icons\IconRendererInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\iterator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/*
 * Service definitions for NowoChatKitBundle. The application aliases ChatDirectoryInterface and
 * ChatAccessPolicyInterface; every other contract has a default here that an application alias replaces.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
            ->autowire()
            ->autoconfigure()
            ->private()
            // 1.30 (Beacon spec 239, audits QD-M1 / QD-M3): every ChatKit write runs on ChatKit's own runner, never on
            // a runner the application binds to TransactionRunnerInterface (that one drives the application's manager).
            ->bind(TransactionRunnerInterface::class, service(ChatKitTransactionRunner::SERVICE_ID));

    $services->load('Nowo\\ChatKitBundle\\', '../../')
        ->exclude([
            '../../{Controller,DependencyInjection,Entity,Enum,Event,Model,Contract,Resources}',
            // 2.7 (spec 259): registered by the extension only with `attachments.enabled` (they need StorageKit 2.2).
            '../../Attachment',
            // 2.12 (spec 008): registered by the extension only with `unfurls.enabled` (they need a fetcher and Messenger).
            '../../Unfurl',
            // 2.14 (REQ-RUNTIME-004): the settings port and its providers are registered by the extension.
            '../../Settings',
            '../../NowoChatKitBundle.php',
            '../../Repository',
            '../../Push/DeliverChatPushMessage.php',
            '../../Digest/SendChatDigestMessage.php',
            '../../Http/ChatApiException.php',
            // 1.34: registered below only when nowo-tech/transaction-doctrine's Symfony conflict API exists.
            '../../Http/ChatConflictResponseFormatter.php',
            '../../Service/ChatChannelDeniedException.php',
            // 2.25 (spec 011): a refusal and the pure format rules of the import, never services.
            '../../Import/{ChatImportException,ChatImportRules}.php',
            // 2.19 (spec 010): a refusal, a static helper, and the resolver the extension registers only with channels on.
            '../../Channel/{ChatChannelActionException,ChatChannelInput,ChatChannelName,ChatChannelResolver,ChatImportedDirectException}.php',
            '../../Realtime/ChatTopics.php',
            // 1.27: the port gates and value copies are built by Ports (ChatKitPortsPass), never autowired.
            '../../Port',
            '../../Service/ChatNotFoundException.php',
            // 2.16 (Beacon spec 275): a refusal value, never a service.
            '../../Card/ChatCardActionRefused.php',
            '../../Service/{ChatIdempotencyConflict,ChatDraft,ChatForwardRefused}.php',
            '../../Doctrine/ChatUserLookAlikeException.php',
            '../../Support/InvalidRetentionConfigurationException.php',
            // 1.32: registered by the extension only with `runtime.retention_days` (needs the optional contract).
            '../../Support/RetentionUnavailableException.php',
            '../../RuntimeSetting',
            '../../Avatar/AvatarUrlPolicy.php',
            '../../Doctrine/UnresolvedChatUser.php',
            // 1.30: registered below under the bundle's own id; ChatKitWrites is a static helper.
            '../../Transaction',
            // 1.31: built per purge run by the command (a value object over the configured days), never autowired.
            '../../Support/ChatRetention.php',
            // 1.30: a static helper of the row locks, never a service.
            '../../Doctrine/ChatKitRowLock.php',
            // 2.45: the sort key helpers are static; the entity listener is built by Doctrine's resolver.
            '../../History/ChatSortKeys.php',
            '../../Doctrine/ChatMessageSortKeyListener.php',
            // 1.37: search value objects and pure helpers; the schema listener and the SearchKit provider are registered by
            // the extension only when their options are on (the provider also needs nowo-tech/search-kit-bundle).
            '../../Search/{ChatSearchText,ChatMessageSearchQuery,ChatMessageSearchHit,ChatMessageSearchPage,ChatMessageSearchRun,ChatSearchScope,ChatSearchQueryException,ChatSearchSchemaListener}.php',
            '../../SearchKit',
            '../../Doctrine/{ChatKitEntityManager,ChatKitManagerRegistry,ChatKitSavepoint,PrivateEntityManagerConnection,PrivateEntityManagerDriver,PrivateEntityManagerMiddleware,PrivateManagerRepositoryFactory}.php',
            // 2.4: the client API's controller and route loader are registered below; its call and cursor are values.
            '../../ClientApi/{ChatClientApiController,ChatClientNotificationsController,ChatClientFilesController,ChatClientChannelsController,ChatClientDirectController,ChatClientCardsController,ChatClientSearchController,ChatClientMessageToolsController,ChatClientForwardController,ChatClientPersonController,ChatClientLinksController,ChatClientSupportController,ChatClientSupportAgentController,ChatClientApiRouteLoader,ChatClientCall,ChatClientCursor}.php',
        ]);
    // REQ-SF-004 rule 7: controllers are NOT autoconfigured. On Symfony >= 7.3 autoconfiguration tags every #[Route]
    // class with routing.controller, and the host's default `routing.controllers` import would then register the chat
    // routes without the documented routes.php import (no prefix). Tags are explicit instead.
    $services->load('Nowo\\ChatKitBundle\\Controller\\', '../../Controller/')
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->tag('container.service_subscriber');
    // 2.4: the client API v1. Same rule as the controllers above (no autoconfiguration: its routes come only through the
    // `nowo_chat_kit_client_api` import, under client_api.prefix, and only while a principal resolver is configured).
    $services->set(ChatClientApiController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$realtimeEvents', param('nowo_chat_kit.realtime_events'))
        // 2.5: what `me` lists as reactions (the accepted ones; the configured ones are the quick row).
        ->arg('$acceptedReactions', param('nowo_chat_kit.accepted_reactions'))
        // 2.50 (CK-REACTION-TONES): `me.reactions.skinTones` / `toneable` and the reaction route's rule.
        ->arg('$skinTones', param('nowo_chat_kit.reaction_skin_tones'))
        ->arg('$quickReactions', param('nowo_chat_kit.reactions'))
        // 2.14: `me.features.links`, the same value the links route uses.
        ->arg('$linksTab', param('nowo_chat_kit.client_api.links_tab'))
        // 2.34: `me.limits.typingPerMinute`.
        ->arg('$typingPerMinute', param('nowo_chat_kit.limits.typing_per_minute'))
        // 2.35: `me.features.hostEntries` (client_api.host_entries, off by default).
        ->arg('$hostEntries', param('nowo_chat_kit.client_api.host_entries'))
        // `me.features.linkPreviews` (client_api.link_previews, off by default).
        ->arg('$linkPreviewsEnabled', param('nowo_chat_kit.client_api.link_previews'))
        // 2.36: `me.features.support` (client_api.support, off by default).
        ->arg('$support', param('nowo_chat_kit.client_api.support'))
        // 2.37: `me.features.supportInbox` (client_api.support_agents, off by default).
        ->arg('$supportAgents', param('nowo_chat_kit.client_api.support_agents'));
    // 2.11: notification previews and the desktop heartbeat (same rule: routes only through the client API import).
    $services->set(ChatClientNotificationsController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$events', service('event_dispatcher')->nullOnInvalid());
    // 2.12 (spec 008): files, links and link cards (same rule: routes only through the client API import).
    $services->set(ChatClientFilesController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$linksTab', param('nowo_chat_kit.client_api.links_tab'));
    // 2.19 (spec 010): ChatKit-owned channels (same rule: routes only through the client API import).
    $services->set(ChatClientChannelsController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$maxRules', param('nowo_chat_kit.channels.max_rules_per_request'));
    // 2.28: people and direct conversations (same rule: routes only through the client API import). In a context they need
    // the application's ChatContextDirectoryInterface alias (none by default: 404), without one client_api.contacts.
    $services->set(ChatClientDirectController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    $services->set(ChatClientApiRouteLoader::class)
        ->autoconfigure(false)
        ->args([param('nowo_chat_kit.client_api.enabled'), param('nowo_chat_kit.client_api.prefix')])
        ->tag('routing.loader');
    // The resolver, the context policy and the token revoker are set by the extension (client_api.principal_resolver /
    // context_policy / token_revoker).
    $services->get(ChatClientApiGuard::class)
        ->arg('$ipLimiter', service('limiter.nowo_chat_client_ip'))
        ->arg('$tokenLimiter', service('limiter.nowo_chat_client_token'))
        ->arg('$readLimiter', service('limiter.nowo_chat_read'))
        ->arg('$actionLimiter', service('limiter.nowo_chat_action'))
        ->arg('$contextHeader', param('nowo_chat_kit.client_api.context_header'))
        ->arg('$events', service('event_dispatcher')->nullOnInvalid())
        // 2.5: the write routes' budgets: per token, and the person's send budget shared with the web UI.
        ->arg('$writeLimiter', service('limiter.nowo_chat_client_write'))
        ->arg('$sendLimiter', service('limiter.nowo_chat_send'))
        // 2.11: budgets of their own for notification previews (per person) and desktop heartbeats (per token).
        ->arg('$previewLimiter', service('limiter.nowo_chat_client_preview'))
        ->arg('$presenceLimiter', service('limiter.nowo_chat_client_presence'))
        // 2.28: people searches (per person).
        ->arg('$contactsLimiter', service('limiter.nowo_chat_client_contacts'))
        // 2.31: message searches (per person, the web search's own budget).
        ->arg('$searchLimiter', service('limiter.nowo_chat_search'))
        // 2.38 (spec 023): the host's client feature policy (client_api.feature_policy; the default allows everything).
        ->arg('$features', service(ChatClientFeatureGate::class));
    // 2.38: the policy is set by the extension; the answer is kept per request only (kernel.reset by autoconfiguration).
    $services->get(ChatClientFeatureGate::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->get(ChatClientPeople::class)
        ->arg('$enabled', param('nowo_chat_kit.client_api.contacts'));
    // 2.30: card actions through the client API (off by default: client_api.card_actions).
    $services->get(ChatClientCards::class)
        ->arg('$switch', param('nowo_chat_kit.client_api.card_actions'));
    $services->set(ChatClientCardsController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    // 2.31: message search (same rule: routes only through the client API import; 404 while search.enabled is off).
    $services->set(ChatClientSearchController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    // 2.32: message tools (info, edit history, save, pins, links; same rule: routes only through the client API import).
    $services->set(ChatClientMessageToolsController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    // 2.33: forward and its targets (same rule).
    $services->set(ChatClientForwardController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    // 2.34: the person — status, automatic reply, settings, sidebar, quick replies, close all read, typing, buzz (same rule).
    $services->set(ChatClientPersonController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    // 2.35: pinned links, link previews and the host's composer actions and menu entries (same rule; the host entries
    // only with client_api.host_entries, the link previews only with client_api.link_previews, both off by default).
    $services->set(ChatClientLinksController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$hostEntries', param('nowo_chat_kit.client_api.host_entries'))
        ->arg('$linkPreviewsEnabled', param('nowo_chat_kit.client_api.link_previews'));
    // 2.36 (spec 021): the person's own support tickets (same rule; only with client_api.support, off by default).
    $services->set(ChatClientSupportController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$enabled', param('nowo_chat_kit.client_api.support'));
    // 2.37 (spec 022): the support agents' inbox (same rule; only with client_api.support_agents, off by default).
    $services->set(ChatClientSupportAgentController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
        ->arg('$enabled', param('nowo_chat_kit.client_api.support_agents'));
    $services->load('Nowo\\ChatKitBundle\\Repository\\', '../../Repository/')
        ->tag('doctrine.repository_service');

    // REQ-ORM-002: bundle tables, indexes and unique constraints follow `doctrine.table_name_prefix` and
    // `doctrine.table_prefix`.
    $services->get(TablePrefixListener::class)
        ->arg('$prefix', param('nowo_chat_kit.doctrine.table_prefix'))
        ->arg('$tableNamePrefix', param('nowo_chat_kit.doctrine.table_name_prefix'));
    // 1.24: `doctrine.user_reference` (the extension removes the listener in the default `relation` mode).
    // 1.28 (audit PV-L3): the look-alike warning and refusal carry a keyed hash of the reference, never the reference.
    $services->get(StringReferenceSchemaGuard::class)
        ->arg('$secret', param('kernel.secret'));
    $services->get(ChatUserReferences::class)
        ->arg('$mode', param('nowo_chat_kit.doctrine.user_reference'))
        // 1.27 (audit OJ-M1): `string` mode only (the extension removes the guard otherwise).
        ->arg('$guard', service(StringReferenceSchemaGuard::class)->nullOnInvalid());
    $services->get(UserReferenceListener::class)
        ->arg('$access', service_closure(ChatAccess::class))
        ->arg('$secret', param('kernel.secret'));
    // 1.26.3 (REQ-RUNTIME-002): the memos are cleared at every request / command / message boundary, not only by
    // `kernel.reset` (FrankenPHP worker with FRANKENPHP_RESET_KERNEL=false). The id-mode listener may be removed.
    // Lazy: only memos already built in this process are reset (IGNORE_ON_UNINITIALIZED_REFERENCE), so a request that
    // never touched the chat builds none of them.
    $services->get(ChatRequestBoundaryListener::class)
        ->arg('$memos', iterator([
            service(ChatReferences::class)->ignoreOnUninitialized(),
            service(ChatAvatars::class)->ignoreOnUninitialized(),
            // 1.29: the author badges of the request.
            service(ChatAuthorBadges::class)->ignoreOnUninitialized(),
            service(ChatUserSettingsRepository::class)->ignoreOnUninitialized(),
            service(UserReferenceListener::class)->ignoreOnUninitialized(),
            // 1.27.1 (audit AOY-M2): the schema pass of the `string` mode guard. One check per request instead of one
            // per query by user, and a database switched between two requests is checked again. May be removed.
            service(StringReferenceSchemaGuard::class)->ignoreOnUninitialized(),
            // 1.30: a shared manager closed by a failed chat write is replaced at the boundary (never mid-request).
            service(ChatKitTransactionRunner::SERVICE_ID)->ignoreOnUninitialized(),
            // 2.23.1: the channel rows and rules of the request (ChatKit-owned channels).
            service(ChatChannelRowMap::class)->ignoreOnUninitialized(),
            // 2.24: the host's web context of the request (kept on the request; kernel.reset by autoconfiguration).
            service(ChatWebContext::class)->ignoreOnUninitialized(),
            // 2.38 (spec 023): the client feature policy's answers of the request.
            service(ChatClientFeatureGate::class)->ignoreOnUninitialized(),
        ]));
    // 2.23.1: `kernel.reset` as well (FrankenPHP worker mode); the map also forgets a main request it was not filled in.
    $services->get(ChatChannelRowMap::class)->tag('kernel.reset', ['method' => 'reset']);
    // 1.34: the shared lock-conflict policy (409 by default); absent when the host did not register nowo-tech/transaction-doctrine's bundle (the listener then uses 409 + 1 s).
    $services->set(ChatApiExceptionListener::class)
        ->arg('$policy', service('nowo_transaction_doctrine.conflict_response_policy')->nullOnInvalid())
        ->arg('$requestIds', service(ChatClientRequestId::class));
    // 2.12 (spec 008): the host's correlation provider (nowo-tech/correlation-contract), when it registers one.
    $services->set(ChatClientRequestId::class)
        ->arg('$correlation', service('Nowo\\CorrelationContract\\CorrelationIdProviderInterface')->nullOnInvalid());
    if (interface_exists(ConflictResponseFormatterInterface::class)) {
        $services->set(ChatConflictResponseFormatter::class)->tag(ConflictResponseFormatterInterface::TAG);
    }
    // 1.30: ChatKit's runner. 2.0: always on ChatKit's private manager (PrivateEntityManagerReferencesPass moves the
    // manager and the registry onto it; the registry resolves the source manager's name to it).
    $services->set(ChatKitTransactionRunner::SERVICE_ID, ChatKitTransactionRunner::class)
        ->args([service(EntityManagerInterface::class), service('doctrine'), param(PrivateEntityManagerReferencesPass::SOURCE_PARAMETER), true, 1, service('logger')->nullOnInvalid()]);
    $services->alias(ChatChannelPort::class, NullChannelProvider::class);
    // 1.24: the application service as a port (decorate or replace the interface).
    $services->alias(ChatServiceInterface::class, ChatService::class);
    // 2.20 (CK-MCP-ORIGIN): the same services with a message origin (send, edit, thread reply).
    $services->alias(ChatServiceWithOriginInterface::class, ChatService::class);
    $services->alias(ChatMessagingWithOriginInterface::class, ChatMessaging::class);
    $services->alias(ChatMessageActionsWithOriginInterface::class, ChatMessageMenu::class);
    $services->alias(ChatMessageActionsWithBroadcastInterface::class, ChatMessageMenu::class);
    // 1.27: the same service by public uuid, answering with views (REQ-ARCH-001 rule 1; DDD hosts).
    $services->alias(ChatMessagingInterface::class, ChatMessaging::class);
    // 2.2 (DDD-host checklist B1/B7/B8): host query ports — read models, access by uuid and the support inbox by id.
    $services->alias(ChatQueryInterface::class, ChatQuery::class);
    $services->alias(ChatAccessInterface::class, ChatUuidAccess::class);
    $services->alias(ChatSupportInboxInterface::class, ChatSupportDesk::class);
    $services->get(ChatUuidAccess::class)
        ->arg('$linkChannelMembers', param('nowo_chat_kit.links.channel_members'))
        ->arg('$logger', service('logger')->nullOnInvalid());
    // 2.0: the host's Mentions page (list, count, mark read) through ChatKit's own manager.
    $services->alias(ChatMentionInboxInterface::class, ChatMentionInbox::class);
    // 2.19 (spec 010): ChatKit-owned channels for host code and MCP tools.
    $services->alias(ChatChannelsInterface::class, ChatChannels::class)->public();
    // 2.45 (Q-MG-20): history snapshots on their own interface, the same facade.
    $services->alias(ChatChannelHistoryInterface::class, ChatChannels::class)->public();
    // 2.47: the host's hide / unhide / discard / mark of imported direct conversations (no member actor).
    $services->alias(ChatImportedDirectChannelsInterface::class, ChatImportedDirectChannels::class)->public();
    // 2.11: notification previews (the host replaces the maximum's alias) and the desktop heartbeats.
    $services->alias(ChatNotificationPreviewsInterface::class, ChatNotificationPreviews::class)->public();
    $services->alias(ChatNotificationPreviewPolicyInterface::class, NoChatPreviewMaximum::class);
    $services->alias(ChatConversationContextInterface::class, NoChatConversationContext::class);
    $services->alias(ChatDesktopPresenceInterface::class, ChatDesktopPresence::class)->public();
    $services->get(ChatDesktopPresence::class)
        ->arg('$cache', service(PresenceCachePoolPass::ALIAS));
    // 1.35: the message menu by public uuid (DDD hosts).
    $services->alias(ChatMessageActionsInterface::class, ChatMessageMenu::class);
    // 2.8 (spec 260): the host tells open clients that a typed card changed (`message_updated`, after its commit).
    $services->alias(ChatCardUpdatesInterface::class, ChatCardUpdates::class);
    $services->get(ChatCardUpdates::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    // 2.16 (Beacon spec 275): bot cards (the configured bots, the host's per-conversation identities) and the card
    // actions run by the host's handlers.
    $services->alias(ChatBotCardsInterface::class, ChatBotCards::class);
    $services->get(ChatBots::class)
        ->arg('$bots', param('nowo_chat_kit.bots'))
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->get(ChatCardActions::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    // 1.24: who the signed-in user is in the chat (default: the security user when it implements ChatUserInterface).
    $services->alias(ChatCurrentUserPort::class, SecurityChatUserResolver::class);
    $services->alias(ChatPushSenderInterface::class, NullChatPushSender::class);
    $services->alias(ChatLinkPreviewProviderInterface::class, NullLinkPreviewProvider::class);
    $services->alias(ChatDigestSenderInterface::class, NullChatDigestSender::class);
    // 1.31: retention days read at run time; the application aliases the interface to its own provider. 2.14: the
    // default answers from the settings port (null with the configured provider: the configured retention_days applies).
    $services->alias(RetentionPolicyProviderInterface::class, ChatKitConfigRetentionPolicyProvider::class);
    $services->alias(ChatSupportTopicProviderInterface::class, ConfiguredSupportTopicProvider::class);
    // 1.16: profile pictures; the application aliases the interface to its own resolver.
    $services->alias(ChatAvatarUrlResolverInterface::class, NullChatAvatarUrlResolver::class);
    // 1.29 (Beacon spec 234): author badges; the application aliases the interface to its own provider.
    $services->alias(ChatAuthorBadgeProviderInterface::class, NoChatAuthorBadges::class);
    // 1.36: the forward veto (allows what ChatKit's checks allow) and who else reads edit history (nobody).
    $services->alias(ChatForwardPolicyInterface::class, AllowAllChatForwardPolicy::class);
    $services->alias(ChatHistoryPolicyInterface::class, NoChatHistoryReaders::class);
    // 2.18: the client API's `webUrl` (default: none); the application aliases the interface to its own resolver.
    $services->alias(ChatWebUrlResolverInterface::class, NullChatWebUrlResolver::class);
    $services->get(ChatWebUrls::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->set(NullChatRealtime::class);
    if (interface_exists(HubInterface::class)) {
        $services->alias(ChatRealtimePort::class, MercureChatRealtime::class);
    } else {
        $services->remove(MercureChatRealtime::class);
        $services->alias(ChatRealtimePort::class, NullChatRealtime::class);
    }

    $services->get(ChatPresence::class)
        ->arg('$cache', service('nowo_chat_kit.cache'))
        ->arg('$ttl', param('nowo_chat_kit.presence_ttl'));
    $services->get(ChatRecipients::class)
        ->arg('$cache', service('nowo_chat_kit.cache'));
    // #[AsMessageHandler] on the two dispatchers is read through autoconfiguration only when symfony/messenger is
    // installed: without it the attribute class does not exist (ChatNotifier then calls the push dispatcher inline).
    $messenger = interface_exists(MessageBusInterface::class);
    $services->get(ChatPushDispatcher::class)
        ->autoconfigure($messenger)
        ->arg('$urlTemplate', param('nowo_chat_kit.push_url'))
        ->arg('$icon', param('nowo_chat_kit.push_icon'))
        ->arg('$preview', param('nowo_chat_kit.push_preview'))
        // 2.11: ids-only payloads, and no Web Push while the person's desktop client shows notifications.
        ->arg('$payloadMode', param('nowo_chat_kit.push_payload'))
        ->arg('$desktopDedupe', param('nowo_chat_kit.push_desktop_dedupe'));
    $bus = $messenger ? service('messenger.default_bus')->nullOnInvalid() : null;
    $services->get(ChatNotifier::class)
        ->arg('$pushEnabled', param('nowo_chat_kit.push'))
        // 2.4 (Q-BD-13): `ids` keeps message bodies off the hub.
        ->arg('$realtimeEvents', param('nowo_chat_kit.realtime_events'))
        ->arg('$bus', $bus)
        ->arg('$digest', service(ChatDigestScheduler::class));
    $services->get(ChatDigestScheduler::class)
        ->arg('$cache', service('nowo_chat_kit.cache'))
        ->arg('$bus', $bus)
        ->arg('$enabled', param('nowo_chat_kit.digest.enabled'))
        ->arg('$delayMinutes', param('nowo_chat_kit.digest.delay_minutes'));
    $services->get(ChatDigestDispatcher::class)
        ->autoconfigure($messenger)
        ->arg('$cache', service('nowo_chat_kit.cache'))
        ->arg('$urlTemplate', param('nowo_chat_kit.push_url'))
        ->arg('$intervalMinutes', param('nowo_chat_kit.digest.interval_minutes'));
    $services->get(ChatAutoReplier::class)
        ->arg('$intervalHours', param('nowo_chat_kit.auto_reply_interval_hours'));
    // 1.24: @channel / @here budget per writer (no limiter without framework.rate_limiter: no budget).
    $services->get(ChatMentions::class)
        ->arg('$mentionAllLimiter', service('limiter.nowo_chat_mention_all')->nullOnInvalid());
    // 1.35: read times of message info, and the message menu's actions (save, unread, info).
    $services->get(ChatReadTimes::class)
        ->arg('$messageInfo', param('nowo_chat_kit.message_menu.message_info'));
    // 1.36: forward, threads and edit history (flags and limits).
    $services->get(ChatMenuOptions::class)
        ->arg('$forward', param('nowo_chat_kit.message_menu.forward'))
        ->arg('$threads', param('nowo_chat_kit.message_menu.threads'))
        ->arg('$editHistory', param('nowo_chat_kit.message_menu.edit_history'));
    $services->get(ChatMessageActions::class)
        ->arg('$save', param('nowo_chat_kit.message_menu.save'))
        ->arg('$markUnread', param('nowo_chat_kit.message_menu.mark_unread'));
    // 2.18.1: `channels.create_on_list` (the lists create the missing channel rows).
    $services->get(ChatChannelConversations::class)
        ->arg('$createOnList', param('nowo_chat_kit.channels.create_on_list'));
    $services->get(ChatService::class)
        ->arg('$reactions', param('nowo_chat_kit.accepted_reactions'))
        ->arg('$skinTones', param('nowo_chat_kit.reaction_skin_tones'))
        ->arg('$maxPins', param('nowo_chat_kit.max_pins'));
    // 1.19: links (pinned links, link cards, the Links panel).
    $services->get(ChatLinkUrls::class)
        ->arg('$providers', param('nowo_chat_kit.links.providers'))
        ->arg('$allowHttp', param('nowo_chat_kit.links.allow_http'));
    $services->get(ChatLinks::class)
        ->arg('$maxPinned', param('nowo_chat_kit.links.max_pinned'))
        ->arg('$enabled', param('nowo_chat_kit.links.enabled'))
        ->arg('$channelMembers', param('nowo_chat_kit.links.channel_members'));
    $services->get(ChatDockExtension::class)
        ->arg('$reactions', param('nowo_chat_kit.reactions'))
        ->arg('$iconSet', param('nowo_chat_kit.icon_set'))
        ->arg('$icons', param('nowo_chat_kit.icons'))
        ->arg('$iconRenderer', service(IconRendererInterface::class)->nullOnInvalid())
        ->arg('$supportEmojis', param('nowo_chat_kit.support.emojis'))
        ->arg('$autoAwayMinutes', param('nowo_chat_kit.auto_away_minutes'))
        ->arg('$statusPresets', param('nowo_chat_kit.status_presets'))
        ->arg('$dock', param('nowo_chat_kit.dock'))
        ->arg('$channelsUrl', param('nowo_chat_kit.web_ui.channels_url'))
        ->arg('$openRecent', param('nowo_chat_kit.web_ui.page.open_recent'))
        ->arg('$dockSidebar', param('nowo_chat_kit.web_ui.dock.sidebar_sections'))
        ->arg('$dialogRuntime', param('nowo_chat_kit.web_ui.dock.dialog_runtime'))
        ->arg('$packages', service('assets.packages')->nullOnInvalid())
        ->arg('$messageContextMenu', param('nowo_chat_kit.web_ui.message_context_menu'))
        ->arg('$messageMenu', param('nowo_chat_kit.message_menu'))
        ->arg('$searchDockEntry', param('nowo_chat_kit.search.dock_link'))
        ->arg('$searchConversationEntry', param('nowo_chat_kit.search.conversation_link'))
        // 2.20 (CK-MCP-ORIGIN): the "via agent" badge labels.
        ->arg('$originLabels', param('nowo_chat_kit.origins.labels'))
        // 2.26 (CK-SLACK-SIDEBAR).
        ->arg('$listOptions', param('nowo_chat_kit.web_ui.list'))
        ->arg('$sidebarOptions', param('nowo_chat_kit.web_ui.sidebar'))
        ->arg('$emptyState', param('nowo_chat_kit.web_ui.page.empty_state'))
        ->arg('$exploreFilterBar', param('nowo_chat_kit.web_ui.explore.filter_bar'));
    // 1.25: the host sections of the sidebar (UX icon names rendered with the dock's icon set).
    $services->get(ChatSidebar::class)
        ->arg('$iconRenderer', service(IconRendererInterface::class)->nullOnInvalid())
        ->arg('$iconSet', param('nowo_chat_kit.icon_set'))
        // 2.26: the viewer's stored folds and the section counts.
        ->arg('$stateStorage', param('nowo_chat_kit.web_ui.sidebar.state_storage'))
        ->arg('$sectionCounts', param('nowo_chat_kit.web_ui.sidebar.section_counts'));
    // 1.37: message search (`search`); the retention window is the purge's.
    $services->get(ChatMessageSearchSql::class)
        ->arg('$fulltext', param('nowo_chat_kit.search.fulltext'))
        ->arg('$postgresConfig', param('nowo_chat_kit.search.postgresql_config'))
        ->arg('$mysqlMinTokenLength', param('nowo_chat_kit.search.mysql_min_token_length'));
    $services->get(ChatSearchIndex::class)
        ->arg('$postgresConfig', param('nowo_chat_kit.search.postgresql_config'))
        ->arg('$tablePrefix', param('nowo_chat_kit.doctrine.table_prefix'))
        ->arg('$tableNamePrefix', param('nowo_chat_kit.doctrine.table_name_prefix'));
    $services->get(ChatMessageSearch::class)
        ->arg('$enabled', param('nowo_chat_kit.search.enabled'))
        ->arg('$minQueryLength', param('nowo_chat_kit.search.min_query_length'))
        ->arg('$maxQueryLength', param('nowo_chat_kit.search.max_query_length'))
        ->arg('$pageSize', param('nowo_chat_kit.search.page_size'))
        ->arg('$retentionDays', param('nowo_chat_kit.retention_days'))
        ->arg('$retention', service(RetentionPolicyProviderInterface::class))
        ->arg('$logger', service('logger')->nullOnInvalid());
    // 2.51 (spec 028): the host's optional hold service; without the alias nothing is ever held.
    $services->get(ChatPurgeHolds::class)
        ->arg('$host', service(ChatPurgeHoldInterface::class)->nullOnInvalid())
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->alias(ChatHeldContentInterface::class, ChatHeldContent::class)->public();
    $services->get(ChatConversationPurger::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->get(ChatChannelTrash::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->get(ChatPurgeCommand::class)
        ->arg('$retentionDays', param('nowo_chat_kit.retention_days'))
        ->arg('$retention', service(RetentionPolicyProviderInterface::class));
    // 2.25 (spec 011): the import facade (host code only); the extension wires the policy and the limits.
    $services->alias(ChatImportInterface::class, ChatImporter::class)->public();
    // 2.45 (Q-MG-20): the merge / replace steps on their own interface (no BC break of ChatImportInterface).
    $services->alias(ChatImportChannelAdvanceInterface::class, ChatImporter::class)->public();
    $services->get(ChatImportHistory::class)
        ->arg('$maxPins', param('nowo_chat_kit.max_pins'));
    $services->alias(ChatGuestAuthorsInterface::class, ChatGuestAuthors::class)->public();
    // 2.46: host links of the dock's Channel settings (a failing provider is logged and skipped).
    $services->get(ChatChannelSettingsLinks::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->get(ChatImporter::class)
        ->arg('$maxPins', param('nowo_chat_kit.max_pins'));
    $services->get(ChatImportSweeper::class)
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->get(ChatImportChunkWriter::class)
        ->arg('$reactions', param('nowo_chat_kit.accepted_reactions'))
        ->arg('$skinTones', param('nowo_chat_kit.reaction_skin_tones'))
        ->arg('$retentionDays', param('nowo_chat_kit.retention_days'))
        ->arg('$retention', service(RetentionPolicyProviderInterface::class))
        ->arg('$logger', service('logger')->nullOnInvalid());
};
