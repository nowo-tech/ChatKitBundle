<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Contract\ChatClientFeaturePolicyInterface;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

use function array_key_exists;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * 2.38 (spec 023): the host's client feature policy (ChatClientFeaturePolicyInterface), asked once per request and
 * person and context, and the feature each client API route needs ({@see self::ROUTE_FEATURES}).
 *
 * The answer is kept for the request only: in a map keyed by the Request object (an entry goes with its request) and
 * emptied by reset() (`kernel.reset`: FrankenPHP worker mode with the kernel kept between requests). It is never kept
 * across requests. A policy that throws is logged and answers null (the guard refuses the request: fail closed).
 *
 * @internal
 */
final class ChatClientFeatureGate implements ResetInterface
{
    /** The client API route name prefix. */
    public const string ROUTE_PREFIX = 'nowo_chat_api_v1_';

    /** The routes every person may call whatever the policy (`''`): the caller, the lists and the messages. */
    public const string BASE = '';

    /**
     * The feature of every client API route (route name without {@see self::ROUTE_PREFIX}). A route that is not listed
     * is refused whenever the policy restricts anything (fail closed).
     */
    public const array ROUTE_FEATURES = [
        'me'                        => self::BASE,
        'conversations'             => self::BASE,
        'conversation'              => self::BASE,
        'messages'                  => self::BASE,
        'message'                   => self::BASE,
        'logout'                    => self::BASE,
        'read'                      => 'readMarks',
        'unread'                    => 'markUnread',
        'thread_read'               => 'threadRead',
        'thread'                    => 'threads',
        'mute'                      => 'mute',
        'close'                     => 'close',
        'members'                   => 'members',
        'references'                => 'references',
        'mentions'                  => 'mentions',
        'realtime'                  => 'realtime',
        'send'                      => 'send',
        'thread_reply'              => 'threadReply',
        'reaction'                  => 'reactions',
        'edit'                      => 'editOwn',
        'delete'                    => 'deleteOwn',
        'attachment_upload'         => 'attachments',
        'attachment_drafts'         => 'attachments',
        'attachment'                => 'attachments',
        'attachment_remove'         => 'attachments',
        'file'                      => 'attachments',
        'card'                      => 'cards',
        'card_action_options'       => 'cardActions',
        'card_action'               => 'cardActions',
        'channel_scopes'            => 'channelCreate',
        'channel_create'            => 'channelCreate',
        'channel_explore'           => 'channelExplore',
        'channel_join'              => 'channelExplore',
        'channel'                   => 'channelManagement',
        'channel_update'            => 'channelManagement',
        'channel_archive'           => 'channelManagement',
        'channel_leave'             => 'channelManagement',
        'channel_members'           => 'channelManagement',
        'channel_members_add'       => 'channelManagement',
        'channel_member_remove'     => 'channelManagement',
        'channel_member_role'       => 'channelManagement',
        'channel_people'            => 'channelManagement',
        'channel_groups'            => 'channelManagement',
        'contacts'                  => 'contacts',
        'open_direct'               => 'openDirect',
        'files'                     => 'filesTab',
        'links'                     => 'links',
        'unfurls'                   => 'unfurls',
        'unfurls_remove'            => 'unfurlRemove',
        'forward_targets'           => 'forward',
        'message_forward'           => 'forward',
        'pinned_links'              => 'pinnedLinks',
        'pinned_link_add'           => 'pinnedLinkWrite',
        'pinned_link_edit'          => 'pinnedLinkWrite',
        'pinned_link_remove'        => 'pinnedLinkWrite',
        'link_previews'             => 'linkPreviews',
        'host_entries'              => 'hostEntries',
        'message_info'              => 'messageInfo',
        'message_revisions'         => 'editHistory',
        'message_save'              => 'save',
        'saved'                     => 'saved',
        'pins'                      => 'pins',
        'message_pin'               => 'pin',
        'message_link'              => 'messageLinks',
        'link_resolve'              => 'messageLinks',
        'notification_preview'      => 'notificationPreviews',
        'desktop_presence'          => 'desktopPresence',
        'person'                    => 'person',
        'person_status'             => 'status',
        'person_auto_reply'         => 'autoReply',
        'person_settings'           => 'settings',
        'person_sidebar'            => 'sidebarState',
        'person_quick_replies'      => 'quickReplies',
        'person_quick_reply_add'    => 'quickReplyWrite',
        'person_quick_reply_edit'   => 'quickReplyWrite',
        'person_quick_reply_remove' => 'quickReplyWrite',
        'close_read'                => 'closeRead',
        'typing'                    => 'typing',
        'buzz'                      => 'buzz',
        'search_messages'           => 'search',
        'support_inbox'             => 'supportInbox',
        'support_inbox_ticket'      => 'supportInbox',
        'support_agents'            => 'supportInbox',
        'support_inbox_status'      => 'supportInboxWrite',
        'support_inbox_assign'      => 'supportInboxWrite',
        'support_inbox_topic'       => 'supportInboxWrite',
        'support_topics'            => 'support',
        'support_tickets'           => 'support',
        'support_open'              => 'supportWrite',
        'support_topic'             => 'supportWrite',
        'support_resume'            => 'supportWrite',
        'support_status'            => 'supportWrite',
    ];

