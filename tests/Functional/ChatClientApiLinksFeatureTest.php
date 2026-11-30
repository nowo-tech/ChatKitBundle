<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientApiController;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * 2.14 (Beacon Desktop): `me.features.links` says exactly what `GET conversations/{uuid}/links` does, in every
 * combination of attachments on/off, `attachments.files_tab` on/off and `links.enabled` on/off. Links come from message
 * text, so the route follows `links.enabled` and `files_tab` whether attachments are on or off; `filesTab` keeps its
 * 2.12 meaning (attachments on and `files_tab`).
 */
final class ChatClientApiLinksFeatureTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    /**
     * @return iterable<string, array{bool, bool, bool, bool, bool}> attachments, files_tab, links.enabled, links flag, filesTab flag
     */
    public static function combinations(): iterable
    {
        yield 'attachments on, files tab on' => [true, true, true, true, true];
        yield 'attachments on, files tab off' => [true, false, true, false, false];
        yield 'attachments off, files tab on' => [false, true, true, true, false];
        yield 'attachments off, files tab off' => [false, false, true, false, false];
        yield 'links off' => [true, true, false, false, true];
        yield 'links off, attachments off' => [false, true, false, false, false];
    }

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        $data                             = $this->providedData();
        [$attachments, $filesTab, $links] = $data !== [] ? $data : [false, true, true];

        return self::clientApiConfig([
            'client_api'  => ['limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => $attachments, 'scanner' => TestScanner::class, 'files_tab' => $filesTab],
            'links'       => ['enabled' => $links],
        ]);
    }

    #[DataProvider('combinations')]
    public function testTheFlagMatchesTheRoute(bool $attachments, bool $filesTab, bool $links, bool $expected, bool $expectedFilesTab): void
    {
        $ana = $this->user('Ana');
        $dm  = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->get(ChatService::class)->send($ana, $dm, 'see https://news.example/x');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana');

        $features = $this->ok('GET', self::API . '/me', 'ana')['features'];
        self::assertSame($expected, $features['links']);
        self::assertSame($expectedFilesTab, $features['filesTab'], 'filesTab unchanged since 2.12');
        $status = $this->call('GET', self::API . '/conversations/' . $dm->getUuid() . '/links', 'ana')->getStatusCode();
        self::assertSame($expected ? 200 : 404, $status, 'the route does what the flag says');
    }

    /**
     * Audit ZFO-I6: a controller built without `$linksTab` applies the same rule from `ChatLinks` and `files_tab`, so
     * `links.enabled: false` turns the flag off there too. With attachments off it cannot see `files_tab` (no
     * attachment options are registered), so it assumes the default `true`, exactly like the links route's own fallback.
     */
    #[DataProvider('combinations')]
    public function testTheHandBuiltFallbackFollowsTheSameRule(bool $attachments, bool $filesTab, bool $links, bool $expected, bool $expectedFilesTab): void
    {
        $this->tokens()->grant('ana', $this->user('Ana'), [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana');
        $original   = $this->get(ChatClientApiController::class);
        $reflection = new ReflectionClass(ChatClientApiController::class);
        $arguments  = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name             = $parameter->getName();
            $arguments[$name] = $name === 'linksTab' ? null : $reflection->getProperty($name)->getValue($original);
        }
        self::assertInstanceOf(ChatLinks::class, $arguments['links'], 'the container gives the controller the link index');
        $controller = $reflection->newInstanceArgs($arguments);
        self::assertInstanceOf(ChatClientApiController::class, $controller);

        $request = Request::create(self::API . '/me', 'GET', [], [], [], [
            'REMOTE_ADDR'           => '203.0.113.9',
            'HTTP_AUTHORIZATION'    => 'Bearer ana',
            'HTTP_X_BEACON_CONTEXT' => 'personal',
        ]);
        $features = self::decode($controller->me($request))['features'];
        self::assertIsArray($features);
        self::assertSame($links && (!$attachments || $filesTab), $features['links']);
        self::assertSame($expectedFilesTab, $features['filesTab']);
        if ($attachments || $filesTab) {
            self::assertSame($expected, $features['links'], 'the wired parameter and the fallback agree');
        }
    }
}
