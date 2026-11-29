<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use ArrayObject;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentDownloads;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentPreviews;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentSigner;
use Nowo\ChatKitBundle\Attachment\StorageKitChatAttachmentStorage;
use Nowo\ChatKitBundle\Event\ChatAttachmentDownloadedEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestPreviewProvider;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage as LimiterStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_keys;
use function assert;
use function base64_decode;
use function file_put_contents;
use function hash;
use function is_string;
use function json_decode;
use function parse_str;
use function parse_url;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_QUERY;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-006 / SC-002 / SC-003): previews of attachments — the host provider's frames and
 * images and the built-in image thumbnails, signed per reader, batched per message list, never for a draft or a file
 * that is not clean; the preview request is checked like a download and served in a sandbox.
 */
final class ChatAttachmentPreviewsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    /** A 1×1 PNG. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $eve;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'  => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class, 'previews' => ['provider' => TestPreviewProvider::class, 'url_ttl_seconds' => 60]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->eve  = $this->user('Eve');
    }

    public function testPreviewsAreSignedPerReaderBatchedAndNeverForDraftsOrStrangers(): void
    {
        $dm       = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $pdf      = $this->clean($dm->getUuid(), 'report.txt', 'quarterly <b>numbers</b>');
        $png      = $this->clean($dm->getUuid(), 'shot.png', (string) base64_decode(self::PNG, true));
        $builtin  = $this->clean($dm->getUuid(), 'builtin.png', (string) base64_decode(self::PNG, true));
        $markdown = $this->clean($dm->getUuid(), 'notes.md', '# Notes');
        $this->get(ChatAttachments::class)->send($this->ana, $dm->getUuid(), 'files', [$pdf, $png, $builtin, $markdown]);
        $draft    = $this->clean($dm->getUuid(), 'draft.txt', 'not sent');
        $provider = $this->get(TestPreviewProvider::class);
        $previews = $this->get(ChatAttachmentPreviews::class);

        $answer = $previews->forViewer($this->luis, [$pdf, $png, $builtin, $markdown, $draft, 'unknown']);
        self::assertSame([$pdf, $png, $builtin], array_keys($answer));
        self::assertCount(1, $provider->batches, 'one provider call for the list');
        self::assertSame([$pdf, $png, $builtin, $markdown], $provider->batches[0], 'never a draft');
        self::assertSame(['frame', 320, 240], [$answer[$pdf]['mode'], $answer[$pdf]['width'], $answer[$pdf]['height']]);
        self::assertStringStartsWith('/chat/files/' . $pdf . '/preview?e=', $answer[$pdf]['url']);
        self::assertSame('image', $answer[$png]['mode']);
        // No host preview for this image: the built-in thumbnail is the signed original.
        self::assertStringStartsWith('/chat/files/' . $builtin . '/thumbnail?e=', $answer[$builtin]['url']);
        self::assertNull($answer[$builtin]['width']);
        self::assertSame([], $previews->forViewer($this->eve, [$pdf, $png]), 'a stranger gets nothing');
        self::assertSame([], $previews->forViewer($this->luis, []));

        // The preview request: Luis's URL works for Luis only, is drawn from the stored bytes and served in a sandbox.
        $request  = $this->signed($answer[$pdf]['url']);
        $response = $this->get(ChatAttachmentDownloads::class)->respond($request, $pdf, 'preview', $this->luis);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<pre>quarterly &lt;b&gt;numbers&lt;/b&gt;</pre>', $response->getContent());
        self::assertSame(ChatAttachmentPreviews::POLICY, $response->headers->get('Content-Security-Policy'), 'the host\'s policy is replaced');
        self::assertSame('inline; filename=report.txt', $response->headers->get('Content-Disposition'));
        self::assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame($this->luis->getChatPublicId(), $provider->rendered[0]->viewerPublicId);
        self::assertSame(hash('sha256', 'quarterly <b>numbers</b>'), $provider->rendered[0]->sha256);
        $downloads = $this->get(ChatAttachmentDownloads::class);
        self::assertSame(404, $downloads->respond($request, $pdf, 'preview', $this->ana)->getStatusCode(), 'signed for Luis');
        self::assertSame(404, $downloads->respond($request, $pdf, 'preview', null)->getStatusCode());
        self::assertSame(404, $downloads->respond(new Request(['e' => '1', 's' => 'x']), $pdf, 'preview', $this->luis)->getStatusCode());
        // A draft (even validly signed for its uploader) and a removed file: the uniform 404.
        $draftUrl = $this->get(ChatAttachmentSigner::class)->sign($draft, 'preview', $this->ana->getChatPublicId(), null, null, 4_102_444_800);
        self::assertSame(404, $downloads->respond(new Request(['e' => '4102444800', 's' => $draftUrl]), $draft, 'preview', $this->ana)->getStatusCode());
        // A page whose own policy is at least as strict keeps it (framed by this origin only); an image gets ours.
        $provider->policy = "default-src 'none'; style-src 'sha256-AbC='; sandbox";
        $strict           = $downloads->respond($request, $pdf, 'preview', $this->luis);
        self::assertSame("default-src 'none'; style-src 'sha256-AbC='; sandbox; frame-ancestors 'self'", $strict->headers->get('Content-Security-Policy'));
        $provider->policy = null;
        self::assertSame(ChatAttachmentPreviews::POLICY, $downloads->respond($request, $pdf, 'preview', $this->luis)->headers->get('Content-Security-Policy'));
        $provider->image = true;
        $image           = $downloads->respond($request, $pdf, 'preview', $this->luis);
        self::assertSame(['image/png', ChatAttachmentPreviews::POLICY], [$image->headers->get('Content-Type'), $image->headers->get('Content-Security-Policy')]);
        $provider->image      = false;
        $provider->failRender = true;
        self::assertSame(404, $downloads->respond($request, $pdf, 'preview', $this->luis)->getStatusCode());
        $provider->failRender = false;
        $this->get(ChatAttachments::class)->remove($this->ana, $pdf);
        self::assertSame(404, $downloads->respond($request, $pdf, 'preview', $this->luis)->getStatusCode());
    }

    public function testABudgetAndFailingOrJunkProvidersAreSafe(): void
    {
        $dm  = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $pdf = $this->clean($dm->getUuid(), 'a.txt', 'aaa');
        $png = $this->clean($dm->getUuid(), 'b.png', (string) base64_decode(self::PNG, true));
        $this->get(ChatAttachments::class)->send($this->ana, $dm->getUuid(), 'x', [$pdf, $png]);
        $provider = $this->get(TestPreviewProvider::class);

        $provider->junk = true;
        self::assertSame([$pdf, $png], array_keys($this->get(ChatAttachmentPreviews::class)->forViewer($this->luis, [$pdf, $png])));
        $provider->junk         = false;
        $provider->failPreviews = true;
        $answer                 = $this->get(ChatAttachmentPreviews::class)->forViewer($this->luis, [$pdf, $png]);
        self::assertSame([$png], array_keys($answer), 'a failing provider leaves the built-in image only');
        $provider->failPreviews = false;

        // Without session binding the web URL names its reader (v=).
        $unbound = new ChatAttachmentPreviews($this->get(ChatAttachmentRepository::class), $this->get(ChatConversationRepository::class), $this->get(ChatVoter::class), $this->get(ChatAccess::class), $this->get(ChatAttachments::class), $this->get(ChatAttachmentSigner::class), new ChatAttachmentOptions(bindSession: false), $this->get(StorageKitChatAttachmentStorage::class), $this->router());
        self::assertStringContainsString('&v=' . $this->luis->getChatPublicId(), $unbound->forViewer($this->luis, [$png])[$png]['url']);

        $url     = $this->get(ChatAttachmentPreviews::class)->forViewer($this->luis, [$pdf])[$pdf]['url'];
        $limiter = new RateLimiterFactory(['id' => 'p', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new LimiterStorage());
        $service = $this->get(ChatAttachmentPreviews::class);
        self::assertSame(200, $service->respond($this->signed($url), $pdf, $this->luis, null, null, $limiter)->getStatusCode());
        self::assertSame(429, $service->respond($this->signed($url), $pdf, $this->luis, null, null, $limiter)->getStatusCode());

        // Audit ZEU-I3: the built-in thumbnail has its own budget and is never audited as a download; images only.
        $events = new EventDispatcher();
        $seen   = new ArrayObject();
        $events->addListener(ChatAttachmentDownloadedEvent::class, static function (ChatAttachmentDownloadedEvent $event) use ($seen): void {
            $seen->append($event);
        });
        $budget                 = new RateLimiterFactory(['id' => 't', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new LimiterStorage());
        $downloads              = new ChatAttachmentDownloads($this->get(ChatAttachments::class), $this->get(ChatAttachmentSigner::class), new ChatAttachmentOptions(auditDownloads: true), $this->get(StorageKitChatAttachmentStorage::class), $budget, $events);
        $provider->failPreviews = true;
        $thumb                  = $this->get(ChatAttachmentPreviews::class)->forViewer($this->luis, [$png])[$png]['url'];
        $provider->failPreviews = false;
        self::assertStringContainsString('/thumbnail?e=', $thumb);
        self::assertSame(200, $downloads->respond($this->signed($thumb), $png, 'thumbnail', $this->luis)->getStatusCode());
        self::assertCount(0, $seen, 'not a download');
        self::assertSame(429, $downloads->respond($this->signed($thumb), $png, 'thumbnail', $this->luis)->getStatusCode(), 'its own budget');
        $original = $this->get(ChatAttachments::class)->downloadUrl($this->luis, $png)->url;
        self::assertSame(200, $downloads->respond($this->signed($original), $png, 'original', $this->luis)->getStatusCode(), 'the download budget is untouched');
        self::assertCount(1, $seen, 'a download is audited');
        $textThumb = $this->get(ChatAttachmentSigner::class)->sign($pdf, 'thumbnail', $this->luis->getChatPublicId(), null, null, 4_102_444_800);
        self::assertSame(404, $this->get(ChatAttachmentDownloads::class)->respond(new Request(['e' => '4102444800', 's' => $textThumb]), $pdf, 'thumbnail', $this->luis)->getStatusCode(), 'not an image');
    }

    public function testAFormerMemberGetsNoPreviewNoThumbnailAndNoUrlSignedBefore(): void
    {
        // Audit ZEU-v-I2 (ZEU-I4 remainder): forViewer() and the `preview` / `thumbnail` variants for a former member.
        $chat    = $this->get(ChatService::class);
        $channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $chat->openChannel($this->luis, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $pdf = $this->clean($channel->getUuid(), 'a.txt', 'aaa');
        $png = $this->clean($channel->getUuid(), 'b.png', (string) base64_decode(self::PNG, true));
        $this->get(ChatAttachments::class)->send($this->ana, $channel->getUuid(), 'x', [$pdf, $png]);
        $previews               = $this->get(ChatAttachmentPreviews::class);
        $downloads              = $this->get(ChatAttachmentDownloads::class);
        $provider               = $this->get(TestPreviewProvider::class);
        $preview                = $previews->forViewer($this->luis, [$pdf])[$pdf]['url'];
        $provider->failPreviews = true;
        $thumb                  = $previews->forViewer($this->luis, [$png])[$png]['url'];
        $provider->failPreviews = false;
        self::assertStringContainsString('/thumbnail?e=', $thumb);
        self::assertSame(200, $downloads->respond($this->signed($preview), $pdf, 'preview', $this->luis)->getStatusCode());
        self::assertSame(200, $downloads->respond($this->signed($thumb), $png, 'thumbnail', $this->luis)->getStatusCode());

        // Luis leaves the project: the channel's provider no longer lets him use it.
        (new ReflectionProperty(TestUser::class, 'name'))->setValue($this->luis, 'Stranger Luis');
        self::assertSame([], $previews->forViewer($this->luis, [$pdf, $png]));
        self::assertSame([], $previews->originals($this->luis, [$pdf, $png]));
        self::assertSame(404, $downloads->respond($this->signed($preview), $pdf, 'preview', $this->luis)->getStatusCode(), 'a URL signed while a member');
        self::assertSame(404, $downloads->respond($this->signed($thumb), $png, 'thumbnail', $this->luis)->getStatusCode(), 'a URL signed while a member');
        self::assertSame(200, $downloads->respond($this->signed($previews->forViewer($this->ana, [$pdf])[$pdf]['url']), $pdf, 'preview', $this->ana)->getStatusCode(), 'members keep theirs');
    }

    public function testWithoutBuiltinImagesNoThumbnailIsServed(): void
    {
        // Audit ZEU-v-I3: `previews.builtin_images: false` serves no thumbnail, not even for a URL signed before.
        $dm  = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $png = $this->clean($dm->getUuid(), 'b.png', (string) base64_decode(self::PNG, true));
        $this->get(ChatAttachments::class)->send($this->ana, $dm->getUuid(), 'x', [$png]);
        $provider               = $this->get(TestPreviewProvider::class);
        $provider->failPreviews = true;
        $thumb                  = $this->get(ChatAttachmentPreviews::class)->forViewer($this->luis, [$png])[$png]['url'];
        $off                    = new ChatAttachmentPreviews($this->get(ChatAttachmentRepository::class), $this->get(ChatConversationRepository::class), $this->get(ChatVoter::class), $this->get(ChatAccess::class), $this->get(ChatAttachments::class), $this->get(ChatAttachmentSigner::class), new ChatAttachmentOptions(builtinImagePreviews: false), $this->get(StorageKitChatAttachmentStorage::class), $this->router());
        self::assertSame([], $off->forViewer($this->luis, [$png]), 'no built-in preview is offered');
        $provider->failPreviews = false;
        $downloads              = new ChatAttachmentDownloads($this->get(ChatAttachments::class), $this->get(ChatAttachmentSigner::class), new ChatAttachmentOptions(builtinImagePreviews: false), $this->get(StorageKitChatAttachmentStorage::class));
        self::assertSame(404, $downloads->respond($this->signed($thumb), $png, 'thumbnail', $this->luis)->getStatusCode());
        $original = $this->get(ChatAttachments::class)->downloadUrl($this->luis, $png)->url;
        self::assertSame(200, $downloads->respond($this->signed($original), $png, 'original', $this->luis)->getStatusCode(), 'the audited download still works');
    }

    public function testTheWebRouteAndTheClientApiCarryPreviews(): void
    {
        $dm  = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $pdf = $this->clean($dm->getUuid(), 'a.txt', 'aaa');
        $this->get(ChatAttachments::class)->send($this->ana, $dm->getUuid(), 'x', [$pdf]);

        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($this->luis);
        $client->request('GET', '/chat/api/attachments/previews?uuids=' . $pdf . ',junk,00000000-0000-0000-0000-000000000000');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        /** @var array{previews: array<string, array{mode: string, url: string}>} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$pdf], array_keys($body['previews']));
        $client->request('GET', $body['previews'][$pdf]['url']);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $client->request('GET', '/chat/api/attachments/previews');
        self::assertSame('{"previews":{}}', $client->getResponse()->getContent());

        $this->tokens()->grant('luis', $this->luis, [ChatClientPrincipal::SCOPE_READ], null, 'tok-luis');
        $me = $this->ok('GET', self::API . '/me', 'luis');
        self::assertTrue($me['features']['previews']);
        self::assertTrue($me['features']['filesTab']);
        self::assertFalse($me['features']['unfurls']);
        $page = $this->ok('GET', self::API . '/conversations/' . $dm->getUuid() . '/messages', 'luis');
        $file = $page['messages'][0]['attachments'][0];
        self::assertSame(['mode' => 'frame', 'width' => 320, 'height' => 240], $file['preview']);
        $url = $file['urls']['preview'];
        assert(is_string($url));
        self::assertStringStartsWith(self::API . '/files/' . $pdf . '/preview?e=', $url);
        self::assertSame(200, $this->call('GET', $url, 'luis')->getStatusCode());
        $this->tokens()->grant('luis2', $this->luis, [ChatClientPrincipal::SCOPE_READ], null, 'tok-luis-2');
        self::assertSame(404, $this->call('GET', $url, 'luis2')->getStatusCode(), 'bound to the token');
    }

    private function clean(string $conversation, string $name, string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-preview-');
        file_put_contents($path, $bytes);
        $uuid = $this->get(ChatAttachments::class)->upload($this->ana, $conversation, $path, $name)->uuid;
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));

        return $uuid;
    }

    private function router(): UrlGeneratorInterface
    {
        $router = $this->kernel->getContainer()->get('router');
        assert($router instanceof UrlGeneratorInterface);

        return $router;
    }

    private function signed(string $url): Request
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return new Request($query);
    }
}
