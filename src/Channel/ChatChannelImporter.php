<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelImportSourceInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelImport;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Symfony\Component\Uid\Uuid;

use function mb_strlen;
use function mb_substr;
use function preg_replace;
use function substr;
use function trim;

/**
 * 2.19 (spec 010): moves host channels into ChatKit (`nowo:chat:channels:import`). Each channel keeps its key and its
 * uuid, so its conversation, messages, threads, pins, links, read cursors, mutes, per-viewer archives and deep links
 * stay; the conversation row is created when missing. One unit of work per channel; idempotent by key (a key ChatKit
 * already holds is skipped, also when a parallel run imported it first). A name ChatKit would refuse, or one that is a
 * look-alike of a name already taken in its scope, is never refused (amendment D): it is cleaned, or replaced by
 * `channel-<uuid start>`, and suffixed `-2`, `-3` … until free, and reported as renamed. Only keys that are not
 * ChatKit's (`channels.key_prefix`) and invalid uuids are refused.
 *
 * 2.22: a public channel whose scope may not hold public channels (ChatChannelVisibilityPolicyInterface::allowsPublic()
 * with no actor) is imported private and reported with `madePrivate: true`; the import source can also hand a channel
 * in as private itself. A re-run skips what was imported, whatever its visibility now.
 */
