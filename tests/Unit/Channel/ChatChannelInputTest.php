<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelInput;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use PHPUnit\Framework\TestCase;

use function rtrim;

/**
 * 2.19 (spec 010): the request parsers of the channel routes answer one 422 code per kind of bad input.
 */
final class ChatChannelInputTest extends TestCase
{
    public function testMembersAndParents(): void
    {
        self::assertSame([[], []], ChatChannelInput::members(null, 5));
        [$people, $groups] = ChatChannelInput::members(['people' => [['uuid' => 'u-1', 'role' => 'admin']], 'groups' => [['type' => 'user_group', 'id' => 'design']]], 5);
        self::assertSame(['u-1' => ChatChannelRole::Admin], $people);
        self::assertSame('design', $groups[0]->id);
        self::assertNull(ChatChannelInput::parent(null, ''));
        self::assertSame('atlas', ChatChannelInput::parent('project', 'atlas')?->id);
        self::assertSame(3, ChatChannelInput::integer(['version' => 3], 'version'));
        self::assertNull(ChatChannelInput::integer([], 'version'));
    }

    public function testRefusals(): void
    {
        $cases = [
            'invalid_version'  => static fn (): mixed => ChatChannelInput::integer(['version' => '3'], 'version'),
            'invalid_members'  => static fn (): mixed => ChatChannelInput::members('x', 5),
            'too_many_rules'   => static fn (): mixed => ChatChannelInput::members(['people' => [['uuid' => 'a'], ['uuid' => 'b']]], 1),
            'invalid_group'    => static fn (): mixed => ChatChannelInput::members(['groups' => [['type' => 'Bad Type', 'id' => 'x']]], 5),
            'invalid_group '   => static fn (): mixed => ChatChannelInput::parent('project', ''),
            'invalid_members ' => static fn (): mixed => ChatChannelInput::members(['people' => [['uuid' => 3]]], 5),
        ];
        foreach ($cases as $code => $call) {
            try {
                $call();
                self::fail($code);
            } catch (ChatChannelActionException $refused) {
                self::assertSame(rtrim($code), $refused->error);
                self::assertSame(422, $refused->status);
            }
        }
    }
}
