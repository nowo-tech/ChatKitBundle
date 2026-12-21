<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageActionsInterface;
use Nowo\ChatKitBundle\Digest\ChatDigestDispatcher;
use Nowo\ChatKitBundle\Digest\SendChatDigestMessage;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatDigestItem;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Card\TestVaultCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingDigestSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestDirectory;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReferenceProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_map;
use function assert;
use function implode;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_repeat;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;
use const PHP_INT_MAX;

/**
 * 2.29 (CK-CARD-PREVIEWS): the generic line of a secret card type (ChatCardPreviewLineInterface) in every place that shows
 * a card as text, in each recipient's language, never the card's title; and link previews that count typed links only.
 */
final class ChatCardPreviewLineTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private KernelBrowser $client;

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $eva;

    private ChatConversation $channel;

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
        return self::clientApiConfig([
            'push'         => true,
            'push_preview' => true,
            'search'       => ['enabled' => true],
            'message_menu' => ['threads' => ['enabled' => true], 'edit_history' => ['enabled' => true]],
        ] + ($this->name() === 'testABotCardReadsItsLineInTheListAndPush' ? ['bots' => ['alerts' => ['name' => 'Alerts', 'card_types' => ['alert']]]] : []));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
        $this->ana    = $this->user('Ana');
        $this->luis   = $this->user('Luis');
        $this->eva    = $this->user('Eva');
        $this->luis->setChatLocale('es');
        $this->eva->setChatLocale('en');
        $this->em->flush();
        $chat          = $this->get(ChatService::class);
        $this->channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        foreach ([$this->ana, $this->luis, $this->eva] as $user) {
            $chat->openChannel($user, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
            $this->store()->roles[$user->getChatPublicId()]                           = 'triage';
            $this->get(TestVaultCardProvider::class)->names[$user->getChatPublicId()] = $user->getChatDisplayName();
            $settings                                                                 = $this->em->getRepository(ChatUserSettings::class)->forUser($user);
            $settings->setPushEnabled(true);
            $this->em->persist($settings);
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
            $this->tokens()->grant($user->getChatDisplayName(), $user, [ChatClientPrincipal::SCOPE_READ], null, 'tok-' . $user->getChatDisplayName());
        }
        $this->em->flush();
        $this->store()->lines = ['' => '🚨 Issue alert', 'en' => '🚨 Issue alert', 'es' => '🚨 Alerta de incidencia'];
    }

    public function testEveryTextReadsTheLineInTheReadersLanguageAndNeverTheTitle(): void
    {
        $message = $this->send("look at this\n\n#[…](alert:a1)");

        // Push and digest: two recipients, two languages, whatever the language of the request that sent the message.
        self::assertSame('look at this 🚨 Alerta de incidencia', $this->push($this->luis));
        self::assertSame('look at this 🚨 Issue alert', $this->push($this->eva));
        self::assertSame(['look at this 🚨 Alerta de incidencia', 'look at this 🚨 Issue alert'], $this->digest($this->luis, $this->eva));

        // The web list, the client API list and the notification previews.
        self::assertSame('look at this 🚨 Issue alert', $this->webPreview($this->luis));
        self::assertSame('look at this 🚨 Issue alert', $this->apiPreview('Luis'));
        self::assertSame('look at this 🚨 Alerta de incidencia', $this->notification($message, 'Luis'));
        self::assertSame('look at this 🚨 Issue alert', $this->notification($message, 'Eva'));

        // Search: found by its text, the title neither shown nor searchable.
        $found = $this->web('/chat/api/search?q=look');
        self::assertStringContainsString('🚨 Issue alert', $found);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, $found);
        self::assertStringNotContainsString($message->getUuid(), $this->web('/chat/api/search?q=NullPointer'));

        // The reader's own card keeps its title, and tells the dock its line.
        $html = $this->webMessage($message);
        self::assertStringContainsString('data-card-secret="1" data-card-line="🚨 Issue alert"', $html);
        self::assertStringContainsString(TestAlertCardProvider::TITLE, $html);
    }

    public function testABotCardReadsItsLineInTheListAndPush(): void
    {
        $this->get(ChatBotCardsInterface::class)->post($this->channel->getUuid(), 'alerts', 'alert', 'a1');

        self::assertSame('🚨 Alerta de incidencia', $this->push($this->luis));
        self::assertSame('🚨 Issue alert', $this->push($this->eva));
        self::assertSame(['🚨 Alerta de incidencia', '🚨 Issue alert'], $this->digest($this->luis, $this->eva));
        self::assertSame('🚨 Issue alert', $this->webPreview($this->eva));
        self::assertSame('🚨 Issue alert', $this->apiPreview('Eva'));

        // A reader who may not see the card still reads the neutral text, never the line.
        unset($this->store()->roles[$this->eva->getChatPublicId()]);
        $this->get(ChatReferences::class)->reset();
        self::assertSame('[Content not visible]', $this->webPreview($this->eva));
    }

    public function testALineIsPlainTextOnOneShortLine(): void
    {
        $this->store()->lines[''] = "<img src=x onerror=alert(1)> \"snake_case\"\n*[x](https://a.example)* `c`";
        $message                  = $this->send('#[…](alert:a1) after');

        // The same words everywhere: Markdown markers of the line are not read (only the message's own are).
        $plain = '<img src=x onerror=alert(1)> "snake_case" *[x](https://a.example)* `c`';
        self::assertSame($plain . ' after', $this->webPreview($this->ana));
        self::assertSame($plain . ' after', $this->apiPreview('Ana'));
        $html = $this->webMessage($message);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('data-card-line="&lt;img src=x onerror=alert(1)&gt; &quot;snake_case&quot; *[x](https://a.example)* `c`"', $html);

        // Capped, then cut with the text around it.
        $this->store()->lines[''] = str_repeat('a', 500);
        self::assertSame(str_repeat('a', 80) . ' after', $this->webPreview($this->ana));
        $references = $this->get(ChatReferences::class);
        self::assertSame('🚨 Al…', $references->plainText(new ChatMarkdownRenderer(), '#[…](alert:a1)', $this->ana, 5, 'es', $this->channel));
        // Several cards keep their own lines.
        self::assertSame('🚨 Alerta de incidencia, 🔑 Ha compartido un secreto, 🚨 Alerta de incidencia', $references->plainText(new ChatMarkdownRenderer(), '#[…](alert:a1), #[…](vault_item:v1), #[…](alert:a1)', $this->ana, 200, 'es', $this->channel));
    }

    public function testATypedPlaceholderNeverRemovesRepeatsOrForgesALine(): void
    {
        $mark  = "\u{FDD0}";
        $texts = $this->get(ChatReferences::class);
        $plain = fn (string $body): string => $texts->plainText(new ChatMarkdownRenderer(), $body, $this->ana, PHP_INT_MAX, 'en', $this->channel);

        // Audit ZOC-L1: a forged mark right before a card must not swallow the card's own one.
        self::assertSame('5🚨 Issue alert', $plain($mark . '5#[…](alert:a1)'));
        self::assertSame('🚨 Issue alert5', $plain('#[…](alert:a1)5' . $mark));
        self::assertSame('0🚨 Issue alert', $plain($mark . '0' . $mark . '#[…](alert:a1)'));
        self::assertSame('🚨 Issue alert a 9 b', $plain('#[…](alert:a1) a ' . $mark . '9' . $mark . ' b'), 'a forged index stays as typed');
        self::assertSame('a 0 b', $plain('a ' . $mark . '0' . $mark . ' b'), 'without a card too');
        self::assertSame('🚨 Issue alert #…', $plain('#[…](alert:a1) #[…](ale' . $mark . 'rt:a1)'), 'taking the mark out makes no card');

        // A repeated valid placeholder shows the line once, and the text never grows.
        $forged = '#[…](alert:a1)' . str_repeat($mark . '0' . $mark, 1300);
        $text   = $plain($forged);
        self::assertSame('🚨 Issue alert' . str_repeat('0', 1300), $text);
        self::assertLessThan(mb_strlen($forged), mb_strlen($text));

        // Nor does one in the title of another item.
        $this->get(TestReferenceProvider::class)->titles[1] = 'Deploy ' . $mark . '0' . $mark;
        self::assertSame('🚨 Issue alert #Deploy 0', $plain('#[…](alert:a1) #[x](task:1)'));

        // The same in what other people read.
        $this->send($mark . '5#[…](alert:a1)');
        self::assertSame('5🚨 Issue alert', $this->push($this->eva));
        self::assertSame('5🚨 Issue alert', $this->webPreview($this->eva));
    }

    public function testACardInsideALinkAddressKeepsItsLine(): void
    {
        $texts = $this->get(ChatReferences::class);
        $plain = fn (string $body, int $max = PHP_INT_MAX): string => $texts->plainText(new ChatMarkdownRenderer(), $body, $this->ana, $max, 'en', $this->channel);
        $card  = '#[…](alert:a1)';
        $line  = '🚨 Issue alert';

        // Audit ZOC-v-L1: the thread draws the card and no link, so the address is text here too.
        foreach (['[click](https://x.example/%s)', '[click](mailto:a@x.example%s)', '!link[click](https://x.example/%s)'] as $link) {
            self::assertSame('look ' . sprintf($link, $line), $plain('look ' . sprintf($link, $card)));
            self::assertSame(sprintf($link, $line . $line), $plain(sprintf($link, $card . $card)), 'two cards');
            self::assertSame(sprintf($link, $line . '/end'), $plain(sprintf($link, $card . '/end')), 'before the end');
        }
        self::assertSame('[click](https://' . $line . 'x.example)', $plain('[click](https://' . $card . 'x.example)'), 'at the start');
        self::assertSame('[click](' . $line . 'https://x.example)', $plain('[click](' . $card . 'https://x.example)'), 'before the scheme');
        self::assertSame($line . ' click', $plain($card . ' [click](https://x.example/)'), 'a link next to a card is still its text');

        // Cut at every length: a prefix of the whole text, never a piece of a placeholder.
        $body = '[click](https://x.example/' . $card . $card . ')';
        $full = $plain($body);
        for ($max = 2; $max < mb_strlen($full); ++$max) {
            self::assertSame(rtrim(mb_substr($full, 0, $max - 1)) . '…', $plain($body, $max));
        }

        // The list and the push of another person.
        $this->send('look ' . sprintf('[click](https://x.example/%s)', $card));
        self::assertSame('look [click](https://x.example/' . $line . ')', $this->push($this->eva));
        self::assertSame('look [click](https://x.example/' . $line . ')', $this->webPreview($this->eva));
    }

    public function testAnEmptyOrFailingLineFallsBackToTheSecretLine(): void
    {
        $this->store()->lines = ['es' => " \n "];
        $message              = $this->send('#[…](alert:a1)');
        self::assertSame('🔑 Ha compartido un secreto', $this->push($this->luis));
        self::assertSame('🔑 Shared a secret', $this->push($this->eva));

        $this->store()->failLine = true;
        self::assertSame('🔑 Shared a secret', $this->webPreview($this->ana));
        self::assertSame('🔑 Ha compartido un secreto', $this->notification($message, 'Luis'));
        self::assertStringNotContainsString('data-card-line', $this->webMessage($message));
        $logger = $this->kernel->getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        $logs = implode("\n", $logger->lines);
        self::assertStringContainsString(TestAlertCardProvider::class, $logs);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, $logs);
    }

    public function testAProviderWithoutTheContractIsUnchanged(): void
    {
        $message = $this->send('#[…](vault_item:v1) #[…](note:n1)');
        self::assertSame('🔑 Ha compartido un secreto #Release notes', $this->push($this->luis));
        self::assertSame('🔑 Shared a secret #Release notes', $this->webPreview($this->ana));
        self::assertStringNotContainsString('data-card-line', $this->webMessage($message));
    }

    public function testTheClientApiPreviewsTypedLinksOnly(): void
    {
        $base = 'https://example.test/projects/acme/';
        $root = $this->send('#[…](alert:a1)');
        self::assertSame([], $this->apiMessage($root)['previews']);

        $body  = '#[…](alert:a1) ' . implode(' ', array_map(static fn (int $n): string => $base . $n, [1, 2, 3, 4]));
        $typed = $this->send($body);
        self::assertSame([$base . '1', $base . '2', $base . '3'], array_column($this->apiMessage($typed)['previews'], 'url'));

        // A thread reply goes through the same rules.
        $this->get(ChatMessageActionsInterface::class)->replyInThread($this->ana, $this->channel->getUuid(), $root->getUuid(), $body, 'reply-1');
        $replies = $this->ok('GET', self::API . '/conversations/' . $this->channel->getUuid() . '/messages/' . $root->getUuid() . '/thread', 'Ana', 'org:acme')['replies'];
        self::assertSame([$base . '1', $base . '2', $base . '3'], array_column($replies[0]['previews'], 'url'));
    }

    private function send(string $body): ChatMessage
    {
        return $this->get(ChatService::class)->send($this->ana, $this->channel, $body);
    }

    private function store(): TestAlertStore
    {
        return $this->get(TestAlertStore::class);
    }

    private function push(TestUser $user): string
    {
        $payload = $this->get(RecordingPushSender::class)->sent[$user->getChatPublicId()];
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return (string) $payload['body'];
    }

    /**
     * @return list<string> The preview each reader's digest shows for the channel
     */
    private function digest(TestUser ...$readers): array
    {
        $sender     = new RecordingDigestSender();
        $dispatcher = new ChatDigestDispatcher($this->get(TestDirectory::class), $this->get(ChatConversationRepository::class), $this->get(ChatMessageRepository::class), $this->get(ChatUserSettingsRepository::class), $this->get(ChatPresence::class), $this->get(ChatAccess::class), $this->get(ChatPresenter::class), new ChatMarkdownRenderer(), $sender, new ArrayAdapter(), '/inbox?chat={uuid}', 60, $this->get(ChatReferences::class));
        foreach ($readers as $reader) {
            $dispatcher(new SendChatDigestMessage((int) $reader->getId()));
        }

        return array_map(static fn (array $sent): string => implode('|', array_map(static fn (ChatDigestItem $item): string => $item->preview, $sent['items'])), $sender->sent);
    }

    private function webPreview(TestUser $user): string
    {
        $this->client->loginUser($user);

        return (string) json_decode($this->web('/chat/api/conversations'), true, 512, JSON_THROW_ON_ERROR)['conversations'][0]['lastMessage']['preview'];
    }

    private function webMessage(ChatMessage $message): string
    {
        $this->client->loginUser($this->ana);
        foreach (json_decode($this->web('/chat/api/conversations/' . $this->channel->getUuid() . '/messages'), true, 512, JSON_THROW_ON_ERROR)['messages'] as $row) {
            if ($row['uuid'] === $message->getUuid()) {
                return (string) $row['html'];
            }
        }
        self::fail('the message is not in the page');
    }

    private function web(string $url): string
    {
        $this->client->request(Request::METHOD_GET, $url);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $content);

        return json_encode(json_decode($content, true, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function apiPreview(string $token): string
    {
        return (string) $this->ok('GET', self::API . '/conversations', $token, 'org:acme')['conversations'][0]['lastMessage']['preview'];
    }

    private function notification(ChatMessage $message, string $token): string
    {
        return (string) $this->ok('GET', self::API . '/notifications/preview/' . $message->getUuid() . '?level=text', $token, 'org:acme')['text'];
    }

    /**
     * @return array<string, mixed>
     */
    private function apiMessage(ChatMessage $message): array
    {
        return $this->ok('GET', self::API . '/conversations/' . $this->channel->getUuid() . '/messages/' . $message->getUuid(), 'Ana', 'org:acme')['message'];
    }
}