    /** @var WeakMap<Request, array<string, ChatClientFeatures|null>> */
    private WeakMap $memo;

    /**
     * @param ChatClientFeaturePolicyInterface|null $policy The host's policy; null: every feature (no policy)
     * @param LoggerInterface|null $logger Where a policy that throws is reported
     */
    public function __construct(
        private readonly ?ChatClientFeaturePolicyInterface $policy = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->memo = new WeakMap();
    }

    /**
     * The feature a route needs: {@see self::BASE} for the base routes, null for a route this map does not know.
     *
     * @param mixed $route The `_route` request attribute
     *
     * @return string|null The feature
     */
    public static function featureOf(mixed $route): ?string
    {
        if (!is_string($route) || !str_starts_with($route, self::ROUTE_PREFIX)) {
            return null;
        }
        $name = substr($route, strlen(self::ROUTE_PREFIX));

        return self::ROUTE_FEATURES[$name] ?? null;
    }

    /**
     * The person's features in the context for this request: the policy's answer, asked once per request, person and
     * context. Null when the policy threw (logged; the caller refuses the request).
     *
     * @param Request $request The request (the memo's key)
     * @param ChatClientPrincipal $principal The caller
     * @param string|null $contextKey The request's context
     *
     * @return ChatClientFeatures|null The answer; null: the policy failed
     */
    public function resolve(Request $request, ChatClientPrincipal $principal, ?string $contextKey): ?ChatClientFeatures
    {
        $policy = $this->policy;
        if (!$policy instanceof ChatClientFeaturePolicyInterface) {
            return ChatClientFeatures::all();
        }
        $key  = $principal->tokenId . "\0" . $principal->user->getChatPublicId() . "\0" . ($contextKey ?? '');
        $seen = $this->memo[$request] ?? [];
        if (array_key_exists($key, $seen)) {
            return $seen[$key];
        }
        try {
            $answer = $policy->featuresFor($principal, $contextKey);
        } catch (Throwable $exception) {
            // Fail closed: the request is refused. Only the policy's class and the exception (never the token).
            $this->logger?->error('Chat client feature policy {policy} failed: {message}', ['policy' => $policy::class, 'message' => $exception->getMessage(), 'exception' => $exception]);
            $answer = null;
        }
        $seen[$key]           = $answer;
        $this->memo[$request] = $seen;

        return $answer;
    }

    /**
     * Forgets every request's answer (`kernel.reset`).
     */
    public function reset(): void
    {
        $this->memo = new WeakMap();
    }
}
