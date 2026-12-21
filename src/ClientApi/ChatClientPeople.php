<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Channel\ChatChannelName;
use Nowo\ChatKitBundle\Contract\ChatContextDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatContact;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatPresenter;

use function array_count_values;
use function array_keys;
use function array_map;
use function array_slice;
use function count;
use function is_string;
use function preg_match;
use function preg_replace;

/**
 * 2.28 (client API v1): whom the caller may find and write to in the request's context. Without a context: the host's
 * directory, as on the web, once `client_api.contacts` is on. In a context: only what the host's
 * ChatContextDirectoryInterface answers; without that port nobody is offered (fail closed). Stateless (FrankenPHP worker mode, kernel reset false).
 *
 * @internal
 */
final readonly class ChatClientPeople
{
    /** The most people `GET contacts` answers. */
    public const int CONTACTS_MAX = 30;

    /**
     * Candidates read from the host per request: people ChatKit's own access check refuses are dropped afterwards, so
     * asking for the answer's limit only would hide people. One more is asked, to know whether the host has more.
     */
    public const int CANDIDATES = 100;

    /** Longest public id looked up (bytes), without spaces, control or format characters; anything else is unknown. */
    private const string PUBLIC_ID = '/^[^\s\p{C}\p{Z}]{1,190}$/Du';

    /** Characters that show nothing: a name padded with them looks like the plain one. */
    private const string INVISIBLE = '/[\p{C}\x{034F}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+/u';

    private ChatClientVisibility $visibility;

    /**
     * @param ChatDirectoryInterface $directory The host's directory (requests without a context, public ids)
     * @param ChatAccess $access The web UI's rule of who may write to whom
     * @param ChatVoter $voter The web UI's rule of who may read a conversation
     * @param ChatClientApiGuard $guard The host's context policy
     * @param ChatConversationRepository $conversations The existing direct conversations
     * @param ChatPresenter $presenter Profile pictures
     * @param ChatContextDirectoryInterface|null $contextDirectory The host's people per context; null: none in a context
     * @param bool $enabled Whether the host offers people at all (`client_api.contacts`; by default only with a context policy)
     */
    public function __construct(
        private ChatDirectoryInterface $directory,
        private ChatAccess $access,
        ChatVoter $voter,
        ChatClientApiGuard $guard,
        private ChatConversationRepository $conversations,
        private ChatPresenter $presenter,
        private ?ChatContextDirectoryInterface $contextDirectory = null,
        private bool $enabled = false,
    ) {
        $this->visibility = new ChatClientVisibility($voter, $access, $guard);
    }

    /**
     * Whether people can be found and written to in this context (`me.features.contacts`).
     *
     * @param string|null $contextKey The request's context
     *
     * @return bool False while `client_api.contacts` is off, and in a context while the host has no ChatContextDirectoryInterface
     */
    public function offered(?string $contextKey): bool
    {
        return $this->enabled && ($contextKey === null || $this->contextDirectory instanceof ChatContextDirectoryInterface);
    }

    /**
     * The people the caller may write to, in the host's order.
     *
     * @param ChatClientCall $call The call
     * @param string|null $query The search text; null for the host's default list
     * @param int $limit At most this many people
     *
     * @return array{contacts: list<array{uuid: string, name: string, initials: string, avatarUrl: string|null, source: string, via: string|null, email: string|null, conversationUuid: string|null}>, truncated: bool}
     */
    public function search(ChatClientCall $call, ?string $query, int $limit): array
    {
        $user = $call->principal->user;
        // The caller's own reachability, once per search and not once per candidate.
        if (!$this->access->isReachable($user)) {
            return ['contacts' => [], 'truncated' => false];
        }
        $asked      = self::CANDIDATES + 1;
        $candidates = array_slice($this->candidates($user, $call->contextKey, $query, $asked), 0, $asked);
        // More candidates than read: somebody further down may match too.
        $truncated = count($candidates) === $asked;
        $people    = [];
        foreach ($candidates as $contact) {
            $uuid = $contact->user->getChatPublicId();
            // The same person twice (two groups) is one row, never a "shared name".
            if (isset($people[$uuid]) || !$this->access->canOpenDirectFrom($user, $contact->user)) {
                continue;
            }
            if (count($people) === $limit) {
                $truncated = true;
                break;
            }
            $people[$uuid] = $contact;
        }
        $this->presenter->primeAvatars(array_map(static fn (ChatContact $contact): ChatUserInterface => $contact->user, $people));
        $existing = $this->existing($call, $people);
        $names    = array_map(static fn (ChatContact $contact): string => self::nameKey($contact->user->getChatDisplayName()), $people);
        $shared   = array_count_values($names);

        $rows = [];
        foreach ($people as $uuid => $contact) {
            $rows[] = [
                'uuid'      => (string) $uuid,
                'name'      => $contact->user->getChatDisplayName(),
                'initials'  => $contact->user->getChatInitials(),
                'avatarUrl' => $this->presenter->avatarUrl($contact->user),
                'source'    => $contact->source,
                'via'       => $contact->via === '' ? null : $contact->via,
                // Only to tell people of the same (or a look-alike) name apart.
                'email'            => $shared[$names[$uuid]] > 1 ? $contact->user->getChatEmail() : null,
                'conversationUuid' => $existing[$uuid] ?? null,
            ];
        }

        return ['contacts' => $rows, 'truncated' => $truncated];
    }

    /**
     * The person of exactly this public id the caller may write to in the request's context, with their existing direct
     * conversation. One answer (null) for a malformed or unknown id, oneself, a person one may not write to and a person
     * outside the context. Nothing is written.
     *
     * @param ChatClientCall $call The call
     * @param mixed $publicId What the client sent
     *
     * @return array{ChatUserInterface, ChatConversation|null}|null The person, and the conversation when it exists
     */
    public function writable(ChatClientCall $call, mixed $publicId): ?array
    {
        if (!is_string($publicId) || preg_match(self::PUBLIC_ID, $publicId) !== 1) {
            return null;
        }
        $user  = $call->principal->user;
        $other = $this->directory->findByPublicId($publicId);
        // House rule LQ: a directory that folds case or accents never hands back a look-alike.
        if (!$other instanceof ChatUserInterface || $other->getChatPublicId() !== $publicId || !$this->access->canOpenDirect($user, $other)) {
            return null;
        }
        $existing = $this->conversations->findDirect($user, $other);
        $allowed  = $existing instanceof ChatConversation
            ? $this->visibility->isVisible($call, $existing)
            : $call->contextKey === null || $this->contextDirectory?->canOpenDirectInContext($user, $other, $call->contextKey) === true;

        return $allowed ? [$other, $existing] : null;
    }

    /**
     * A display name as people read it: no invisible characters, then the look-alike skeleton of the channel names
     * (case, accents, homoglyphs, spacing).
     *
     * @param string $name The display name
     *
     * @return string The comparison key
     */
    public static function nameKey(string $name): string
    {
        return ChatChannelName::skeleton((string) preg_replace(self::INVISIBLE, '', $name), false);
    }

    /**
     * @return list<ChatContact>
     */
    private function candidates(ChatUserInterface $user, ?string $contextKey, ?string $query, int $limit): array
    {
        return $contextKey === null
            ? $this->directory->contactsFor($user, $query, $limit)
            : $this->contextDirectory?->contactsForContext($user, $contextKey, $query, $limit) ?? [];
    }

    /**
     * The direct conversations with these people that hold a message and the caller may see in the request's context (one
     * query, one directory call for the peers). An empty one is left out for both people, its opener included: listing
     * people never tells that somebody opened a conversation.
     *
     * @param array<array-key, ChatContact> $people public id => contact
     *
     * @return array<array-key, string> public id => conversation uuid
     */
    private function existing(ChatClientCall $call, array $people): array
    {
        $user = $call->principal->user;
        $keys = [];
        foreach ($people as $uuid => $contact) {
            $keys[(string) ChatUserReferences::key($contact->user)] = $uuid;
        }
        $directs = $this->conversations->findDirectsWith($user, array_map(static fn (ChatContact $contact): ChatUserInterface => $contact->user, $people));
        $this->access->usersByIds(array_keys($directs));
        $uuids = [];
        foreach ($directs as $key => $conversation) {
            if ($this->visibility->isVisible($call, $conversation)) {
                $uuids[$keys[$key]] = $conversation->getUuid();
            }
        }

        return $uuids;
    }
}
