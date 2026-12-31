<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Hold\ChatHeldMessages;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;

use function array_column;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.51 (spec 028): what a hold keeps of cards: the card of a bot message that is replaced, and the link previews that are
 * dropped with their message, by *Remove preview* or by an edit. Plus the counts the host reads next to an export.
 */
final class ChatHoldCardsTest extends HoldTestCase
{
    private const string LINK = 'https://news.example/a';

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function botCards(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        $config                                   = parent::chatKitConfig();
        $config['profiles']['default']['bots']    = ['alerts' => ['name' => 'Alerts', 'card_types' => ['alert']]];
        $config['profiles']['default']['unfurls'] = ['enabled' => true, 'fetcher' => TestUnfurlFetcher::class, 'max_per_message' => 3];

        return $config;
    }

    public function testAReplacedCardIsKeptWhileTheHoldLasts(): void
    {
        [$chat, $cards, $kept, $uuid] = $this->card();

        $this->hold()->conversations = [$chat->getUuid()];
        $cards->update($chat->getUuid(), $uuid, 'alert', 'a2');
        $cards->update($chat->getUuid(), $uuid, 'alert', 'a2');
        $view = $cards->update($chat->getUuid(), $uuid, 'alert', 'a3');
        self::assertSame(['#[…](alert:a3)', 4], [$view->body, $view->cardRevision]);
        self::assertSame(['#[…](alert:a1)', '#[…](alert:a2)'], array_column($kept->previousTexts($uuid), 'text'), 'the same card again replaces nothing');
        self::assertSame(['keepsDeletedBody', [$chat->getUuid(), '']], $this->hold()->asked[0], 'a bot has no author');
        self::assertNull($this->heldBody($uuid));

        self::assertStringContainsString('Kept: 1.', $this->purge());
        self::assertCount(2, $kept->previousTexts($uuid));
        $this->hold()->conversations = [];
        $this->purge();
        self::assertSame([], $kept->previousTexts($uuid));
        self::assertSame('#[…](alert:a3)', $this->message($uuid)?->getBody());
    }

    /**
     * A card that goes back and forth between the same states is kept once per state, so its rows are bounded by them.
     */
    public function testACardThatGoesBackAndForthIsKeptOncePerState(): void
    {
        [$chat, $cards, $kept, $uuid] = $this->card();
        $this->hold()->conversations  = [$chat->getUuid()];
        foreach (['a2', 'a1', 'a2', 'a1', 'a2'] as $id) {
            $cards->update($chat->getUuid(), $uuid, 'alert', $id);
        }
        self::assertSame(['#[…](alert:a1)', '#[…](alert:a2)'], array_column($kept->previousTexts($uuid), 'text'));
    }

    public function testAReplacedCardIsNotKeptWithoutAHold(): void
    {
        [$chat, $cards, $kept, $uuid] = $this->card();
        $cards->update($chat->getUuid(), $uuid, 'alert', 'a2');
        self::assertSame([], $kept->previousTexts($uuid));
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    public function testAThrowingHookKeepsTheReplacedCard(): void
    {
        [$chat, $cards, $kept, $uuid] = $this->card();
        $this->hold()->failing        = 'keepsDeletedBody';
        self::assertSame('#[…](alert:a2)', $cards->update($chat->getUuid(), $uuid, 'alert', 'a2')->body, 'the update goes on');
        self::assertSame(['#[…](alert:a1)'], array_column($kept->previousTexts($uuid), 'text'));
    }

    public function testThePreviewsOfADeletedMessageAreKept(): void
    {
        [$ana, $luis, $chat, $message] = $this->previewed();
        $this->hold()->authors         = [$this->author($ana)];
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $message->getUuid());

        self::assertSame(0, $this->rowsOf('nowo_chat_message_unfurl'));
        $previews = $this->get(ChatHeldContentInterface::class)->linkPreviews($message->getUuid());
        self::assertCount(1, $previews);
        $removedAt = $previews[0]['removedAt'];
        self::assertSame([
            'url'         => self::LINK,
            'title'       => 'Article on news.example',
            'description' => 'A description',
            'siteName'    => 'Example',
            'image'       => ['url' => '/proxy/img/news.example.png', 'width' => 1200, 'height' => 630],
            'removedAt'   => $removedAt,
        ], $previews[0]);
        self::assertSame([], $this->get(ChatLinkUnfurls::class)->cardsFor($luis, $chat->getUuid(), [$message->getUuid()]));

        // An erasure of somebody else rewrites kept texts, never a preview; the author's own takes it.
        $this->get(ChatPersonalData::class)->erase($luis);
        self::assertCount(1, $this->get(ChatHeldContentInterface::class)->linkPreviews($message->getUuid()));
        $this->get(ChatPersonalData::class)->erase($ana);
        self::assertSame([], $this->get(ChatHeldContentInterface::class)->linkPreviews($message->getUuid()));
    }

