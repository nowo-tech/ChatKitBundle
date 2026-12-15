<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatGroupRef;

use function array_is_list;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/**
 * 2.19 (spec 010): reads the JSON bodies of the channel routes (web and client API v1) into typed values; anything
 * malformed is a 422 with a stable code (never a 500). Stateless.
 */
final class ChatChannelInput
{
    /** Longest string field read (a name, a description, a scope key, a public id). */
    private const int MAX_FIELD = 1000;

    /**
     * A required string field.
     *
     * @param array<array-key, mixed> $body
     *
     * @throws ChatChannelActionException 422 `invalid_<field>`
     */
    public static function string(array $body, string $field): string
    {
        $value = $body[$field] ?? null;
        if (!is_string($value) || strlen($value) > self::MAX_FIELD) {
            throw new ChatChannelActionException('invalid_' . $field, 422);
        }

        return $value;
    }

    /**
     * An optional string field: null when absent or null.
     *
     * @param array<array-key, mixed> $body
     *
     * @throws ChatChannelActionException 422 `invalid_<field>`
     */
    public static function optional(array $body, string $field): ?string
    {
        return ($body[$field] ?? null) === null ? null : self::string($body, $field);
    }

    /**
     * The visibility field (`public` / `private`); `$default` when absent.
     *
     * @param array<array-key, mixed> $body
     *
     * @throws ChatChannelActionException 422 `invalid_visibility`
     */
    public static function visibility(array $body, ?ChatChannelVisibility $default): ?ChatChannelVisibility
    {
        if (($body['visibility'] ?? null) === null) {
            return $default;
        }

        return is_string($body['visibility']) ? ChatChannelVisibility::tryFrom($body['visibility']) ?? throw new ChatChannelActionException('invalid_visibility', 422) : throw new ChatChannelActionException('invalid_visibility', 422);
    }

    /**
     * A role (`admin` / `member`).
     *
     * @throws ChatChannelActionException 422 `invalid_role`
     */
    public static function role(mixed $role, ChatChannelRole $default = ChatChannelRole::Member): ChatChannelRole
    {
        if ($role === null) {
            return $default;
        }

        return is_string($role) ? ChatChannelRole::tryFrom($role) ?? throw new ChatChannelActionException('invalid_role', 422) : throw new ChatChannelActionException('invalid_role', 422);
    }

    /**
     * An optional integer (`version`).
     *
     * @param array<array-key, mixed> $body
     *
     * @throws ChatChannelActionException 422 `invalid_<field>`
     */
    public static function integer(array $body, string $field): ?int
    {
        $value = $body[$field] ?? null;
        if ($value !== null && !is_int($value)) {
            throw new ChatChannelActionException('invalid_' . $field, 422);
        }

        return $value;
    }

    /**
     * `{people: [{uuid, role?}], groups: [{type, id}]}` (each list optional; at most `$max` entries in all).
     *
     * @param mixed $members The `members` field
     * @param int $max `channels.max_rules_per_request`
     *
     * @throws ChatChannelActionException 422 `invalid_members` / `invalid_group` / `too_many_rules`
     *
     * @return array{array<string, ChatChannelRole>, list<ChatGroupRef>}
     */
    public static function members(mixed $members, int $max): array
    {
        if ($members === null) {
            return [[], []];
        }
        $people = is_array($members) ? ($members['people'] ?? []) : null;
        $groups = is_array($members) ? ($members['groups'] ?? []) : null;
        if (!is_array($people) || !is_array($groups) || !array_is_list($people) || !array_is_list($groups)) {
            throw new ChatChannelActionException('invalid_members', 422);
        }
        if (count($people) + count($groups) > $max) {
            throw new ChatChannelActionException('too_many_rules', 422, ['max' => $max]);
        }
        $byId = [];
        foreach ($people as $person) {
            $id = is_array($person) ? ($person['uuid'] ?? null) : null;
            if (!is_string($id) || $id === '' || strlen($id) > self::MAX_FIELD) {
                throw new ChatChannelActionException('invalid_members', 422);
            }
            $byId[$id] = self::role($person['role'] ?? null);
        }
        $refs = [];
        foreach ($groups as $group) {
            $type = is_array($group) ? ($group['type'] ?? null) : null;
            $id   = is_array($group) ? ($group['id'] ?? null) : null;
            try {
                $refs[] = new ChatGroupRef(is_string($type) ? $type : '', is_string($id) ? $id : '');
            } catch (InvalidArgumentException $invalid) {
                throw new ChatChannelActionException('invalid_group', 422, [], $invalid);
            }
        }

        return [$byId, $refs];
    }

    /**
     * An optional parent group from query values (`parentType`, `parentId`): both or neither.
     *
     * @throws ChatChannelActionException 422 `invalid_group`
     */
    public static function parent(mixed $type, mixed $id): ?ChatGroupRef
    {
        if (($type === null || $type === '') && ($id === null || $id === '')) {
            return null;
        }
        try {
            return new ChatGroupRef(is_string($type) ? $type : '', is_string($id) ? $id : '');
        } catch (InvalidArgumentException $invalid) {
            throw new ChatChannelActionException('invalid_group', 422, [], $invalid);
        }
    }
}
