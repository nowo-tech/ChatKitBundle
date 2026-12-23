<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Support;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Event\SupportTicketCreatedEvent;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function assert;
use function count;

/**
 * 2.36 (spec 021, Q4 / Q5): ChatSupportTickets decides on the ticket's row read again under its lock, not on the
 * entity the request loaded before another request committed (two devices, the dock and a client, an agent). The other
 * request is played here by a write behind the entity manager's back.
 */
final class ChatSupportTicketsStaleRowTest extends DatabaseTestCase
{
    public function testADraftOpenedMeanwhileIsNotOpenedTwice(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ana     = $this->user('Ana');
        $draft   = $tickets->open($ana);
        $created = 0;
        $events  = $this->kernel->getContainer()->get('event_dispatcher');
        assert($events instanceof EventDispatcherInterface);
        $events->addListener(SupportTicketCreatedEvent::class, static function () use (&$created): void {
            ++$created;
        });
        // Another request opened it (number 7, incident) while this one held the draft as it was.
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_conversation SET ticket_number = 7, ticket_topic = 'incident', support_status = 'open' WHERE id = ?", [$draft->getId()]);
        self::assertTrue($draft->isSupportDraft(), 'the request\'s copy is stale');

        self::assertSame([], $tickets->chooseTopic($ana, $draft, 'billing'));
        self::assertSame([7, 'incident'], [$draft->getTicketNumber(), $draft->getTicketTopic()], 'the row read under the lock');
        self::assertSame(0, $created);
        self::assertSame(0, $this->lines($draft));
    }

    public function testATicketClosedMeanwhileIsNotReopenedOrContinued(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ana     = $this->user('Ana');
        $agent   = $this->user('Agent Bea');
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $tickets->changeStatus($agent, $ticket, SupportStatus::Resolved, true);
        $lines = $this->lines($ticket);
        $id    = $ticket->getId();

        foreach ([false, true, 'resume'] as $attempt) {
            // This request holds the ticket resolved; an agent closes it before the request writes.
            $this->em->getConnection()->executeStatement("UPDATE nowo_chat_conversation SET support_status = 'resolved', closed_at = NULL WHERE id = ?", [$id]);
            $this->em->clear();
            $stale = $this->em->find(ChatConversation::class, $id) ?? self::fail('ticket');
            $this->em->getConnection()->executeStatement("UPDATE nowo_chat_conversation SET support_status = 'closed', closed_at = resolved_at WHERE id = ?", [$id]);
            $owner = $stale->getSupportOwner() ?? self::fail('owner');
            try {
                match ($attempt) {
                    false    => $tickets->changeStatus($owner, $stale, SupportStatus::Open, false),
                    true     => $tickets->changeStatus($owner, $stale, SupportStatus::Open, false, static fn (): bool => true, static function (): void {}),
                    'resume' => $tickets->resume($owner, $stale),
                };
                self::fail('a closed ticket is read-only');
            } catch (InvalidArgumentException $refused) {
                self::assertSame('read_only', $refused->getMessage());
            }
        }
        $this->em->clear();
        $stored = $this->em->find(ChatConversation::class, $id) ?? self::fail('ticket');
        self::assertSame(SupportStatus::Closed, $stored->getSupportStatus());
        self::assertSame($lines, $this->lines($stored), 'no line was posted');
    }

    public function testAStatusAlreadySetMeanwhileIsNotSetAgain(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ana     = $this->user('Ana');
        $agent   = $this->user('Agent Bea');
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $tickets->changeStatus($agent, $ticket, SupportStatus::Resolved, true);
        $lines = $this->lines($ticket);
        // Reopened on another device meanwhile.
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_conversation SET support_status = 'open', resolved_at = NULL WHERE id = ?", [$ticket->getId()]);

        self::assertFalse($tickets->changeStatus($ana, $ticket, SupportStatus::Open, false));
        self::assertSame($lines, $this->lines($ticket));
    }

    /**
     * Audit ZOY-L1: "continue" with a draft another device opened as a ticket meanwhile moves none of that ticket's
     * messages; the ticket asked for is continued as with no draft.
     */
    public function testADraftOpenedMeanwhileKeepsItsMessagesOnResume(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $chat    = $this->get(ChatServiceInterface::class);
        $ana     = $this->user('Ana');
        $agent   = $this->user('Agent Bea');
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $tickets->changeStatus($agent, $ticket, SupportStatus::Resolved, true);
        $draft = $tickets->open($ana);
        self::assertTrue($draft->isSupportDraft());
        self::assertNotSame($ticket->getId(), $draft->getId());
        $chat->send($ana, $draft, 'typed before answering');
        self::assertSame(1, $this->lines($draft));
        // The other device chose a topic of the draft (number 9) while this request held it as a draft.
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_conversation SET ticket_number = 9, ticket_topic = 'incident', support_status = 'open' WHERE id = ?", [$draft->getId()]);
        self::assertTrue($draft->isSupportDraft(), 'the request\'s copy is stale');
        $before = $this->lines($ticket);

        $tickets->resume($ana, $ticket, $draft);

        $this->em->clear();
        $opened    = $this->em->find(ChatConversation::class, $draft->getId()) ?? self::fail('draft');
        $continued = $this->em->find(ChatConversation::class, $ticket->getId()) ?? self::fail('ticket');
        self::assertSame(1, $this->lines($opened), 'the other ticket keeps its messages');
        self::assertSame($before + 1, $this->lines($continued), 'only the "continued" line');
        self::assertSame(SupportStatus::Open, $continued->getSupportStatus());
    }

    private function lines(ChatConversation $conversation): int
    {
        return count($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation->getId()]));
    }
}
