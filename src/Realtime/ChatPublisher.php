<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Realtime;

use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatRealtimePort;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommit;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Pushes one chat event to the private topics of the given users. Publishing never breaks the request (the
 * clients' catch-up covers a lost event); payloads never carry viewer-specific data.
 */
final readonly class ChatPublisher
{
    /**
     * Builds the publisher from the realtime transport and a logger for failed publishes.
     *
     * @param ChatRealtimePort $realtime The transport (Mercure or null)
     * @param LoggerInterface $logger Receives a warning when a publish fails
     * @param ChatAfterCommit|null $afterCommit 2.20 (`defer_side_effects_to_commit`): inside an application's transaction
     *                                          the publish waits for its commit (dropped on a rollback); null publishes now
     */
    public function __construct(
        private ChatRealtimePort $realtime,
        private LoggerInterface $logger = new NullLogger(),
        private ?ChatAfterCommit $afterCommit = null,
    ) {
    }

    /**
     * Publishes the event to the recipients' private topics; failures are logged, never thrown.
     *
     * @param string $type Event type (`message`, `read`, `typing` …)
     * @param array<string, mixed> $payload Viewer-neutral event data
     * @param list<ChatUserInterface> $recipients Users who receive the event
     */
    public function publish(string $type, array $payload, array $recipients): void
    {
        if ($recipients === [] || !$this->realtime->isEnabled()) {
            return;
        }
        $topics = array_values(array_unique(array_map(
            static fn (ChatUserInterface $user): string => ChatTopics::forUser($user->getChatPublicId()),
            $recipients,
        )));
        $publish = function () use ($topics, $type, $payload): void {
            try {
                $this->realtime->publish($topics, ['type' => $type] + $payload);
            } catch (Throwable $exception) {
                $this->logger->warning('Realtime publish failed for a chat event.', ['type' => $type, 'exception' => $exception]);
            }
        };
        if ($this->afterCommit instanceof ChatAfterCommit) {
            $this->afterCommit->defer($publish);

            return;
        }
        $publish();
    }
}
