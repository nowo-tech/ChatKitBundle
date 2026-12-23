<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestImportPolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_replace_recursive;
use function sprintf;

/**
 * 2.25 (spec 011): a kernel with ChatKit-owned channels and the import facade on (TestImportPolicy), plus helpers.
 */
abstract class ImportTestCase extends ChannelTestCase
{
    protected const string SCOPE = TestChannelPolicy::SCOPE;

    /**
     * The CI database matrix runs every import test on MySQL, MariaDB and PostgreSQL too (filter `ChatImporter`).
     */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::channelsConfig(), ['profiles' => ['default' => [
            'import'         => ['enabled' => true, 'policy' => TestImportPolicy::class] + $this->importConfig(),
            'retention_days' => 3650,
        ]]]);
    }

    /**
     * @return array<string, mixed> Extra `import` options
     */
    protected function importConfig(): array
    {
        return [];
    }

    protected function importer(): ChatImportInterface
    {
        return $this->get(ChatImportInterface::class);
    }

    protected function importPolicy(): TestImportPolicy
    {
        return $this->get(TestImportPolicy::class);
    }

    protected function begin(?TestUser $actor = null, string $runKey = 'job-1', string $scope = self::SCOPE): string
    {
        return $this->importer()->begin(new ChatImportStart($scope, 'other_chat', $runKey, $actor))->uuid;
    }

    /**
     * @param list<ChatImportMember> $members
     */
    protected function upsert(string $run, string $externalKey = 'other_chat:T1:C1', string $name = 'general', array $members = [], bool $archived = false): ChatImportChannelView
    {
        return $this->importer()->upsertChannel($run, new ChatImportChannel($externalKey, $name, 'The topic', ChatChannelVisibility::Public, $members, archived: $archived, allowSuffix: true));
    }

    protected static function at(int $minute): DateTimeImmutable
    {
        return new DateTimeImmutable(sprintf('2024-03-01 10:%02d:00', $minute));
    }

    protected static function text(string $id, TestUser|string $author, string $body, int $minute, ?string $parent = null): ChatImportMessage
    {
        return new ChatImportMessage($id, $author instanceof TestUser ? ChatImportAuthor::user($author) : ChatImportAuthor::guest($author, 'Guest ' . $author), $body, self::at($minute), threadParentExternalId: $parent);
    }

    protected function row(string $channelKey): ChatChannel
    {
        $this->em->clear();
        foreach ($this->em->getRepository(ChatChannel::class)->findAll() as $channel) {
            if ($channel->getKey() === $channelKey) {
                return $channel;
            }
        }
        self::fail('No channel ' . $channelKey);
    }

    /**
     * @return list<ChatMessage> The channel's messages by id
     */
    protected function messagesOf(string $channelKey): array
    {
        $this->em->clear();
        $conversation = $this->row($channelKey)->getConversation();

        return $this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation], ['id' => 'ASC']);
    }
}
