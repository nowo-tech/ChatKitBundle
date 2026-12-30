<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Contract\ChatMentionInboxInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Contract\ChatQueryInterface;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Event\ChatMentionsErasedEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Notification\ChatNotificationPreviews;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace_recursive;
use function array_values;
use function assert;
use function count;
use function get_debug_type;
use function implode;
use function json_decode;
use function json_encode;
use function md5;
use function preg_replace;
use function rawurlencode;
use function sprintf;
use function str_contains;
use function strtr;

use const ARRAY_FILTER_USE_BOTH;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * 2.51 (spec 028, D16): the expired messages a hold keeps show in no reader. The same story is played twice from an empty
 * database, once with the expired messages deleted and once with them held; every answer has to be the same, row ids and
 * cursors included.
 */
final class ChatHoldReadersTest extends HoldTestCase
{
    use ClientApiCalls;

    private const string OLD = 'zebracorn';

    private KernelBrowser $client;

    private string $csrf = '';

    /** @var array<string, string> uuid => stable name */
    private array $names = [];

    protected function chatKitConfig(): array
    {
        $limits = ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000];

        return array_replace_recursive(self::clientApiConfig(['client_api' => ['writes' => true, 'limits' => $limits]]), self::channelsConfig(), ['profiles' => ['default' => [
            'attachments'  => ['enabled' => true, 'scanner' => TestScanner::class],
            'search'       => ['enabled' => true],
            'message_menu' => [
                'forward'      => ['enabled' => true, 'max_targets' => 2],
                'threads'      => ['enabled' => true, 'broadcast' => true],
                'edit_history' => ['enabled' => true, 'max_revisions' => 2],
                'message_info' => ['enabled' => true],
                'save'         => ['enabled' => true],
            ],
        ]]]);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAHeldConversationAnswersLikeOneWhoseExpiredMessagesWereDeleted(): void
    {
        $deleted = $this->play(false);
        $this->tearDown();
        $this->setUp();
        $held = $this->play(true);

        self::assertSame(array_keys($deleted), array_keys($held));
        $different = [];
        foreach ($deleted as $reader => $answer) {
            if ($answer !== $held[$reader]) {
                $at                 = max(0, strspn($answer ^ $held[$reader], "\0") - 120);
                $different[$reader] = [substr($answer, $at, 400), substr($held[$reader], $at, 400)];
            }
        }
        self::assertSame([], $different, 'deleted, held');
    }

    /**
     * Plays the story, checks that the readers showed the old messages, runs the purge and asks every reader.
     *
     * @return array<string, string> reader => answer
     */
    private function play(bool $held): array
    {
        // One moment for the whole play: conversations are listed by the second of their last activity, so two that are
        // written in one second in one play and in two seconds in the other would change places.
        Clock::set(new MockClock());
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        foreach (['ana' => $ana, 'luis' => $luis] as $token => $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
            $this->tokens()->grant($token, $user, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        }
        $places = [
            'personal' => $this->direct($ana, $luis),
            'org:acme' => $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member])->getConversation(),
        ];
        $elsewhere = $this->direct($ana, $this->user('Eve'));
        $old       = [];
        $live      = [];
        foreach ($places as $context => $place) {
            [$old[$context], $live[$context]] = $this->fill($place, $elsewhere, $ana, $luis);
        }
        $this->expire(...array_merge(...array_values($old)));
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_read_mark SET read_at = ? WHERE up_to_message_id < ?', ['2000-01-01 00:00:00', $live['personal'][0]->getId()]);
        $this->nameEverything();

        $before = $this->read($ana, $luis, $places, $old, $live);
        $shown  = array_keys(array_filter($before, self::shows(...), ARRAY_FILTER_USE_BOTH));
        // Search shows nothing past the retention, purged or not: it is only compared.
        foreach (['messages', 'thread', 'pins', 'links', 'pinned-links', 'files', 'saved', 'revisions', 'export', 'query', 'mentions', 'preview', 'page'] as $kind) {
            self::assertNotSame([], array_filter($shown, static fn (string $reader): bool => str_contains($reader, $kind)), sprintf('no reader of "%s" showed an old message before the purge', $kind));
        }

