<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Model;

use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use PHPUnit\Framework\TestCase;

use function in_array;

/**
 * 2.38 (spec 023): the features and conversation kinds of the client feature policy.
 */
final class ChatClientFeaturesTest extends TestCase
{
    public function testEverything(): void
    {
        $all = ChatClientFeatures::all();
        self::assertFalse($all->restricted());
        self::assertFalse($all->kindsRestricted());
        self::assertSame(ChatClientFeatures::KINDS, $all->kinds());
        foreach (ChatClientFeatures::FEATURES as $feature) {
            self::assertTrue($all->allows($feature), $feature);
        }
        self::assertFalse($all->allows('serverLogout'), 'not a feature');
        self::assertFalse($all->allowsKind('group'));
    }

    public function testNothingAndTheSupportOnlyMode(): void
    {
        $none = ChatClientFeatures::none();
        self::assertTrue($none->restricted());
        self::assertTrue($none->kindsRestricted());
        self::assertSame([], $none->kinds());
        self::assertFalse($none->allows('send'));

        $support = ChatClientFeatures::supportOnly();
        self::assertSame(['support'], $support->kinds());
        foreach (ChatClientFeatures::FEATURES as $feature) {
            self::assertSame(in_array($feature, ChatClientFeatures::SUPPORT_ONLY, true), $support->allows($feature), $feature);
        }
    }

    public function testKindsAndNeeds(): void
    {
        // Only the kinds narrowed: the features tied to another kind are off.
        $kinds = new ChatClientFeatures(null, ['support', 'channel', 'nope']);
        self::assertTrue($kinds->restricted());
        self::assertTrue($kinds->kindsRestricted());
        self::assertSame(['channel', 'support'], $kinds->kinds());
        self::assertFalse($kinds->allows('openDirect'));
        self::assertTrue($kinds->allows('channelCreate'));
        self::assertTrue($kinds->allows('send'));
        self::assertFalse((new ChatClientFeatures(null, ChatClientFeatures::KINDS))->kindsRestricted());

        // Only the features narrowed: a feature that needs another one is off without it; unknown names grant nothing.
        $features = new ChatClientFeatures(['supportWrite', 'threadAttachments', 'supportInboxWrite', 'supportInbox', 'nope']);
        self::assertTrue($features->restricted());
        self::assertFalse($features->kindsRestricted());
        self::assertFalse($features->allows('supportWrite'), 'needs support');
        self::assertFalse($features->allows('threadAttachments'), 'needs attachments');
        self::assertFalse($features->allows('supportInboxWrite'), 'needs supportInbox, which needs support');
        self::assertFalse($features->allows('nope'));
        self::assertTrue((new ChatClientFeatures(['support', 'supportWrite']))->allows('supportWrite'));
    }
}
