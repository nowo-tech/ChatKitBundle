<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestDirectory;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Ddd\RefChatUser;
use Nowo\ChatKitBundle\Tests\Support\Ddd\RefDirectory;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

use function array_replace_recursive;
use function assert;
use function sort;

/**
 * 2.45 (audit ZQB-v): with `doctrine.user_reference: string` a skipped snapshot row's saves and pin go to the kept row
 * by their references as stored (never read as integers).
 */
final class ChatImportHistoryStringReferenceTest extends ImportTestCase
{
    private RefDirectory $directory;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(parent::chatKitConfig(), ['profiles' => ['default' => [
            'user_class' => null,
            'doctrine'   => ['user_reference' => 'string'],
        ]]]);
    }

    protected function importConfig(): array
    {
        return ['replace_policy' => TestReplacePolicy::class, 'merge_batch' => 2];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = new RefDirectory();
        $container       = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $container->set(TestDirectory::class, $this->directory);
    }

    public function testTheSavesAndThePinOfASkippedRowKeepTheirStringReferences(): void
    {
        $ana = $this->directory->add(new RefChatUser('ref-ana', 'p-ana', 'Ana'));
        $bob = $this->directory->add(new RefChatUser('ref-bob', 'p-bob', 'Bob'));
        $run = $this->start($ana, 'job-1');
        $this->upsert($run, 'slack:T1:C1', 'imported', [new ChatImportMember($ana, ChatChannelRole::Admin), new ChatImportMember($bob)]);
        $this->importer()->importMessages($run, 'slack:T1:C1', [self::from($ana, 'old m1')]);
        $channel = $this->row($this->importer()->sealChannel($run, 'slack:T1:C1')->channelKey);
        $this->importer()->finish($run);
        $old = $this->only($channel->getKey(), 'old m1');
        $this->get(ChatMessageActions::class)->markSaved($ana, $old, true);
        $this->get(ChatMessageActions::class)->markSaved($bob, $old, true);
        $this->get(ChatService::class)->pin($ana, $old, true);

        $again = $this->start($ana, 'job-2');
        $this->importer()->upsertChannel($again, new ChatImportChannel('slack:T1:C1', $channel->getName(), null, ChatChannelVisibility::Public, targetChannelUuid: $channel->getUuid(), nativeMode: ChatImportNativeMode::Replace));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($again, 'slack:T1:C1');
        $this->importer()->importMessages($again, 'slack:T1:C1', [self::from($ana, 'new m1')]);
        $snapshot   = (string) $this->importer()->sealChannel($again, 'slack:T1:C1')->snapshotUuid;
        $connection = $this->em->getConnection();

        $result = $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot);
        self::assertSame(1, $result['skipped']);
        $kept   = $this->only($channel->getKey(), 'new m1');
        $savers = $connection->fetchFirstColumn('SELECT user_id FROM nowo_chat_saved_message WHERE message_id = ?', [$kept->getId()]);
        sort($savers);
        self::assertSame(['ref-ana', 'ref-bob'], $savers, 'two people, never folded into one');
        self::assertSame('ref-ana', $connection->fetchOne('SELECT pinned_by_id FROM nowo_chat_message WHERE id = ?', [$kept->getId()]));
        self::assertNotNull($connection->fetchOne('SELECT pinned_at FROM nowo_chat_message WHERE id = ?', [$kept->getId()]));
    }

    private function start(RefChatUser $actor, string $runKey): string
    {
        return $this->importer()->begin(new ChatImportStart(self::SCOPE, 'other_chat', $runKey, $actor))->uuid;
    }

    private static function from(RefChatUser $author, string $body): ChatImportMessage
    {
        return new ChatImportMessage('m1', ChatImportAuthor::user($author), $body, self::at(1));
    }

    private function only(string $channelKey, string $body): ChatMessage
    {
        foreach ($this->messagesOf($channelKey) as $message) {
            if ($message->getBody() === $body) {
                return $message;
            }
        }
        self::fail('No "' . $body . '"');
    }
}
