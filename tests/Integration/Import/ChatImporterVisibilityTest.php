<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatGuestAuthorsInterface;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatGuestErasedEvent;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

use function array_replace_recursive;

/**
 * 2.25 (spec 011): a channel being imported is nobody's; imported rows read as history (no unread, no edit, no
 * mark-unread), guests render with their source and can be exported and erased.
 */
final class ChatImporterVisibilityTest extends ImportTestCase
{
    protected function chatKitConfig(): array
    {
        return array_replace_recursive(parent::chatKitConfig(), ['profiles' => ['default' => ['message_menu' => ['mark_unread' => true, 'threads' => ['enabled' => true]]]]]);
    }

    public function testAnImportingChannelIsHiddenEverywhere(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana)]);
        $api  = $this->get(ChatChannelsInterface::class);

        self::assertSame([], $api->channelsFor($ana));
        self::assertSame([], $api->channelsOf(self::SCOPE));
        self::assertSame([], $api->explore($ana)['channels']);
        self::assertFalse($api->canWrite($ana, $view->channelUuid));

        $this->importer()->sealChannel($run, $view->channelKey);
        self::assertCount(1, $api->channelsFor($ana));
        self::assertCount(1, $api->channelsOf(self::SCOPE));
        self::assertTrue($api->canWrite($ana, $view->channelUuid));
        self::assertCount(1, $api->explore($ana)['channels']);
    }

    public function testImportedRowsAreReadHistoryAndNativeOnesCount(): void
    {
        $ana  = $this->user('Ana');
        $bob  = $this->user('Bob');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana), new ChatImportMember($bob)]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $ana, 'Old', 1), self::text('2', $bob, 'Reply', 2, 'missing')]);
        $this->importer()->sealChannel($run, $view->channelKey);

        $conversation = $this->row($view->channelKey)->getConversation();
        $id           = (int) $conversation->getId();
        $unread       = $this->get(ChatMessageRepository::class);
        self::assertSame([], $unread->countUnreadByConversation((string) $bob->getId(), [$id]));
        $this->get(ChatService::class)->send($ana, $conversation, 'Native');
        self::assertSame([$id => 1], $unread->countUnreadByConversation((string) $bob->getId(), [$id]));

        $this->em->clear();
        $old   = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'Old']) ?? self::fail('old');
        $voter = $this->get(ChatVoter::class);
        $ana   = $this->em->find(TestUser::class, $ana->getId()) ?? self::fail('ana');
        $bob   = $this->em->find(TestUser::class, $bob->getId()) ?? self::fail('bob');
        $can   = static fn (TestUser $user, string $attribute, ChatMessage $message): bool => $voter->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), $message, [$attribute]) === VoterInterface::ACCESS_GRANTED;

        self::assertFalse($can($ana, ChatVoter::EDIT, $old));
        self::assertTrue($can($ana, ChatVoter::DELETE, $old), 'the mapped author deletes at any time');
        self::assertFalse($can($bob, ChatVoter::DELETE, $old));
        self::assertFalse($can($bob, ChatVoter::MARK_UNREAD, $old));
        self::assertTrue($can($bob, ChatVoter::REACT, $old));
        $root = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => '', 'threadRoot' => null]) ?? self::fail('placeholder');
        self::assertTrue($root->isImportPlaceholder());
        self::assertFalse($can($bob, ChatVoter::REACT, $root));
        self::assertFalse($can($bob, ChatVoter::DELETE, $root));
        self::assertTrue($can($bob, ChatVoter::THREAD, $root));

        $shown = $this->get(ChatPresenter::class)->message($root, $bob);
        self::assertTrue($shown['importPlaceholder']);
        self::assertSame('<p>Original message not imported</p>', $shown['html']);
    }

    public function testGuestsAreFoundExportedAndErased(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $ids  = $this->importer()->upsertGuests($run, [new ChatImportGuest('U1', 'Maria')]);
        $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::guest('U1'), 'Guest says https://example.com', self::at(1)),
            new ChatImportMessage('2', ChatImportAuthor::user($ana), 'Ana says', self::at(2)),
        ]);
        $this->importer()->sealChannel($run, $view->channelKey);

        $guests = $this->get(ChatGuestAuthorsInterface::class);
        self::assertSame($ids['U1'], $guests->find(self::SCOPE, 'other_chat', 'U1'));
        self::assertNull($guests->find(self::SCOPE, 'other_chat', ''));
        self::assertNull($guests->find(self::SCOPE, 'other', 'U1'));

        $privacy = $this->get(ChatPersonalData::class);
        self::assertNull($privacy->exportGuest('nope'));
        self::assertFalse($privacy->eraseGuest('nope'));
        $export = $privacy->exportGuest($ids['U1']) ?? self::fail('export');
        self::assertSame(['Maria', 'other_chat', 'U1', false], [$export['display_name'], $export['source'], $export['external_id'], $export['erased']]);
        self::assertSame('Guest says https://example.com', $export['messages'][0]['text']);
        self::assertSame('general', $export['messages'][0]['channel']);
        self::assertSame('other_chat', $privacy->export($ana)['messages'][0]['imported'] ?? null);

        $presenter = $this->get(ChatPresenter::class);
        $message   = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'Guest says https://example.com']) ?? self::fail('guest message');
        self::assertSame(['Maria (Other chat)', 'M'], [$presenter->message($message, $ana)['authorName'], $presenter->message($message, $ana)['authorInitials']]);

        $heard = $this->record(ChatGuestErasedEvent::class);
        self::assertTrue($privacy->eraseGuest($ids['U1']));
        self::assertSame([(int) $message->getId()], $heard->events[0]->messageIds);
        self::assertNull($guests->find(self::SCOPE, 'other_chat', 'U1'));
        $this->em->clear();
        $message = $this->em->getRepository(ChatMessage::class)->find($message->getId()) ?? self::fail('tombstone');
        self::assertSame('', $message->getBody());
        self::assertTrue($message->isDeleted());
        $shown = $presenter->message($message, $ana);
        self::assertSame(['Deleted user', '?'], [$shown['authorName'], $shown['authorInitials']]);
        $guest = $this->em->getRepository(ChatGuestAuthor::class)->findAll()[0];
        self::assertTrue($guest->isErased());
        $erased = $privacy->exportGuest($guest->getUuid()) ?? self::fail('erased export');
        self::assertSame(['', true, []], [$erased['external_id'], $erased['erased'], $erased['messages']]);
        self::assertTrue($privacy->eraseGuest($guest->getUuid()), 'twice changes nothing more');
    }
}