final readonly class ChatChannelImporter
{
    public const string ADDED   = 'added';
    public const string RENAMED = 'renamed';
    public const string SKIPPED = 'skipped';
    public const string REFUSED = 'refused';

    /**
     * @param EntityManagerInterface $entityManager ChatKit's entity manager
     * @param ChatChannelManager $manager Creates the channel rows and their conversations
     * @param ChatOwnedChannels $owned Key prefix and ownership
     * @param ChatChannelRepository $channels The channel rows (existing keys and uuids)
     * @param ChatConversationRepository $conversations The channel conversations
     * @param ChatChannelImportSourceInterface|null $source The host import source; null: nothing to import
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatChannelManager $manager,
        private ChatOwnedChannels $owned,
        private ChatChannelRepository $channels,
        private ChatConversationRepository $conversations,
        private ?ChatChannelImportSourceInterface $source = null,
    ) {
    }

    /**
     * Whether an import source is configured (`channels.import_source`).
     */
    public function hasSource(): bool
    {
        return $this->source instanceof ChatChannelImportSourceInterface;
    }

    /**
     * Imports (or, dry, plans) one page of channels after a key.
     *
     * @param string|null $afterKey The last key of the previous page; null for the first
     * @param int $limit Channels per page
     * @param bool $dryRun True to report only
     * @param array<string, true> $taken Skeletons taken earlier in this dry run (`scope\nskeleton`), updated
     *
     * @return list<array{key: string, action: string, name: string|null, reason: string|null, madePrivate: bool}> One row per channel
     */
    public function page(?string $afterKey, int $limit, bool $dryRun, array &$taken = []): array
    {
        $report = [];
        foreach ($this->source?->channels($afterKey, $limit) ?? [] as $channel) {
            $report[] = $this->one($channel, $dryRun, $taken);
        }

        return $report;
    }

    /**
     * @param array<string, true> $taken
     *
     * @return array{key: string, action: string, name: string|null, reason: string|null, madePrivate: bool}
     */
    private function one(ChatChannelImport $channel, bool $dryRun, array &$taken): array
    {
        if (!ChatChannelKey::isValid($channel->key) || !$this->owned->owns($channel->key) || !Uuid::isValid($channel->uuid) || !ChatChannelKey::isValid($channel->scopeKey)) {
            return ['key' => $channel->key, 'action' => self::REFUSED, 'name' => null, 'reason' => 'invalid_key', 'madePrivate' => false];
        }
        if ($this->channels->findOneByKey($channel->key) instanceof ChannelRow || $this->channels->findOneByChannelUuid($channel->uuid) instanceof ChannelRow) {
            return ['key' => $channel->key, 'action' => self::SKIPPED, 'name' => null, 'reason' => 'already_imported', 'madePrivate' => false];
        }
        [$name, $renamed]                                                    = $this->freeName($channel, $taken);
        $taken[$channel->scopeKey . "\n" . ChatChannelName::skeleton($name)] = true;
        $action                                                              = $renamed ? self::RENAMED : self::ADDED;
        $private                                                             = $channel->visibility === ChatChannelVisibility::Public && !$this->owned->allowsPublic(null, $channel->scopeKey);
        $visibility                                                          = $private ? ChatChannelVisibility::Private : $channel->visibility;
        if ($dryRun) {
            return ['key' => $channel->key, 'action' => $action, 'name' => $name, 'reason' => $renamed ? 'name_changed' : null, 'madePrivate' => $private];
        }
        try {
            // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
            $row = $this->manager->write(function () use ($channel, $name, $visibility): ChannelRow {
                $conversation = $this->conversation($channel, $name);
                $row          = new ChannelRow($conversation, $channel->scopeKey, $name, $this->description($channel->description), $visibility, $channel->createdBy, $channel->createdAt, $channel->uuid);
                if ($channel->archivedAt instanceof DateTimeImmutable) {
                    $row->archive($channel->archivedBy, false, $channel->archivedAt, $channel->createdAt);
                }
                $this->entityManager->persist($row);
                $seen = [];
                foreach ($channel->rules as $rule) {
                    $entity = $rule->user instanceof ChatUserInterface
                        ? ChatChannelRule::person($row, $rule->user, $rule->role, $rule->addedBy, $channel->createdAt)
                        : ($rule->group === null ? null : ChatChannelRule::group($row, $rule->group, $rule->addedBy, $channel->createdAt));
                    $id = $entity instanceof ChatChannelRule ? $rule->user instanceof ChatUserInterface ? 'u' . $entity->getUserReference() : 'g' . $rule->group?->key() : (null);
                    if ($entity instanceof ChatChannelRule && !isset($seen[$id])) {
                        $seen[$id] = true;
                        $this->entityManager->persist($entity);
                    }
                }

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            // A parallel run imported the key (or took the name) first: run the command again to see which.
            return ['key' => $channel->key, 'action' => self::SKIPPED, 'name' => $name, 'reason' => 'concurrent_import', 'madePrivate' => false];
        }
        $this->manager->after($row, null, ChatChannelCapacity::System, ChatChannelOrigin::Import, [[ChatChannelChange::Imported, ['renamed' => $renamed, 'madePrivate' => $private]]], []);

        return ['key' => $channel->key, 'action' => $action, 'name' => $name, 'reason' => $renamed ? 'name_changed' : null, 'madePrivate' => $private];
    }

    /**
     * The conversation of the kept key: the existing row, or a new one (ChatChannelOpeningEvent `import` when the
     * channel names a creator).
     */
    private function conversation(ChatChannelImport $channel, string $name): ChatConversation
    {
        if ($channel->createdBy instanceof ChatUserInterface) {
            return $this->manager->importConversation($channel->createdBy, $channel->key, $name, $channel->createdAt);
        }
        $conversation = $this->conversations->findChannel($channel->key);
        if ($conversation instanceof ChatConversation) {
            return $conversation;
        }
        $conversation = ChatConversation::channel($channel->key, $channel->createdAt);
        $this->entityManager->persist($conversation);

        return $conversation;
    }

    /**
     * The name to store and whether it differs from the host's: cleaned when refused, suffixed until its skeleton is free
     * in the scope.
     *
     * @param array<string, true> $taken
     *
     * @return array{string, bool}
     */
    private function freeName(ChatChannelImport $channel, array $taken): array
    {
        $base = ChatChannelName::normalise($channel->name)['name'];
        if ($base === null) {
            $cleaned = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Zl}\p{Zp}]+/u', '', $channel->name));
            $base    = ChatChannelName::normalise(mb_substr($cleaned, 0, ChatChannelName::MAX_LENGTH))['name'] ?? 'channel-' . substr($channel->uuid, 0, 8);
        }
        $name = $base;
        for ($n = 2; $this->isTaken($channel->scopeKey, $name, $taken); ++$n) {
            $suffix = '-' . $n;
            $name   = mb_substr($base, 0, ChatChannelName::MAX_LENGTH - mb_strlen($suffix)) . $suffix;
        }

        return [$name, $name !== $channel->name];
    }

    /**
     * @param array<string, true> $taken
     */
    private function isTaken(string $scope, string $name, array $taken): bool
    {
        $skeleton = ChatChannelName::skeleton($name);

        return isset($taken[$scope . "\n" . $skeleton]) || $this->channels->findNameHolder($scope, $skeleton) instanceof ChannelRow;
    }

    private function description(?string $description): ?string
    {
        $description = $description === null ? null : trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $description));

        return $description === null || $description === '' ? null : mb_substr($description, 0, ChannelRow::DESCRIPTION_MAX_LENGTH);
    }
}