        if ($held) {
            $this->hold()->conversations = array_values(array_map(static fn (ChatConversation $place): string => $place->getUuid(), $places));
        }
        $this->purge();
        foreach (array_merge(...array_values($old)) as $message) {
            self::assertSame($held, $this->isHidden($message->getUuid()));
            self::assertSame($held, $this->message($message->getUuid()) instanceof ChatMessage);
        }
        $after = $this->read($ana, $luis, $places, $old, $live);
        foreach ($after as $reader => $answer) {
            self::assertFalse(self::shows($answer, $reader), $reader . "\n" . $answer);
        }
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $after += $this->act($places, $old, $live);
        $after['realtime'] = $this->stable($realtime->published);

        // And once more: after what people did, and after the next run of the purge.
        $this->purge();
        foreach ($this->read($ana, $luis, $places, $old, $live) as $reader => $answer) {
            $after['again ' . $reader] = $answer;
        }

        // Then the host erases a person: what it is told, what open pages get, and every reader after it.
        $told                = $this->record(ChatMentionsErasedEvent::class);
        $realtime->published = [];
        $privacy             = $this->get(ChatPersonalData::class);
        $after['erased']     = $this->stable([$privacy->eraseMentions($luis), $privacy->erase($luis), $told->events, $realtime->published]);
        foreach ($this->read($ana, $luis, $places, $old, $live) as $reader => $answer) {
            $after['erased ' . $reader] = $answer;
        }

