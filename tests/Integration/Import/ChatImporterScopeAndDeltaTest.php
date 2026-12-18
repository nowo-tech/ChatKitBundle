<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_filter;
use function array_values;

/**
 * 2.25 (spec 011): the run's scope bounds every person the source names (audit ZMP-L2), a delta never undoes what the
 * channel's admins changed (ZMP-L3), and a channel's creation time follows the message bounds (ZMP-L8).
 */
final class ChatImporterScopeAndDeltaTest extends ImportTestCase
{
    public function testPeopleOutsideTheRunsScopeAreNeverWritten(): void
    {
        $ana      = $this->user('Ana');
        $stranger = $this->user('Stranger');
        $run      = $this->begin($ana);
        $view     = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'general', null, createdBy: $stranger));
        self::assertNull($this->row($view->channelKey)->getCreatedBy(), 'an out-of-scope creator is not kept');

        $chunk = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::user($stranger), 'From outside', self::at(1)),
            new ChatImportMessage('2', ChatImportAuthor::user($ana), 'Pinned by outside', self::at(2), pinned: true, pinnedBy: $stranger, reactions: [new ChatImportReaction($this->emoji(), [$stranger, $ana])]),
        ]);

        self::assertSame(1, $chunk->imported);
        self::assertSame('unknown_author', $chunk->skipped[0]['reason'] ?? null);
        self::assertSame([1, 0, 1, 1], [$chunk->count('pinsDropped'), $chunk->count('pins'), $chunk->count('reactorsDropped'), $chunk->count('reactions')]);
        $this->em->clear();
        $message = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'Pinned by outside']);
        self::assertInstanceOf(ChatMessage::class, $message);
        self::assertNull($message->getPinnedAt());
        self::assertSame(1, $this->em->getRepository(ChatReaction::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count(['body' => 'From outside']));
    }

    public function testADeltaKeepsTheChannelsVisibilityAndItsRemovedPeopleOut(): void
    {
        $ana  = $this->user('Ana');
        $bob  = $this->user('Bob');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($bob)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        // The channel's admins make it private and remove Bob after the import.
        $row = $this->row($view->channelKey);
        $row->changeVisibility(ChatChannelVisibility::Private, new DateTimeImmutable());
        foreach ($this->get(ChatChannelRuleRepository::class)->rulesOf($row) as $rule) {
            $this->em->remove($rule);
        }
        $this->em->flush();

        $delta = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($delta, new ChatImportChannel('other_chat:T1:C1', 'general', 'The topic', ChatChannelVisibility::Public, [new ChatImportMember($bob)]));

        $row = $this->row($view->channelKey);
        self::assertSame(ChatChannelVisibility::Private, $row->getVisibility(), 'never public again');
        self::assertSame([], array_values(array_filter($this->get(ChatChannelRuleRepository::class)->rulesOf($row), static fn (ChatChannelRule $rule): bool => $rule->isPerson())), 'a removed person stays out');
    }

    public function testAChannelCreationTimeOutOfBoundsIsAnImportError(): void
    {
        $run = $this->begin($this->user('Ana'));
        foreach (['1999-12-31 23:59:59', '+1 day', '9999-12-31 23:59:59'] as $time) {
            try {
                $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'general', null, createdAt: new DateTimeImmutable($time)));
                self::fail($time);
            } catch (ChatImportException $refused) {
                self::assertSame(ChatImportException::INVALID_TIMESTAMP, $refused->reason);
            }
        }
        self::assertSame('general', $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'general', null, createdAt: new DateTimeImmutable('2001-01-01')))->name);
    }

    private function emoji(): string
    {
        /** @var list<string> $accepted */
        $accepted = $this->kernel->getContainer()->getParameter('nowo_chat_kit.accepted_reactions');

        return $accepted[0];
    }
}
