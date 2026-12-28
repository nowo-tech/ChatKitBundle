<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): a channel of the source: ChatImportInterface::upsertChannel().
 *
 * 2.39 (spec 024): `targetChannelUuid` imports into an existing ChatKit-owned channel of the run's scope, which is kept as
 * it is (name, description, visibility, admins, archive state); its members are added only with `addMembers`, always as
 * `member`. Without a target a name clash is refused (`channel_conflict`) unless `allowSuffix` asks for a new, suffixed
 * channel, and a public channel is never created next to a private one of the same name.
 *
 * 2.47: `direct` brings in a direct or group conversation (ChatChannelKind::ImportedDirect): always private, every
 * member a plain `member`, locked (nobody adds members to it, makes it public, joins or manages it). Never with a
 * target (`invalid_body`); an existing channel of another kind under the same key is `kind_changed`.
 */
final readonly class ChatImportChannel
{
    /**
     * @param string $externalKey The source's channel key (`T024BE7LD:C024BE91L`), unique in the scope
     * @param string $name The source's name (normalised like a ChatKit name; a refused one replaced; a clash is
     *                     `channel_conflict` unless `$allowSuffix`)
     * @param string|null $topic The description (plain text, cut to 250)
     * @param ChatChannelVisibility $visibility Public or private (2.39: private when not given)
     * @param list<ChatImportMember> $members Mapped people (person rules; only added, never removed)
     * @param ChatUserInterface|null $createdBy The mapped creator (audit only)
     * @param DateTimeImmutable|null $createdAt The source's creation time; null for now
     * @param bool $archived Archived in the source: sealed archived for everyone (never applied to a kept channel)
     * @param string|null $targetChannelUuid 2.39: the uuid of an existing channel of the run's scope to import into
     * @param bool $addMembers 2.39: into a kept channel, add the mapped members (as `member`); false by default
     * @param bool $allowSuffix 2.39: on a name clash without a target, create a new channel with a `-2` suffix instead
     *                          of `channel_conflict` (never a public one next to a private channel of the same name)
     * @param ChatImportNativeMode $nativeMode 2.45: into a kept channel holding native messages, `refuse` (default:
     *                                         `channel_has_native_messages`), `merge` (placed among them by time, the
     *                                         channel stays live) or `replace` (its history goes into a trashed snapshot);
     *                                         ignored on a channel the import creates
     * @param bool $direct 2.47: a direct or group conversation of the source (an imported direct conversation:
     *                     private and locked; `$visibility` is ignored)
     * @param bool $held 2.48: with `direct` only — the run that creates the conversation creates it hidden (as
     *                   ChatImportedDirectChannelsInterface::hide(), in the same unit as the insert: nobody ever sees it
     *                   until the host shows it); ignored on later runs
     *
     * @throws ChatImportException `invalid_external_id`; 2.47: `invalid_body` (`direct` with a target; 2.48: `held`
     *                             without `direct`)
     */
    public function __construct(
        public string $externalKey,
        public string $name,
        public ?string $topic = null,
        public ChatChannelVisibility $visibility = ChatChannelVisibility::Private,
        public array $members = [],
        public ?ChatUserInterface $createdBy = null,
        public ?DateTimeImmutable $createdAt = null,
        public bool $archived = false,
        public ?string $targetChannelUuid = null,
        public bool $addMembers = false,
        public bool $allowSuffix = false,
        public ChatImportNativeMode $nativeMode = ChatImportNativeMode::Refuse,
        public bool $direct = false,
        public bool $held = false,
    ) {
        if (!ChatImportRules::isExternalId($externalKey)) {
            throw new ChatImportException(ChatImportException::INVALID_EXTERNAL_ID);
        }
        if (($direct && $targetChannelUuid !== null) || ($held && !$direct)) {
            throw new ChatImportException(ChatImportException::INVALID_BODY);
        }
    }
}