        return array_combine(array_map(fn (string $reader): string => strtr($reader, $this->names), array_keys($after)), $after);
    }

    /**
     * Everything that may hang on a message, on old ones and on new ones.
     *
     * @return array{list<ChatMessage>, list<ChatMessage>} The old messages, the live ones
     */
    private function fill(ChatConversation $place, ChatConversation $elsewhere, TestUser $ana, TestUser $luis): array
    {
        $chat    = $this->get(ChatService::class);
        $threads = $this->get(ChatThreads::class);
        $facade  = $this->get(ChatMessagingInterface::class);
        $files   = $this->get(ChatAttachments::class);
        $actions = $this->get(ChatMessageActions::class);

        $root        = $this->say($ana, $place, sprintf('%s root @[Luis](%s) https://old.example.test/%1$s', self::OLD, $luis->getChatPublicId()));
        [$reply]     = $threads->reply($luis, $root, self::OLD . ' reply', 'r-' . $place->getId());
        [$broadcast] = $threads->reply($ana, $root, self::OLD . ' broadcast', 'b-' . $place->getId(), broadcast: true);
        $plain       = $this->say($luis, $place, self::OLD . ' first text');
        $chat->edit($plain, self::OLD . ' edited');
        $chat->toggleReaction($ana, $plain, '👍');
        $chat->pin($ana, $plain, true);
        $actions->markSaved($ana, $plain, true);
        $actions->markSaved($luis, $root, true);
        $withFile = $this->sent($files->send($ana, $place->getUuid(), self::OLD . ' file', [$this->attach($ana, $place, 'old bytes', self::OLD . '.txt')])->uuid);
        $gone     = $this->say($ana, $place, self::OLD . ' deleted');
        $facade->delete($ana, $place->getUuid(), $gone->getUuid());
        $last = $this->say($ana, $place, self::OLD . ' last');
        $chat->markRead($luis, $place, (int) $last->getId());
        $conversation = $this->em->find(ChatConversation::class, $place->getId()) ?? self::fail('conversation');
        $anaRow       = $this->em->find(TestUser::class, $ana->getId()) ?? self::fail('user');
        foreach ([self::OLD => new DateTimeImmutable('2000-01-01'), 'fresh' => null] as $title => $at) {
            $this->em->persist(new ChatConversationLink($conversation, $anaRow, 'https://' . $title . '.example.test/', $title . '.example.test', $title, $at ?? new DateTimeImmutable()));
        }
        $this->em->flush();

        $live       = $this->say($luis, $place, 'fresh one https://fresh.example.test/ @[Ana](' . $ana->getChatPublicId() . ')');
        [$answer]   = $threads->reply($ana, $live, 'fresh reply', 'f-' . $place->getId());
        $second     = $this->sent($files->send($luis, $place->getUuid(), 'fresh file', [$this->attach($luis, $place, 'new bytes')])->uuid);
        $forwarded  = $this->say($ana, $elsewhere, 'copy');
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE nowo_chat_message SET forwarded_from_message_id = ? WHERE id = ?', [$plain->getId(), $forwarded->getId()]);

        return [[$root, $reply, $broadcast, $plain, $withFile, $gone, $last], [$live, $answer, $second]];
    }

    /**
     * Asks every reader.
     *
     * @param array<string, ChatConversation> $places
     * @param array<string, list<ChatMessage>> $old
     * @param array<string, list<ChatMessage>> $live
     *
     * @return array<string, string>
     */
    private function read(TestUser $ana, TestUser $luis, array $places, array $old, array $live): array
    {
        $answers = [];
        foreach (['ana' => $ana, 'luis' => $luis] as $token => $viewer) {
            $this->login($viewer);
            foreach (['/chat/api/conversations', '/chat/api/saved', '/chat/api/search?q=' . self::OLD, '/chat/search/results?q=' . self::OLD . '&scope=all', '/chat/api/sidebar', '/chat/api/forward-targets?q=', '/chat', '/chat/saved', '/chat/search?q=' . self::OLD] as $url) {
                $answers[$token . ' web ' . $url] = $this->web('GET', $url);
            }
            foreach ($places as $context => $place) {
                $base = '/conversations/' . $place->getUuid();
                $ids  = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), [...$old[$context], ...$live[$context]]);
                $urls = [$base, $base . '/members', $base . '/pins', $base . '/links', $base . '/links?q=' . self::OLD, $base . '/pinned-links', $base . '/files', $base . '/messages'];
                foreach ($ids as $id) {
                    // Older and newer pages from every message, "load older" from the first live one included.
                    $urls[] = $base . '/messages?before=' . $id;
                    $urls[] = $base . '/messages?after=' . $id;
                }
                $urls[] = $base . '/unfurls?messages=' . implode(',', array_map(static fn (ChatMessage $message): string => $message->getUuid(), $old[$context]));
                foreach ([...$old[$context], ...$live[$context]] as $message) {
                    foreach (['', '/info', '/revisions', '/thread'] as $part) {
                        $urls[] = $base . '/messages/' . $message->getUuid() . $part;
                    }
                }
                foreach ($urls as $url) {
                    $answers[$token . ' web ' . $url]               = $this->web('GET', '/chat/api' . $url);
                    $answers[$token . ' client ' . $context . $url] = $this->api('GET', $url, $token, $context);
                }
                $answers[$token . ' page ' . $context] = $this->web('GET', '/chat/' . $place->getUuid());
                foreach (['/conversations', '/mentions', '/saved', '/me', '/search?q=' . self::OLD, '/forward-targets?q='] as $url) {
                    $answers[$token . ' client ' . $context . $url] = $this->api('GET', $url, $token, $context);
                }
                foreach ($old[$context] as $message) {
                    $answers[$token . ' preview ' . $message->getUuid()] = $this->stable($this->answer(fn (): array => [
                        $this->get(ChatNotificationPreviews::class)->preview($viewer, $message->getUuid(), ChatPreviewLevel::Text, $context),
                        $this->get(ChatNotificationPreviews::class)->canRead($viewer, $message->getUuid()),
                    ]));
                }
                $query                                  = $this->get(ChatQueryInterface::class);
                $answers[$token . ' query ' . $context] = $this->stable($this->answer(fn (): array => [
                    $query->conversationsFor($viewer), $query->conversation($viewer, $place->getUuid()), $query->messages($viewer, $place->getUuid()),
                    $query->messages($viewer, $place->getUuid(), 2, $live[$context][0]->getId()), $query->unreadCounts($viewer, [$place->getUuid()]),
                    $query->channelBodyLength([(string) $place->getChannelKey()]), $query->directBodyLengthByAuthors([$viewer->getChatPublicId()]),
                    $this->get(ChatSharedFilesInterface::class)->sharedFiles($viewer, $place->getUuid()),
                ]));
            }
            $key                                     = (string) $places['org:acme']->getChannelKey();
            $inbox                                   = $this->get(ChatMentionInboxInterface::class);
            $answers[$token . ' mentions of a host'] = $this->stable([$inbox->mentions($viewer, [$key], false, 50), $inbox->countMentions($viewer, [$key], false), $inbox->countMentions($viewer, [$key], false, true)]);
            $search                                  = $this->get(ChatMessageSearch::class);
            $answers[$token . ' search of a host']   = $this->stable(count($search->search($viewer, $search->query(self::OLD))->hits));
            $answers[$token . ' export']             = $this->stable($this->get(ChatPersonalData::class)->export($viewer));
        }

        return $answers;
    }

    /**
     * What people do with the uuid of an old message (an open tab, a permalink), and in a thread that stays.
     *
     * @param array<string, ChatConversation> $places
     * @param array<string, list<ChatMessage>> $old
     * @param array<string, list<ChatMessage>> $live
     *
     * @return array<string, string>
     */
    private function act(array $places, array $old, array $live): array
    {
        $answers = [];
        foreach ($places as $context => $place) {
            $base = '/conversations/' . $place->getUuid();
            foreach ([...$old[$context], $live[$context][0]] as $message) {
                $uuid = $message->getUuid();
                $url  = $base . '/messages/' . $uuid;
                foreach ([['POST', '/reactions', ['emoji' => '🎉']], ['POST', '/pin', []], ['PUT', '/save', []], ['POST', '/link', []], ['POST', '/unread', []], ['POST', '/thread', ['text' => 'late', 'body' => 'late']], ['POST', '/thread/read', []], ['DELETE', '/unfurls', []], ['PATCH', '', ['text' => 'late', 'body' => 'late']], ['DELETE', '', []]] as $i => [$method, $part, $body]) {
                    $answers['act web ' . $method . $part . $uuid]    = $this->web($method, '/chat/api' . $url . $part, $body);
                    $answers['act client ' . $method . $part . $uuid] = $this->api($method, $url . $part, 'luis', $context, $body, $i . '-' . $uuid);
                }
                $answers['act resolve ' . $uuid] = $this->api('GET', '/links/resolve?url=' . rawurlencode('https://localhost/chat/' . $place->getUuid() . '?message=' . $uuid), 'luis', $context);
            }
            $answers['act read ' . $context] = $this->web('POST', '/chat/api' . $base . '/read', ['messageId' => $old[$context][0]->getId()]);
        }

        return $answers;
    }

    private function login(TestUser $user): void
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/page');
        /** @var array{csrf: string} $config */
        $config     = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $config['csrf'];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function web(string $method, string $url, ?array $body = null): string
    {
        $this->client->request($method, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'web-' . md5($method . $url)], content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();

        return $this->stable([$response->getStatusCode(), (string) $response->getContent()]);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function api(string $method, string $url, string $token, string $context, ?array $body = null, string $key = ''): string
    {
        $response = $this->call($method, '/api/chat/v1' . $url, $token, $context, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR), $key === '' ? [] : ['Idempotency-Key' => $key]);

        return $this->stable([$response->getStatusCode(), (string) $response->getContent()]);
    }

    /**
     * Whether an answer has the text of an old message (a search repeats the word it was asked for).
     */
    private static function shows(string $answer, string $reader): bool
    {
        return str_contains($answer, self::OLD) && (!str_contains($reader, 'q=' . self::OLD) || str_contains($answer, 'broadcast'));
    }

    private function answer(callable $ask): mixed
    {
        try {
            return $ask();
        } catch (Throwable $refused) {
            return get_debug_type($refused);
        }
    }

    /**
     * Every uuid of the story by the order its row was stored in, so that both plays name the same thing alike.
     */
    private function nameEverything(): void
    {
        $this->names = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach (['uuid', 'chatPublicId', 'publicId'] as $field) {
                if ($metadata->hasField($field)) {
                    foreach ($this->em->getConnection()->fetchFirstColumn(sprintf('SELECT %s FROM %s ORDER BY id', $metadata->getColumnName($field), $metadata->getTableName())) as $i => $uuid) {
                        $this->names[(string) $uuid] = sprintf('<%s %d>', $metadata->getTableName(), $i);
                    }
                }
            }
        }
    }

    /**
     * An answer without what differs between two plays of the same story: random ids, tokens and times.
     */
    private function stable(mixed $answer): string
    {
        $text = strtr((string) json_encode($answer, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $this->names);

        // Tokens first: a part of one may look like a number.
        return (string) preg_replace([
            '/(csrf|_token|token|value|sig|signature)(\W{1,12})[\w.\/+=-]{16,}/', '/[\w-]{24,}\.[\w-]{24,}(?:\.[\w-]{20,})?/',
            '/\d{10}[^s]{1,14}s=[\w-]+/', '/request_id\W{1,8}[0-9a-f]{32}/', '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f-]{22}/',
            '/\d{4}-\d\d-\d\d[T ]\d\d:\d\d[\d:.+Z-]*/', '/\b\d{12,}\b/', '/\b\d{1,2}:\d\d\b/',
        ], ['$1$2<random>', '<random>', '<signed>', '<request>', '<uuid>', '<time>', '<number>', '<clock>'], $text);
    }
}
