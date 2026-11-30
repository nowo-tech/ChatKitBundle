<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;

/**
 * 2.14.1: ChatThreads::reply() with files (full realtime payloads): the reply's `message` event carries its files as a
 * send's does, the thread event names its root, the shared files list it, and the send's checks hold (a file already
 * attached, someone else's draft, the per-message limit).
 */
final class ChatThreadReplyAttachmentsTest extends DatabaseTestCase
{
    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'attachments'  => ['enabled' => true, 'scanner' => TestScanner::class, 'max_per_message' => 2],
            'message_menu' => ['threads' => ['enabled' => true]],
        ]]];
    }

    public function testAReplyPublishesItsFilesLikeASend(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $chat    = $this->get(ChatService::class);
        $threads = $this->get(ChatThreads::class);
        $dm      = $chat->openDirect($ana, $luis);
        $root    = $chat->send($luis, $dm, 'Root');
        $file    = $this->clean($ana, $dm, 'reply file');

        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        [$reply, $replayed]  = $threads->reply($ana, $root, '', 'r1', null, false, [$file]);
        self::assertFalse($replayed);
        self::assertSame($root->getId(), $reply->getThreadRoot()?->getId());

        $messages = array_values(array_filter($realtime->published, static fn (array $e): bool => $e['payload']['type'] === 'message'));
        self::assertCount(1, $messages);
        self::assertSame($root->getUuid(), $messages[0]['payload']['message']['threadRootUuid']);
        self::assertSame([$file], array_column($messages[0]['payload']['message']['attachments'], 'uuid'));
        self::assertContains('thread', array_map(static fn (array $e): string => (string) $e['payload']['type'], $realtime->published));

        $page = $this->get(ChatSharedFilesInterface::class)->sharedFiles($luis, $dm->getUuid());
        self::assertSame([$reply->getUuid()], array_map(static fn ($item): ?string => $item->messageUuid, $page->items));

        // The same key and files replay the reply; the file is attached once.
        [$again, $replayed] = $threads->reply($ana, $root, '', 'r1', null, false, [$file]);
        self::assertTrue($replayed);
        self::assertSame($reply->getUuid(), $again->getUuid());
        $this->refused(ChatAttachmentRefused::INVALID, static fn () => $threads->reply($ana, $root, 'again', 'r2', null, false, [$file]));
        $this->refused(ChatAttachmentRefused::INVALID, fn () => $threads->reply($luis, $root, 'not mine', 'r3', null, false, [$this->clean($ana, $dm, 'ana draft')]));
        $this->refused(ChatAttachmentRefused::TOO_MANY_ATTACHMENTS, fn () => $threads->reply($ana, $root, 'many', 'r4', null, false, [$this->clean($ana, $dm, 'first extra file'), $this->clean($ana, $dm, 'second extra file'), $this->clean($ana, $dm, 'third extra file')]));
        self::assertSame(1, $this->reload($root->getUuid()));
    }

    private function refused(string $error, callable $write): void
    {
        try {
            $write();
            self::fail('refused: ' . $error);
        } catch (ChatAttachmentRefused $refused) {
            self::assertSame($error, $refused->error);
        }
    }

    private function reload(string $rootUuid): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT thread_reply_count FROM nowo_chat_message WHERE uuid = ?', [$rootUuid]);
    }

    private function clean(TestUser $user, ChatConversation $conversation, string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-thread-');
        file_put_contents($path, $bytes);
        $uuid = $this->get(ChatAttachments::class)->upload($user, $conversation->getUuid(), $path, 'f.txt')->uuid;
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));

        return $uuid;
    }
}
