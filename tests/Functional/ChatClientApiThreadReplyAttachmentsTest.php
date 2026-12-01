<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Event\ChatThreadReplyEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function range;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_THROW_ON_ERROR;

/**
 * 2.14.1 (Beacon Desktop report): a client API thread reply attaches its `attachments` exactly as a send does. 2.7 to
 * 2.14.0 accepted the field on a reply and silently dropped the files.
 */
final class ChatClientApiThreadReplyAttachmentsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $luis;

    private ChatConversation $dm;

    private string $conv;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'attachments'  => ['enabled' => true, 'scanner' => TestScanner::class],
            'message_menu' => ['threads' => ['enabled' => true]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $this->tokens()->grant('luis', $this->luis, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-luis');
        $this->dm   = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $this->conv = self::API . '/conversations/' . $this->dm->getUuid();
    }

    public function testMeOffersThreadAttachmentsWhenAttachmentsAndThreadsAreOn(): void
    {
        $features = self::decode($this->call('GET', self::API . '/me', 'ana', 'personal'))['features'];
        self::assertTrue($features['threadReply']);
        self::assertTrue($features['attachments']);
        self::assertTrue($features['threadAttachments']);
    }

    public function testAReplyCarriesItsFilesLikeASend(): void
    {
        $root    = $this->get(ChatService::class)->send($this->luis, $this->dm, 'Root');
        $file    = $this->clean($this->ana, 'reply notes');
        $replies = [];
        $events  = $this->kernel->getContainer()->get('event_dispatcher');
        assert($events instanceof EventDispatcherInterface);
        $events->addListener(ChatThreadReplyEvent::class, static function (ChatThreadReplyEvent $event) use (&$replies): void {
            $replies[] = $event->replyUuid();
        });
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];

        $created = $this->reply('ana', $root->getUuid(), ['text' => '', 'attachments' => [$file]], 'r1');
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $body  = self::decode($created);
        $reply = $body['message'];
        self::assertSame($root->getUuid(), $reply['threadRootUuid']);
        self::assertSame([$file], array_column($reply['attachments'], 'uuid'));
        self::assertStringStartsWith(self::API . '/files/' . $file . '/original?e=', $reply['attachments'][0]['urls']['original']);
        self::assertSame(1, $body['root']['thread']['count']);
        // The row points at the reply, in the reply's conversation.
        self::assertSame($reply['uuid'], $this->em->getConnection()->fetchOne('SELECT m.uuid FROM nowo_chat_attachment a INNER JOIN nowo_chat_message m ON m.id = a.message_id WHERE a.uuid = ?', [$file]));

        // The same key and body replay the first reply; the same key with other files is a mismatch.
        $replay = $this->reply('ana', $root->getUuid(), ['text' => '', 'attachments' => [$file]], 'r1');
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getContent());
        self::assertSame($reply['uuid'], self::decode($replay)['message']['uuid']);
        self::assertError($this->reply('ana', $root->getUuid(), ['text' => ''], 'r1'), 422, 'idempotency_mismatch');

        // The thread event and the realtime hint (ids-only on the client API) name the reply and its root.
        self::assertSame([$reply['uuid']], $replies);
        $hints = array_values(array_filter($realtime->published, static fn (array $e): bool => $e['payload']['type'] === 'message' && ($e['payload']['messageUuid'] ?? null) === $reply['uuid']));
        self::assertNotSame([], $hints);
        self::assertSame($root->getUuid(), $hints[0]['payload']['threadRootUuid']);

        // Luis reads the reply with its file (thread page) and downloads it with his own URL.
        $thread = $this->ok('GET', $this->conv . '/messages/' . $root->getUuid() . '/thread', 'luis');
        self::assertSame([$file], array_column($thread['replies'][0]['attachments'], 'uuid'));
        self::assertSame(200, $this->call('GET', $thread['replies'][0]['attachments'][0]['urls']['original'], 'luis')->getStatusCode());

        // The files panel lists the reply's file, under the reply.
        $files = $this->ok('GET', $this->conv . '/files', 'luis')['files'];
        self::assertSame([$file], array_column($files, 'uuid'));
        self::assertSame([$reply['uuid']], array_column($files, 'messageUuid'));

        // Deleting the reply takes its file with it (as for a sent message).
        self::assertSame(200, $this->call('DELETE', $this->conv . '/messages/' . $reply['uuid'], 'ana', 'personal', null, ['Idempotency-Key' => 'd1'])->getStatusCode());
        self::assertSame('deleted', $this->state($file));
        self::assertSame([], $this->ok('GET', $this->conv . '/files', 'luis')['files']);
    }

    public function testTheWebThreadShowsEachReplysFilesToMembersOnly(): void
    {
        $root  = $this->get(ChatService::class)->send($this->luis, $this->dm, 'Root');
        $first = $this->clean($this->ana, 'first');
        $both  = [$this->clean($this->ana, 'second'), $this->clean($this->ana, 'third')];
        self::assertSame(201, $this->reply('ana', $root->getUuid(), ['text' => 'with a file', 'attachments' => [$first]], 'w1')->getStatusCode());
        self::assertSame(201, $this->reply('ana', $root->getUuid(), ['text' => '', 'attachments' => $both], 'w2')->getStatusCode());
        self::assertSame(201, $this->reply('ana', $root->getUuid(), ['text' => 'text only'], 'w3')->getStatusCode());

        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($this->luis);
        $client->request('GET', '/chat/api/conversations/' . $this->dm->getUuid() . '/messages/' . $root->getUuid() . '/thread');
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        /** @var array{root: array<string, mixed>, replies: list<array{html: string, attachments: list<array{uuid: string, state: string}>}>} $page */
        $page = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $page['root']['attachments'] ?? null, 'the root has none');
        self::assertSame([[$first], $both, []], array_map(static fn (array $reply): array => array_column($reply['attachments'], 'uuid'), $page['replies']), '2.15 (ZFP-I2): every reply with its files, in order');
        self::assertSame('', $page['replies'][1]['html'], 'a files-only reply');
        self::assertSame(['clean', 'clean'], array_column($page['replies'][1]['attachments'], 'state'));
        self::assertArrayNotHasKey('url', $page['replies'][0]['attachments'][0], 'stubs only: the reader asks for a URL signed for them');
        $client->request('GET', '/chat/api/attachments/' . $first);
        self::assertSame(200, $client->getResponse()->getStatusCode(), 'and gets a signed URL, as for any message');

        // A non-member gets the uniform 404 and no file.
        $client->loginUser($this->user('Eve'));
        $client->request('GET', '/chat/api/conversations/' . $this->dm->getUuid() . '/messages/' . $root->getUuid() . '/thread');
        self::assertSame(404, $client->getResponse()->getStatusCode());
        $client->request('GET', '/chat/api/attachments/' . $first);
        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testAReplyKeepsEveryRuleOfASend(): void
    {
        $root    = $this->get(ChatService::class)->send($this->luis, $this->dm, 'Root');
        $foreign = $this->clean($this->luis, 'his file');
        $mine    = $this->clean($this->ana, 'my file');
        $pending = $this->upload($this->ana, 'not scanned yet');

        // Someone else's upload, a scan still pending, too many files, a malformed list: refused, nothing written.
        self::assertError($this->reply('ana', $root->getUuid(), ['text' => 'x', 'attachments' => [$foreign]], 'f1'), 422, 'attachment_invalid');
        self::assertError($this->reply('ana', $root->getUuid(), ['text' => 'x', 'attachments' => [$pending]], 'f2'), 409, 'attachment_not_ready');
        $many = array_map(static fn (int $i): string => sprintf('01a1f09f-0000-7000-8000-%012d', $i), range(1, 11));
        self::assertError($this->reply('ana', $root->getUuid(), ['text' => 'x', 'attachments' => $many], 'f3'), 422, 'too_many_attachments');
        self::assertError($this->reply('ana', $root->getUuid(), ['text' => 'x', 'attachments' => ['not-a-uuid']], 'f4'), 422, 'attachment_invalid');
        self::assertSame(0, $this->replyCount($root->getUuid()));
        self::assertNull($this->messageOf($foreign));

        // Attached once (by a send), never again (by a reply); a reply's file never moves to a send either.
        $sent = $this->call('POST', $this->conv . '/messages', 'ana', 'personal', json_encode(['text' => 'main', 'attachments' => [$mine]], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 's1']);
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getContent());
        self::assertError($this->reply('ana', $root->getUuid(), ['text' => 'x', 'attachments' => [$mine]], 'f5'), 422, 'attachment_invalid');
        $other = $this->clean($this->ana, 'other file');
        self::assertSame(201, $this->reply('ana', $root->getUuid(), ['text' => 'x', 'attachments' => [$other]], 'f6')->getStatusCode());
        self::assertError($this->call('POST', $this->conv . '/messages', 'ana', 'personal', json_encode(['text' => 'again', 'attachments' => [$other]], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 's2']), 422, 'attachment_invalid');
        self::assertSame(1, $this->replyCount($root->getUuid()));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function reply(string $token, string $messageUuid, array $body, string $key = 'k'): Response
    {
        return $this->call('POST', $this->conv . '/messages/' . $messageUuid . '/thread', $token, 'personal', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    private function replyCount(string $rootUuid): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT thread_reply_count FROM nowo_chat_message WHERE uuid = ?', [$rootUuid]);
    }

    private function messageOf(string $uuid): mixed
    {
        $id = $this->em->getConnection()->fetchOne('SELECT message_id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]);

        return $id === false ? null : $id;
    }

    private function upload(TestUser $user, string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-reply-');
        file_put_contents($path, $bytes);

        return $this->get(ChatAttachments::class)->upload($user, $this->dm->getUuid(), $path, 'f.txt')->uuid;
    }

    private function clean(TestUser $user, string $bytes): string
    {
        $uuid = $this->upload($user, $bytes);
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));

        return $uuid;
    }

    private function state(string $uuid): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT state FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]);
    }
}
