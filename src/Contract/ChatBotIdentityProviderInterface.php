<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatBotIdentity;

/**
 * 2.16 (Beacon spec 275, optional): the author identity of a bot per conversation, so one bot key reads differently per
 * tenant ("Acme alerts" in Acme's channels). Tag `nowo_chat_kit.bot_identity_provider` (autoconfigured); the first
 * provider that answers wins, and without an answer the configured `nowo_chat_kit.bots.<key>` name and avatar apply.
 *
 * - Only bots declared under `nowo_chat_kit.bots` exist: a provider can rename one, never create one (an answer with
 *   another key is ignored).
 * - Asked once per post, outside ChatKit's transaction. Keep no per-request state (FrankenPHP worker mode).
 * - A provider that throws is logged (class name only) and skipped.
 */
interface ChatBotIdentityProviderInterface
{
    /** Service tag of bot identity providers. */
    public const string TAG = 'nowo_chat_kit.bot_identity_provider';

    /**
     * The identity of the bot in this conversation; null keeps the configured one.
     *
     * @param string $botKey A key of `nowo_chat_kit.bots`
     * @param string $conversationUuid Public uuid of the conversation the card goes to
     * @param string|null $channelKey Its application channel key (channels only; the host maps it to its tenant)
     */
    public function identity(string $botKey, string $conversationUuid, ?string $channelKey): ?ChatBotIdentity;
}