    public function testAPreviewItsAuthorRemovesIsKept(): void
    {
        [$ana, $luis, $chat, $message] = $this->previewed();
        $unfurls                       = $this->get(ChatLinkUnfurls::class);
        $this->hold()->failing         = 'keepsDeletedBody';

        $unfurls->remove($ana, $chat->getUuid(), $message->getUuid());
        $unfurls->remove($ana, $chat->getUuid(), $message->getUuid());

        self::assertSame([], $unfurls->cardsFor($luis, $chat->getUuid(), [$message->getUuid()]));
        self::assertSame([self::LINK], array_column($this->get(ChatHeldContentInterface::class)->linkPreviews($message->getUuid()), 'url'), 'once, also when the hook throws');
        $this->hold()->failing = null;
        $this->purge();
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    public function testThePreviewOfALinkAnEditRemovedIsKept(): void
    {
        [$ana, , $chat, $message] = $this->previewed();
        $this->hold()->deleted    = true;
        $this->get(ChatMessagingInterface::class)->edit($ana, $chat->getUuid(), $message->getUuid(), 'now https://other.example/b');
        $unfurls = $this->get(ChatLinkUnfurls::class);
        self::assertSame(1, $unfurls->unfurl((int) $message->getId()));
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()));

        self::assertSame([self::LINK], array_column($this->get(ChatHeldContentInterface::class)->linkPreviews($message->getUuid()), 'url'), 'only the dropped one');
        self::assertSame(1, $this->rowsOf('nowo_chat_message_unfurl'));
    }

    public function testADroppedPreviewIsNotKeptWithoutAHold(): void
    {
        [$ana, , $chat, $message] = $this->previewed();
        $this->get(ChatLinkUnfurls::class)->remove($ana, $chat->getUuid(), $message->getUuid());
        self::assertSame(1, $this->hold()->count('keepsDeletedBody'));
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $message->getUuid());
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    public function testThePreviewOfADuplicateARestoreDropsIsKept(): void
    {
        [$ana, , $chat, $message] = $this->previewed();
        $stays                    = $this->say($ana, $chat, 'stays');
        $this->hold()->deleted    = true;
        $this->get(ChatHeldMessages::class)->beforeDrop([(int) $message->getId() => (int) $stays->getId()], (int) $chat->getId(), new DateTimeImmutable());
        self::assertSame([self::LINK], array_column($this->get(ChatHeldContentInterface::class)->linkPreviews($stays->getUuid()), 'url'));
    }

    /**
     * The export says nothing of the hold; the counts, asked apart, do, whatever the hold service answers.
     */
    public function testTheHostLearnsWhatIsKeptAndTheExportSaysNothing(): void
    {
        [$ana, $luis, $chat, $message] = $this->previewed();
        $file                          = $this->attach($ana, $chat, 'evidence');
        $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'a file', [$file]);
        $messaging = $this->get(ChatMessagingInterface::class);
        $kept      = $this->get(ChatHeldContentInterface::class);
        $data      = $this->get(ChatPersonalData::class);
        self::assertTrue($kept->countsForAuthor($this->author($ana))->isEmpty());

        $this->hold()->deleted = true;
        $messaging->edit($ana, $chat->getUuid(), $message->getUuid(), 'edited');
        $messaging->delete($ana, $chat->getUuid(), $message->getUuid());
        $this->get(ChatAttachments::class)->remove($ana, $file);
        $counts = $kept->countsForAuthor($this->author($ana));
        self::assertSame([1, 1, false], [$counts->messages, $counts->files, $counts->isEmpty()], 'a message counts once');
        self::assertTrue($kept->countsForAuthor($this->author($luis))->isEmpty());

        $export = $data->export($ana);
        self::assertStringNotContainsStringIgnoringCase('held', json_encode($export, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($message->getUuid(), json_encode($export, JSON_THROW_ON_ERROR));
        self::assertSame([], $export['attachments'] ?? []);

        // The hold service fails, or the hold ended and no purge ran yet: never a false zero.
        $this->hold()->deleted = false;
        self::assertEquals($counts, $kept->countsForAuthor($this->author($ana)));
        $this->hold()->failing = 'keepsDeletedBody';
        self::assertEquals($counts, $kept->countsForAuthor($this->author($ana)));
        $this->purge();
        self::assertEquals($counts, $kept->countsForAuthor($this->author($ana)));
        $this->hold()->failing = null;
        $this->purge();
        self::assertTrue($kept->countsForAuthor($this->author($ana))->isEmpty());
        self::assertNull($kept->countsForGuest('unknown'));
    }

    /**
     * @return array{ChatConversation, ChatBotCardsInterface, ChatHeldContentInterface, string} The uuid of a bot card message
     */
    private function card(): array
    {
        $chat  = $this->direct($this->user('Ana'), $this->user('Luis'));
        $cards = $this->get(ChatBotCardsInterface::class);

        return [$chat, $cards, $this->get(ChatHeldContentInterface::class), $cards->post($chat->getUuid(), 'alerts', 'alert', 'a1')->uuid];
    }

    /**
     * A worker that comes late asks nobody for a preview of a message that is hidden meanwhile.
     */
    public function testAHiddenMessageGetsNoPreview(): void
    {
        $ana     = $this->user('Ana');
        $chat    = $this->direct($ana, $this->user('Luis'));
        $message = $this->say($ana, $chat, 'read ' . self::LINK);
        $this->expire($message);
        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();
        self::assertTrue($this->isHidden($message->getUuid()));
        self::assertSame([0, 0], [$this->get(ChatLinkUnfurls::class)->unfurl((int) $message->getId()), $this->rowsOf('nowo_chat_message_unfurl')]);
    }

    /**
     * @return array{TestUser, TestUser, ChatConversation, ChatMessage} Ana's message has one link preview
     */
    private function previewed(): array
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->get(ChatService::class)->send($ana, $chat, 'read ' . self::LINK);
        self::assertSame(1, $this->get(ChatLinkUnfurls::class)->unfurl((int) $message->getId()));

        return [$ana, $luis, $chat, $message];
    }
}
