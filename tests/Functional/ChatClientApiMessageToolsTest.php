<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Closure;
use InvalidArgumentException;
use Nowo\ChatKitBundle\ClientApi\ChatMessageTokens;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSavedEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Service\ChatEditHistory;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function count;
use function json_encode;
use function rawurlencode;
use function str_repeat;

/**
 * 2.32 (spec 017): the message tools through the client API — message info, edit history, save and the Saved list, pins,
 * a message's link and the resolution of a link — with the dock's services and rules for the token's person, narrowed to
 * the request's context; every refusal path (unknown, foreign, out of context, lost access, scopes, keys).
 */
final class ChatClientApiMessageToolsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $bea;

    private ChatConversation $dm;

    /** @var list<object> */
    private array $events = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'message_menu' => [
                'save'         => ['enabled' => true, 'max_per_user' => 3],
                'message_info' => ['enabled' => true, 'per_person_max_members' => 3],
                'edit_history' => ['enabled' => true],
                'threads'      => ['enabled' => true],
            ],
        ]);
    }

    protected function webUrls(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->bea  = $this->user('Bea');
        $this->dm   = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('luis', $this->luis, self::RW, null, 'tok-luis');
        $this->tokens()->grant('bea', $this->bea, self::RW, null, 'tok-bea');
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true, $this->luis->getChatPublicId() => true];
        $dispatcher                    = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        foreach ([ChatClientApiWriteEvent::class, ChatMessageSavedEvent::class] as $class) {
            $dispatcher->addListener($class, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    public function testMeAdvertisesTheMessageTools(): void
    {
        $features = $this->ok('GET', self::API . '/me', 'ana')['features'];
        foreach (['messageInfo', 'editHistory', 'saved', 'save', 'pins', 'pin', 'messageLinks'] as $flag) {
            self::assertTrue($features[$flag], $flag);
        }
        // A read-only token reads, never writes.
        $features = $this->ok('GET', self::API . '/me', 'ana-read')['features'];
        self::assertFalse($features['save']);
        self::assertFalse($features['pin']);
        self::assertTrue($features['saved']);
        self::assertTrue($features['pins']);
        self::assertTrue($features['messageInfo']);
    }

    public function testInfoIsTheDocksInfo(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->ana, $this->dm, 'hello');
        $chat->markRead($this->luis, $this->dm, (int) $message->getId());
        $chat->edit($message, 'hello there');

        $answer = $this->ok('GET', $this->messageUrl($message) . '/info', 'ana');
        self::assertSame('people', $answer['mode']);
        self::assertSame(1, $answer['memberCount']);
        self::assertSame(1, $answer['readCount']);
        self::assertSame([$this->luis->getChatPublicId()], array_column($answer['readers'], 'uuid'));
        self::assertTrue($answer['readers'][0]['read']);
        self::assertCount(1, $answer['edits']);
        // Exactly the dock's answer (the same service and the same viewer).
        $expected = $this->get(ChatMessageActions::class)->info($this->ana, $message) + ['edits' => $this->get(ChatEditHistory::class)->edits($message)];
        self::assertSame($expected, $answer);
        // A read-only token reads it too.
        self::assertSame($expected, $this->ok('GET', $this->messageUrl($message) . '/info', 'ana-read'));
    }

    public function testInfoRefusalsAreTheDocksAndOneAuditedNotFound(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->ana, $this->dm, 'hello');
        $deleted = $chat->send($this->ana, $this->dm, 'gone');
        $chat->delete($this->ana, $deleted);
        $other = $chat->send($this->bea, $chat->openDirect($this->bea, $this->luis), 'elsewhere');
        $cases = [
            // Someone else's message (own messages only, as the dock).
            ['luis', $this->messageUrl($message)],
            // A conversation the caller is not in.
            ['bea', $this->messageUrl($message)],
            // A deleted message.
            ['ana', $this->messageUrl($deleted)],
            // Another conversation's message under this conversation's uuid.
            ['ana', $this->conversationUrl() . '/messages/' . $other->getUuid()],
            // Unknown ids.
            ['ana', self::API . '/conversations/00000000-0000-4000-8000-000000000000/messages/' . $message->getUuid()],
            ['ana', $this->conversationUrl() . '/messages/00000000-0000-4000-8000-000000000000'],
        ];
        foreach ($cases as [$token, $url]) {
            self::assertError($this->call('GET', $url . '/info', $token), 404, 'not_found');
        }
        // Outside the request's context.
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('GET', $this->messageUrl($message) . '/info', 'ana'), 404, 'not_found');
        self::assertCount(count($cases) + 1, array_filter($this->denied, static fn ($denied): bool => $denied->reason === 'not_found'));
        self::assertError($this->call('GET', $this->messageUrl($message) . '/info', null), 401, 'invalid_token');
    }

    public function testInfoInAChannelFollowsTheContext(): void
    {
        [$channel, $message] = $this->acmeMessage($this->ana, 'in acme');
        $url                 = self::API . '/conversations/' . $channel->getUuid() . '/messages/' . $message->getUuid() . '/info';
        self::assertError($this->call('GET', $url, 'ana', 'personal'), 404, 'not_found');
        $answer = $this->ok('GET', $url, 'ana', 'org:acme');
        // Every member of the channel but the author (Luis, Bea; a Stranger would not be one).
        self::assertSame(2, $answer['memberCount']);
        self::assertSame(0, $answer['readCount']);
    }

    public function testEditHistory(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->ana, $this->dm, 'first **bold**');
        $chat->edit($message, 'second');
        $chat->edit($message, 'third');

        $revisions = $this->ok('GET', $this->messageUrl($message) . '/revisions', 'ana')['revisions'];
        self::assertCount(2, $revisions);
        // Newest first, bodies as tokens (never HTML).
        self::assertSame($this->get(ChatEditHistory::class)->edits($message)[0]['editedAt'], $revisions[0]['editedAt']);
        self::assertSame(ChatMessageTokens::FORMAT, $revisions[0]['body']['format'] ?? null);
        self::assertStringContainsString('second', (string) json_encode($revisions[0]['body']));
        self::assertStringContainsString('first', (string) json_encode($revisions[1]['body']));
        self::assertStringNotContainsString('<strong>', (string) json_encode($revisions));
        // A read-only token reads it.
        self::assertCount(2, $this->ok('GET', $this->messageUrl($message) . '/revisions', 'ana-read')['revisions']);

        // Another reader of the message: the dock's 403; outsiders, out of context, deleted: the audited 404.
        self::assertError($this->call('GET', $this->messageUrl($message) . '/revisions', 'luis'), 403, 'history_forbidden');
        self::assertError($this->call('GET', $this->messageUrl($message) . '/revisions', 'bea'), 404, 'not_found');
        $chat->delete($this->ana, $message);
        self::assertError($this->call('GET', $this->messageUrl($message) . '/revisions', 'ana'), 404, 'not_found');
        $kept = $chat->send($this->ana, $this->dm, 'kept');
        $chat->edit($kept, 'kept, edited');
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('GET', $this->messageUrl($kept) . '/revisions', 'ana'), 404, 'not_found');
    }

    public function testSaveUnderAnIdempotencyKey(): void
    {
        $message = $this->get(ChatService::class)->send($this->luis, $this->dm, 'keep me');
        $url     = $this->messageUrl($message) . '/save';

        self::assertSame(['saved' => true, 'replayed' => false], $this->keyed('PUT', $url, 'ana', 's-1'));
        // The same key again: a replay, nothing written twice.
        self::assertSame(['saved' => true, 'replayed' => true], $this->keyed('PUT', $url, 'ana', 's-1'));
        // Another key: idempotent target state, still one row.
        self::assertSame(['saved' => true, 'replayed' => false], $this->keyed('PUT', $url, 'ana', 's-2'));
        self::assertSame(1, $this->savedRows($this->ana));
        self::assertCount(1, array_filter($this->events, static fn (object $e): bool => $e instanceof ChatMessageSavedEvent));
        // The key promises this request: another method under it is refused.
        self::assertError($this->call('DELETE', $url, 'ana', 'personal', null, ['Idempotency-Key' => 's-1']), 422, 'idempotency_mismatch');

        self::assertSame(['saved' => false, 'replayed' => false], $this->keyed('DELETE', $url, 'ana', 'u-1'));
        self::assertSame(0, $this->savedRows($this->ana));
        // A lost answer retried after another device saved again: the replay does not undo it.
        self::assertSame(['saved' => true, 'replayed' => false], $this->keyed('PUT', $url, 'ana', 's-3'));
        self::assertSame(['saved' => true, 'replayed' => true], $this->keyed('DELETE', $url, 'ana', 'u-1'));
        self::assertSame(1, $this->savedRows($this->ana));

        $writes = array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof ChatClientApiWriteEvent));
        self::assertSame(
            [['save', false], ['save', true], ['save', false], ['unsave', false], ['save', false], ['unsave', true]],
            array_map(static fn (ChatClientApiWriteEvent $e): array => [$e->action, $e->replayed], $writes),
        );
        self::assertSame($message->getUuid(), $writes[0]->messageUuid);
    }

    public function testSaveRefusals(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->luis, $this->dm, 'keep me');
        $url     = $this->messageUrl($message) . '/save';

        self::assertError($this->call('PUT', $url, 'ana'), 400, 'idempotency_key_required');
        self::assertError($this->call('PUT', $url, 'ana', 'personal', null, ['Idempotency-Key' => 'bad key']), 400, 'idempotency_key_invalid');
        self::assertError($this->call('PUT', $url, 'ana-read', 'personal', null, ['Idempotency-Key' => 'k']), 403, 'insufficient_scope');
        self::assertError($this->call('PUT', $url, null, 'personal', null, ['Idempotency-Key' => 'k']), 401, 'invalid_token');
        // Not a member, another conversation's message, out of context: the audited 404.
        self::assertError($this->call('PUT', $url, 'bea', 'personal', null, ['Idempotency-Key' => 'k']), 404, 'not_found');
        // A line is not savable (the dock's SAVE rule): 404, as the dock.
        $chat->pin($this->ana, $message, true);
        $line = $this->lastMessage();
        self::assertSame(ChatMessage::KIND_PIN, $line->getKind());
        self::assertError($this->call('PUT', $this->messageUrl($line) . '/save', 'ana', 'personal', null, ['Idempotency-Key' => 'k-line']), 404, 'not_found');
        // The cap (3).
        foreach (['a', 'b', 'c'] as $text) {
            $this->keyed('PUT', $this->messageUrl($chat->send($this->luis, $this->dm, $text)) . '/save', 'ana', 'cap-' . $text);
        }
        self::assertError($this->call('PUT', $url, 'ana', 'personal', null, ['Idempotency-Key' => 'k-cap']), 422, 'too_many_saved');
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('DELETE', $url, 'ana', 'personal', null, ['Idempotency-Key' => 'k-hidden']), 404, 'not_found');
        self::assertSame(3, $this->savedRows($this->ana));
    }

    public function testTheSavedListHidesWhatTheCallerMayNoLongerSee(): void
    {
        $chat  = $this->get(ChatService::class);
        $first = $chat->send($this->luis, $this->dm, 'first');
        $this->keyed('PUT', $this->messageUrl($first) . '/save', 'ana', 's-first');
        [$channel, $inAcme] = $this->acmeMessage($this->luis, 'acme news');
        $this->keyed('PUT', $this->messageUrl($inAcme) . '/save', 'ana', 's-acme', 'org:acme');

        $page = $this->ok('GET', self::API . '/saved', 'ana', 'org:acme');
        self::assertSame([$inAcme->getUuid(), $first->getUuid()], array_map(static fn (array $item): string => $item['message']['uuid'], $page['items']));
        self::assertSame(['uuid' => $channel->getUuid(), 'kind' => 'channel', 'title' => '#Acme'], $page['items'][0]['conversation']);
        self::assertSame(['uuid' => $this->dm->getUuid(), 'kind' => 'direct', 'title' => 'Luis'], $page['items'][1]['conversation']);
        self::assertNull($page['nextCursor']);
        // A read-only token reads the list.
        self::assertCount(2, $this->ok('GET', self::API . '/saved', 'ana-read', 'org:acme')['items']);

        // The personal context leaves the Acme channel out.
        self::assertSame([$first->getUuid()], array_map(static fn (array $item): string => $item['message']['uuid'], $this->ok('GET', self::API . '/saved', 'ana')['items']));

        // Ana loses the channel: hidden, not removed; back with the access.
        $this->rename($this->ana, 'Stranger Ana', $channel);
        self::assertSame([$first->getUuid()], array_map(static fn (array $item): string => $item['message']['uuid'], $this->ok('GET', self::API . '/saved', 'ana', 'org:acme')['items']));
        self::assertError($this->call('DELETE', $this->messageUrl($inAcme) . '/save', 'ana', 'org:acme', null, ['Idempotency-Key' => 'u-acme']), 404, 'not_found');
        self::assertSame(2, $this->savedRows($this->ana));
        $this->rename($this->ana, 'Ana', $channel);
        self::assertCount(2, $this->ok('GET', self::API . '/saved', 'ana', 'org:acme')['items']);

        // A deleted message is never listed.
        $chat->delete($this->luis, $first);
        self::assertSame([$inAcme->getUuid()], array_map(static fn (array $item): string => $item['message']['uuid'], $this->ok('GET', self::API . '/saved', 'ana', 'org:acme')['items']));
        // Another person's list is theirs.
        self::assertSame([], $this->ok('GET', self::API . '/saved', 'luis')['items']);
    }

    public function testTheSavedListPages(): void
    {
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($this->bea, $this->luis);
        // More rows than the cap (asked on save only, never on the list), written straight.
        for ($i = 0; $i < ChatMessageActions::SAVED_PAGE + 2; ++$i) {
            $this->em->persist(new ChatSavedMessage($chat->send($this->luis, $dm, 'm' . $i), $this->bea));
        }
        $this->em->flush();
        $first = $this->ok('GET', self::API . '/saved', 'bea');
        self::assertCount(ChatMessageActions::SAVED_PAGE, $first['items']);
        self::assertIsString($first['nextCursor']);
        $second = $this->ok('GET', self::API . '/saved?cursor=' . rawurlencode($first['nextCursor']), 'bea');
        self::assertCount(2, $second['items']);
        self::assertNull($second['nextCursor']);
        foreach (['nope', 'czEuNDI', str_repeat('A', 65)] as $cursor) {
            self::assertError($this->call('GET', self::API . '/saved?cursor=' . $cursor, 'bea'), 400, 'invalid_cursor');
        }
        self::assertError($this->call('GET', self::API . '/saved?cursor[]=1', 'bea'), 400, 'invalid_cursor');
    }

    public function testPinsUnderAnIdempotencyKey(): void
    {
        $message = $this->get(ChatService::class)->send($this->luis, $this->dm, 'pin me');
        $url     = $this->messageUrl($message) . '/pin';

        self::assertSame(['pins' => [], 'canPin' => true], $this->ok('GET', $this->conversationUrl() . '/pins', 'ana'));
        $answer = $this->keyed('POST', $url, 'ana', 'p-1');
        self::assertSame([$message->getUuid()], array_column($answer['pins'], 'uuid'));
        self::assertTrue($answer['pins'][0]['pinned']);
        self::assertTrue($answer['canPin']);
        self::assertFalse($answer['replayed']);
        self::assertTrue($this->keyed('POST', $url, 'ana', 'p-1')['replayed']);
        // Again under another key: the target state, no second line.
        self::assertFalse($this->keyed('POST', $url, 'luis', 'p-2')['replayed']);
        self::assertSame(1, $this->pinLines());
        self::assertSame([$message->getUuid()], array_column($this->ok('GET', $this->conversationUrl() . '/pins', 'luis')['pins'], 'uuid'));

        $answer = $this->keyed('DELETE', $url, 'ana', 'p-3');
        self::assertSame([], $answer['pins']);
        self::assertSame(1, $this->pinLines());
        $writes = array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof ChatClientApiWriteEvent));
        self::assertSame([['pin', false], ['pin', true], ['pin', false], ['unpin', false]], array_map(static fn (ChatClientApiWriteEvent $e): array => [$e->action, $e->replayed], $writes));

        // A read-only token reads the pins and may not pin.
        self::assertSame(['pins' => [], 'canPin' => false], $this->ok('GET', $this->conversationUrl() . '/pins', 'ana-read'));
        self::assertError($this->call('POST', $url, 'ana-read', 'personal', null, ['Idempotency-Key' => 'k']), 403, 'insufficient_scope');
    }

    /**
     * 2.32 race fix (shared with the dock): a pin committed by another request after this one read the message is seen
     * under the conversation's lock, so no second "pinned a message" line is written and the first pin time stays.
     */
    public function testAPinReadsTheMessageAgainUnderTheLock(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->luis, $this->dm, 'pin me');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET pinned_at = ? WHERE id = ?', ['2026-12-01 10:00:00', $message->getId()]);
        self::assertNull($message->getPinnedAt(), 'this request still holds the message as it read it');

        self::assertFalse($chat->pinWith($this->ana, $message, true));
        self::assertSame(0, $this->pinLines());
        self::assertSame('2026-12-01 10:00:00', $this->em->getConnection()->fetchOne('SELECT pinned_at FROM nowo_chat_message WHERE id = ?', [$message->getId()]), 'the first pin time stays');
        // The other way round: an unpin committed meanwhile.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET pinned_at = NULL WHERE id = ?', [$message->getId()]);
        self::assertFalse($chat->pinWith($this->ana, $message, false));
        self::assertTrue($chat->pinWith($this->ana, $message, true));
        self::assertSame(1, $this->pinLines());
    }

    /**
     * Audit ZOU-L1: a delete committed between the first read and the lock. Under the lock the message is a tombstone,
     * so both the dock's pin() and the client API's keyed pinWith() answer not_pinnable, write no pin and no line, and
     * the key's claim is rolled back with the unit.
     */
    public function testAPinOfAMessageDeletedMeanwhileWritesNothing(): void
    {
        $chat        = $this->get(ChatService::class);
        $idempotency = $this->get(ChatIdempotency::class);
        $connection  = $this->em->getConnection();
        $ana         = $this->ana;
        $writes      = [
            'dock'       => static fn (ChatMessage $message) => $chat->pin($ana, $message, true),
            'client API' => static fn (ChatMessage $message) => $idempotency->run(
                $ana,
                'client:zou-l1',
                ChatIdempotency::hash(['client:pin', $message->getUuid(), true]),
                static function (Closure $before, Closure $after) use ($chat, $ana, $message): array {
                    $chat->pinWith($ana, $message, true, $before, $after);

                    return [$message];
                },
            ),
        ];
        foreach ($writes as $path => $write) {
            $message = $chat->send($this->luis, $this->dm, 'deleted meanwhile');
            $connection->executeStatement('UPDATE nowo_chat_message SET deleted_at = ?, body = ? WHERE id = ?', ['2026-12-01 10:00:00', '', $message->getId()]);
            self::assertTrue($message->isPinnable(), 'this request still holds the message as it read it');
            try {
                $write($message);
                self::fail($path . ': not refused');
            } catch (InvalidArgumentException $refused) {
                self::assertSame('not_pinnable', $refused->getMessage(), $path);
            }
            self::assertNull($connection->fetchOne('SELECT pinned_at FROM nowo_chat_message WHERE id = ?', [$message->getId()]), $path);
            self::assertSame(0, $this->pinLines(), $path);
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_idempotency'), 'the claim was rolled back');
    }

    /**
     * A key claimed by another request (the claim answers false): the unit writes nothing.
     */
    public function testAKeyClaimedElsewhereWritesNothing(): void
    {
        $message = $this->get(ChatService::class)->send($this->luis, $this->dm, 'claimed');
        foreach ([
            fn (): bool => $this->get(ChatService::class)->pinWith($this->ana, $message, true, static fn (): bool => false),
            fn (): bool => $this->get(ChatMessageActions::class)->markSaved($this->ana, $message, true, static fn (): bool => false),
        ] as $write) {
            try {
                $write();
                self::fail('not refused');
            } catch (ChatIdempotencyConflict) {
            }
        }
        self::assertSame(0, $this->pinLines());
        self::assertSame(0, $this->savedRows($this->ana));
    }

    public function testPinRefusals(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->luis, $this->dm, 'pin me');
        $url     = $this->messageUrl($message) . '/pin';
        self::assertError($this->call('POST', $url, 'ana'), 400, 'idempotency_key_required');
        self::assertError($this->call('POST', $url, 'bea', 'personal', null, ['Idempotency-Key' => 'k']), 404, 'not_found');
        self::assertError($this->call('GET', $this->conversationUrl() . '/pins', 'bea'), 404, 'not_found');
        // A thread reply and a line are not pinnable.
        $reply = $this->get(ChatThreads::class)->reply($this->luis, $message, 'reply', 'seed-reply')[0];
        self::assertError($this->call('POST', $this->messageUrl($reply) . '/pin', 'ana', 'personal', null, ['Idempotency-Key' => 'k-reply']), 422, 'not_pinnable');
        $this->keyed('POST', $url, 'ana', 'k-pin');
        self::assertError($this->call('POST', $this->messageUrl($this->lastMessage()) . '/pin', 'ana', 'personal', null, ['Idempotency-Key' => 'k-line']), 422, 'not_pinnable');
        // A channel without a pin policy: nobody pins, as on the dock.
        [$channel, $inAcme] = $this->acmeMessage($this->luis, 'acme');
        self::assertFalse($this->ok('GET', self::API . '/conversations/' . $channel->getUuid() . '/pins', 'ana', 'org:acme')['canPin']);
        self::assertError($this->call('POST', $this->messageUrl($inAcme) . '/pin', 'ana', 'org:acme', null, ['Idempotency-Key' => 'k-acme']), 403, 'pin_forbidden');
        // The channel outside the request's context, and the DM hidden by it.
        self::assertError($this->call('GET', self::API . '/conversations/' . $channel->getUuid() . '/pins', 'ana', 'personal'), 404, 'not_found');
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('GET', $this->conversationUrl() . '/pins', 'ana'), 404, 'not_found');
        self::assertError($this->call('DELETE', $url, 'ana', 'personal', null, ['Idempotency-Key' => 'k-hidden']), 404, 'not_found');
        self::assertSame(1, $this->pinLines());
    }

    public function testLinksOfAMessage(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->luis, $this->dm, 'link me');
        $answer  = $this->ok('GET', $this->messageUrl($message) . '/link', 'ana-read');
        self::assertSame('https://chat.example.test/messages/' . $this->dm->getUuid() . '#m-' . $message->getUuid(), $answer['webUrl']);
        self::assertSame('/chat/' . $this->dm->getUuid() . '?message=' . $message->getUuid(), $answer['path']);
        // The message row's webUrl is the same.
        self::assertSame($answer['webUrl'], $this->ok('GET', $this->messageUrl($message), 'ana')['message']['webUrl']);
        self::assertError($this->call('GET', $this->messageUrl($message) . '/link', 'bea'), 404, 'not_found');
        $chat->delete($this->luis, $message);
        self::assertError($this->call('GET', $this->messageUrl($message) . '/link', 'ana'), 404, 'not_found');
    }

    public function testResolveALink(): void
    {
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($this->luis, $this->dm, 'open me');
        $webUrl  = 'https://chat.example.test/messages/' . $this->dm->getUuid() . '#m-' . $message->getUuid();
        $path    = '/chat/' . $this->dm->getUuid() . '?message=' . $message->getUuid();
        foreach ([$webUrl, $path, 'https://chat.example.test' . $path, 'https://chat.example.test' . $path . '&x=1#nowo-chat-latest'] as $link) {
            $answer = $this->ok('GET', $this->resolveUrl($link), 'ana-read');
            self::assertSame(['uuid' => $this->dm->getUuid(), 'kind' => 'direct', 'title' => 'Luis'], $answer['conversation'], $link);
            self::assertSame($message->getUuid(), $answer['message']['uuid']);
        }
        $other = $chat->send($this->bea, $chat->openDirect($this->bea, $this->luis), 'elsewhere');
        $none  = [
            // Not this message's link (the message uuid alone is not enough).
            'https://evil.example/whatever/' . $message->getUuid(),
            '/chat/' . $this->dm->getUuid(),
            '/chat/' . $other->getConversation()->getUuid() . '?message=' . $message->getUuid(),
            '/chat/' . $this->dm->getUuid() . '/x?message=' . $message->getUuid(),
            // A message the caller may not read.
            '/chat/' . $other->getConversation()->getUuid() . '?message=' . $other->getUuid(),
            'https://chat.example.test/messages/' . $other->getConversation()->getUuid() . '#m-' . $other->getUuid(),
            // Unknown.
            '/chat/' . $this->dm->getUuid() . '?message=00000000-0000-4000-8000-000000000000',
        ];
        foreach ($none as $link) {
            self::assertError($this->call('GET', $this->resolveUrl($link), 'ana'), 404, 'not_found');
        }
        // Bea's own link resolves for Bea only.
        self::assertSame($other->getUuid(), $this->ok('GET', $this->resolveUrl('/chat/' . $other->getConversation()->getUuid() . '?message=' . $other->getUuid()), 'bea')['message']['uuid']);
        // A link without any uuid: the plain 404, no denial event (audit ZOU-L2); a uuid that names nothing: audited.
        $denied = count($this->denied);
        self::assertError($this->call('GET', $this->resolveUrl('https://example.org/some/page?q=1'), 'ana'), 404, 'not_found');
        self::assertCount($denied, $this->denied);
        self::assertError($this->call('GET', $this->resolveUrl('/chat/' . $this->dm->getUuid() . '?message=00000000-0000-4000-8000-000000000000'), 'ana'), 404, 'not_found');
        self::assertCount($denied + 1, $this->denied);
        foreach (['', str_repeat('a', 2049), "/chat/x\n"] as $bad) {
            self::assertError($this->call('GET', $this->resolveUrl($bad), 'ana'), 400, 'invalid_url');
        }
        self::assertError($this->call('GET', self::API . '/links/resolve', 'ana'), 400, 'invalid_url');
        self::assertError($this->call('GET', self::API . '/links/resolve?url[]=x', 'ana'), 400, 'invalid_url');
        // A deleted message answers its tombstone; out of context: 404.
        $chat->delete($this->luis, $message);
        self::assertTrue($this->ok('GET', $this->resolveUrl($path), 'ana')['message']['deleted']);
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('GET', $this->resolveUrl($webUrl), 'ana'), 404, 'not_found');
    }

    public function testResolveAChannelLinkInItsContextOnly(): void
    {
        [$channel, $message] = $this->acmeMessage($this->luis, 'acme link');
        $link                = '/chat/' . $channel->getUuid() . '?message=' . $message->getUuid();
        self::assertError($this->call('GET', $this->resolveUrl($link), 'ana', 'personal'), 404, 'not_found');
        self::assertSame('#Acme', $this->ok('GET', $this->resolveUrl($link), 'ana', 'org:acme')['conversation']['title']);
        $webUrl = $this->ok('GET', $this->messageUrl($message) . '/link', 'ana', 'org:acme')['webUrl'];
        self::assertSame($message->getUuid(), $this->ok('GET', $this->resolveUrl((string) $webUrl), 'ana', 'org:acme')['message']['uuid']);
    }

    /**
     * Worker mode (kernel reset false): two people in two contexts on one kernel never see each other's answers.
     */
    public function testOneKernelServesManyCallers(): void
    {
        $chat     = $this->get(ChatService::class);
        $mine     = $chat->send($this->ana, $this->dm, 'mine');
        [, $acme] = $this->acmeMessage($this->luis, 'acme');
        $this->keyed('PUT', $this->messageUrl($acme) . '/save', 'ana', 'w-acme', 'org:acme');
        for ($round = 0; $round < 40; ++$round) {
            self::assertSame(1, $this->ok('GET', $this->messageUrl($mine) . '/info', 'ana')['memberCount']);
            self::assertError($this->call('GET', $this->messageUrl($mine) . '/info', 'luis'), 404, 'not_found');
            self::assertSame([], $this->ok('GET', self::API . '/saved', 'ana')['items']);
            self::assertCount(1, $this->ok('GET', self::API . '/saved', 'ana', 'org:acme')['items']);
            self::assertSame([], $this->ok('GET', self::API . '/saved', 'luis', 'org:acme')['items']);
        }
    }

    /**
     * @return array{ChatConversation, ChatMessage} The Acme channel (as Ana's) and a message in it
     */
    private function acmeMessage(TestUser $author, string $text): array
    {
        $chat    = $this->get(ChatService::class);
        $channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));

        return [$channel, $chat->send($author, $channel, $text)];
    }

    /**
     * Renames a person (the channel provider refuses `Stranger …`: they left the project), in the database and in the
     * instance the host's directory answers, and drops the cached recipients (as a host does when it revokes access).
     */
    private function rename(TestUser $user, string $name, ChatConversation $channel): void
    {
        $this->em->getConnection()->executeStatement('UPDATE test_user SET name = ? WHERE id = ?', [$name, $user->getId()]);
        $this->em->clear();
        $this->ana  = $this->em->find(TestUser::class, $this->ana->getId()) ?? self::fail('ana');
        $this->luis = $this->em->find(TestUser::class, $this->luis->getId()) ?? self::fail('luis');
        $this->bea  = $this->em->find(TestUser::class, $this->bea->getId()) ?? self::fail('bea');
        $found      = $this->get(ChatDirectoryInterface::class)->findByPublicId($user->getChatPublicId());
        if ($found instanceof TestUser) {
            (new ReflectionProperty(TestUser::class, 'name'))->setValue($found, $name);
        }
        $this->get(ChatRecipients::class)->forget($channel);
    }

    /**
     * @return array<string, mixed>
     */
    private function keyed(string $method, string $url, string $token, string $key, string $context = 'personal'): array
    {
        $response = $this->call($method, $url, $token, $context, null, ['Idempotency-Key' => $key]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return self::decode($response);
    }

    private function savedRows(TestUser $user): int
    {
        return count(array_filter(
            $this->em->getRepository(ChatSavedMessage::class)->findAll(),
            static fn (ChatSavedMessage $row): bool => $row->getUser()->getChatPublicId() === $user->getChatPublicId(),
        ));
    }

    private function pinLines(): int
    {
        return count($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $this->dm, 'kind' => ChatMessage::KIND_PIN]));
    }

    private function lastMessage(): ChatMessage
    {
        return $this->em->getRepository(ChatMessage::class)->findOneBy(['conversation' => $this->dm], ['id' => 'DESC']) ?? self::fail('no message');
    }

    private function resolveUrl(string $link): string
    {
        return self::API . '/links/resolve?url=' . rawurlencode($link);
    }

    private function conversationUrl(): string
    {
        return self::API . '/conversations/' . $this->dm->getUuid();
    }

    private function messageUrl(ChatMessage $message): string
    {
        return self::API . '/conversations/' . $message->getConversation()->getUuid() . '/messages/' . $message->getUuid();
    }
}
