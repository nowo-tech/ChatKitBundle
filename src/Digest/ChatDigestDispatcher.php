<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Digest;

use Nowo\ChatKitBundle\Contract\ChatDigestSenderInterface;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatUserReferenceDirectoryInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatDigestItem;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_int;

/**
 * The delayed digest check: still unread conversations the user takes part in, the user reachable, opted in,
 * the app not open in any tab, no digest in the last `interval_minutes` — then one email through the sender.
 *
 * Messenger handler (when symfony/messenger is installed); signed (JSON + HMAC) when the application signs its messages.
 */
#[AsMessageHandler(sign: true)]
final readonly class ChatDigestDispatcher
{
    /**
     * Builds the dispatcher from the directory, repositories, presence, access checks, presenter, renderer,
     * the application's digest sender and the cache that throttles emails.
     *
     * @param string $urlTemplate Link of each conversation; `{uuid}` is replaced by the conversation id
     * @param int $intervalMinutes Minimum minutes between two digests to the same user
     * @param ChatParticipantRepository|null $participants 1.24: the user's participant rows (muted conversations are left out); null: none is
     * @param ClockInterface $clock 1.24: clock of the mute check
     * @param TranslatorInterface|null $translator 2.7: the generic line of a message of files only
     * @param ChatReferences|null $references Shows #references as the recipient may see them
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.14: `push_url` and `digest.interval_minutes` asked on every digest; null keeps the values above
     */
    public function __construct(
        private ChatDirectoryInterface $directory,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatUserSettingsRepository $settings,
        private ChatPresence $presence,
        private ChatAccess $access,
        private ChatPresenter $presenter,
        private ChatMarkdownRenderer $markdown,
        private ChatDigestSenderInterface $sender,
        private CacheItemPoolInterface $cache,
        private string $urlTemplate = '/?chat={uuid}',
        private int $intervalMinutes = 60,
        private ?ChatReferences $references = null,
        private ?ChatParticipantRepository $participants = null,
        private ClockInterface $clock = new Clock(),
        private ?TranslatorInterface $translator = null,
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
    ) {
    }

    /**
     * Emails the user a digest of their still unread conversations, unless they are unreachable, opted out,
     * have the app open or already got one within the interval.
     *
     * @param SendChatDigestMessage $command The user to check
     */
    public function __invoke(SendChatDigestMessage $command): void
    {
        // 1.27: a string reference too (ChatUserReferenceInterface); the answer must be exactly that user.
        $key   = (string) $command->userId;
        $found = is_int($command->userId) && !$this->directory instanceof ChatUserReferenceDirectoryInterface
            ? $this->directory->findByIds([$command->userId])
            : array_values($this->access->usersByIds([$key]));
        $user = $found !== [] && ChatUserReferences::key($found[0]) === $key ? $found[0] : null;
        if ($user === null || !$this->access->isReachable($user) || !$this->settings->forUser($user)->isEmailDigest()) {
            return;
        }
        if ($this->presence->statusOf([$user])[$user->getChatPublicId()]['appOpen']) {
            return;
        }
        $sent = $this->cache->getItem('nowo_chat_digest_sent_' . hash('xxh128', $user->getChatPublicId()));
        if ($sent->isHit()) {
            return;
        }
        // Only conversations the user may still read (left channels and lost agent rights send nothing).
        $conversations = array_values(array_filter(
            $this->conversations->findParticipating($user, 50),
            fn (ChatConversation $conversation): bool => $this->access->canView($conversation, $user),
        ));
        $ids = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $conversations);
        // 1.24 (audit KC-L4): conversations the user muted send no e-mail either.
        $now = $this->clock->now();
        foreach ($this->participants?->findForUser($user, $ids) ?? [] as $id => $participant) {
            if ($participant->isMuted($now)) {
                $ids = array_values(array_diff($ids, [$id]));
            }
        }
        // 2.14: the link and the throttle window are read for this digest (runtime settings).
        $runtime         = $this->runtimeSettings?->current();
        $urlTemplate     = $runtime?->pushUrl() ?? $this->urlTemplate;
        $intervalMinutes = $runtime?->digestIntervalMinutes() ?? $this->intervalMinutes;
        $unread          = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids);
        $latest          = $this->messages->findLatestByConversationIds($ids);
        $items           = [];
        foreach ($conversations as $conversation) {
            $count = $unread[(int) $conversation->getId()] ?? 0;
            if ($count === 0) {
                continue;
            }
            $summary = $this->presenter->conversation(
                $conversation,
                $user,
                $this->access->directPeer($conversation, $user),
                $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null,
                true,
                $count,
                null,
                $this->access->isSupportAgent($user),
            );
            $last    = $latest[(int) $conversation->getId()] ?? null;
            $items[] = new ChatDigestItem(
                (string) $summary['title'],
                $count,
                match (true) {
                    $last === null, $last->isDeleted(), $last->isBuzz() => '',
                    // 1.24: a system line is its translated text.
                    $last->isSystem() => mb_substr($this->presenter->botText($last), 0, 140),
                    // 2.7 (spec 259): a message of files only: the generic line (never a file name).
                    $last->getBody() === '' => $this->fileLine($user),
                    default                 => $this->preview($last->getBody(), $user, $conversation, $last->getBotKey()),
                },
                str_replace('{uuid}', $conversation->getUuid(), $urlTemplate),
            );
        }
        if ($items === []) {
            return;
        }
        $this->sender->send($user, $items);
        $this->cache->save($sent->set(true)->expiresAfter($intervalMinutes * 60));
    }

    /** Plain text of the last message in the recipient's locale (#references as the recipient may see them). */
    /** 2.7: the generic line of a message of files only, in the recipient's locale. */
    private function fileLine(ChatUserInterface $user): string
    {
        return $this->translator?->trans('chat.attachment.preview', [], 'NowoChatKitBundle', $user->getChatLocale()) ?? '📎';
    }

    private function preview(string $body, ChatUserInterface $user, ChatConversation $conversation, ?string $botKey): string
    {
        return $this->references instanceof ChatReferences
            ? $this->references->plainText($this->markdown, $body, $user, 140, $user->getChatLocale(), $conversation, botKey: $botKey)
            : $this->markdown->plainText($body, 140);
    }
}
