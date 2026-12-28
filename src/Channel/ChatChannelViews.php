<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\Contract\ChatGroupSourceInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatGroupView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Service\ChatPresenter;

use function array_map;
use function array_values;
use function count;

use const DATE_ATOM;

/**
 * 2.19 (spec 010): the JSON shapes of ChatKit-owned channels, shared by the web UI, the client API v1 and the MCP
 * facade: `channel` (settings and the viewer's permissions), `ChannelRule`, and the `channel` block of a conversation.
 * A moderator who archived a channel is never named (`archivedBy: {moderator: true}`). Stateless.
 */
final readonly class ChatChannelViews
{
    /**
     * @param ChatOwnedChannels $owned Ownership and membership
     * @param ChatChannelVoter $voter The viewer's rights on the channel
     * @param ChatPresenter|null $presenter Avatars of the listed people (null: no avatar URLs)
     */
    public function __construct(
        private ChatOwnedChannels $owned,
        private ChatChannelVoter $voter,
        private ?ChatPresenter $presenter = null,
    ) {
    }

    /**
     * The `channel` object for the viewer.
     *
     * @param ChannelRow $channel The channel
     * @param ChatUserInterface $viewer Who looks
     *
     * @return array<string, mixed>
     */
    public function channel(ChannelRow $channel, ChatUserInterface $viewer): array
    {
        $membership = $this->owned->membershipOf($viewer, $channel);
        $archivedBy = $channel->getArchivedBy();
        $manage     = $this->voter->decide(ChatChannelVoter::MANAGE, $channel, $viewer);
        // 2.47: who is not a member of a private channel (a moderator) may not add members to it nor make it public.
        $opens = $manage && (!$channel->isPrivate() || $membership instanceof ChatChannelRule);

        return [
            'uuid'             => $channel->getUuid(),
            'key'              => $channel->getKey(),
            'conversationUuid' => $channel->getConversation()->getUuid(),
            'name'             => $channel->getName(),
            'description'      => $channel->getDescription(),
            'visibility'       => $channel->getVisibility()->value,
            // 2.47: `channel` or `imported_direct` (ChatChannelKind: an imported direct conversation, locked).
            'kind'       => $channel->getKind()->value,
            'archived'   => $channel->isArchived(),
            'archivedAt' => $channel->getArchivedAt()?->format(DATE_ATOM),
            'archivedBy' => match (true) {
                !$channel->isArchived()                  => null,
                $channel->isArchivedByModerator()        => ['moderator' => true],
                $archivedBy instanceof ChatUserInterface => ['name' => $archivedBy->getChatDisplayName()],
                default                                  => null,
            },
            'scope'        => $channel->getScopeKey(),
            'version'      => $channel->getVersion(),
            'membersCount' => count($this->owned->members($channel)),
            'myRole'       => $membership?->isPerson() === true ? $membership->getRole()->value : ($membership instanceof ChatChannelRule ? 'member' : null),
            'permissions'  => [
                'manage'     => $manage,
                'archive'    => $this->voter->decide(ChatChannelVoter::ARCHIVE, $channel, $viewer),
                'leave'      => $this->voter->decide(ChatChannelVoter::LEAVE, $channel, $viewer),
                'addMembers' => $opens && !$channel->isArchived(),
                // 2.22: the visibility may be set to public (already public: true while the actor may manage it).
                'makePublic' => $opens && (!$channel->isPrivate() || $this->owned->allowsPublic($viewer, $channel->getScopeKey())),
                // 2.40 (spec 025): delete into the trash (never an undeletable channel).
                'delete' => $manage && $this->voter->decide(ChatChannelVoter::DELETE, $channel, $viewer),
            ],
        ];
    }

    /**
     * The `channel` block of a conversation row: `{uuid, visibility, archived, myRole}`.
     *
     * @param ChannelRow $channel The channel
     * @param ChatUserInterface $viewer Who looks
     *
     * @return array{uuid: string, visibility: string, archived: bool, myRole: string|null}
     */
    public function block(ChannelRow $channel, ChatUserInterface $viewer): array
    {
        $membership = $this->owned->membershipOf($viewer, $channel);

        return [
            'uuid'       => $channel->getUuid(),
            'visibility' => $channel->getVisibility()->value,
            'archived'   => $channel->isArchived(),
            'myRole'     => $membership?->isPerson() === true ? $membership->getRole()->value : ($membership instanceof ChatChannelRule ? 'member' : null),
        ];
    }

    /**
     * `ChannelRule` objects for the viewer (groups described in one call; a group the viewer may not see shows no label).
     *
     * @param ChannelRow $channel The channel
     * @param list<ChatChannelRule> $rules Its rules
     * @param ChatUserInterface $viewer Who looks
     *
     * @return list<array<string, mixed>>
     */
    public function rules(ChannelRow $channel, array $rules, ChatUserInterface $viewer): array
    {
        $refs = [];
        foreach ($rules as $rule) {
            $group = $rule->getGroup();
            if ($group instanceof ChatGroupRef) {
                $refs[$group->key()] = $group;
            }
        }
        $source = $this->owned->groupSource();
        $views  = $refs === [] || !$source instanceof ChatGroupSourceInterface ? [] : $source->describe($viewer, array_values($refs), $channel->getScopeKey());
        $users  = [];
        foreach ($rules as $rule) {
            if ($rule->getUser() instanceof ChatUserInterface) {
                $users[] = $rule->getUser();
            }
        }
        $this->presenter?->primeAvatars($users);

        return array_map(fn (ChatChannelRule $rule): array => $this->rule($rule, $views), $rules);
    }

    /**
     * One `ChannelRule`.
     *
     * @param array<string, ChatGroupView> $views Group views by ChatGroupRef::key()
     *
     * @return array<string, mixed>
     */
    public function rule(ChatChannelRule $rule, array $views = []): array
    {
        $user  = $rule->getUser();
        $group = $rule->getGroup();
        $view  = $group instanceof ChatGroupRef ? ($views[$group->key()] ?? null) : null;

        return [
            'ruleId'  => $rule->getUuid(),
            'kind'    => $rule->getKind()->value,
            'role'    => $rule->getRole()->value,
            'addedAt' => $rule->getCreatedAt()->format(DATE_ATOM),
        ] + ($rule->isPerson() ? ['user' => $user instanceof ChatUserInterface ? $this->person($user) : null] : ['group' => $group instanceof ChatGroupRef ? [
            'type'        => $group->type,
            'id'          => $group->id,
            'label'       => $view instanceof ChatGroupView && $view->ref->equals($group) ? $view->label : null,
            'memberCount' => $view instanceof ChatGroupView && $view->ref->equals($group) ? $view->memberCount : null,
        ] : null]);
    }

    /**
     * A person in a picker or a rule: `{uuid, name, initials, avatarUrl}`.
     *
     * @return array{uuid: string, name: string, initials: string, avatarUrl: string|null}
     */
    public function person(ChatUserInterface $user): array
    {
        return [
            'uuid'      => $user->getChatPublicId(),
            'name'      => $user->getChatDisplayName(),
            'initials'  => $user->getChatInitials(),
            'avatarUrl' => $this->presenter?->avatarUrl($user),
        ];
    }
}
