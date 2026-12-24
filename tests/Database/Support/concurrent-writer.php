<?php

declare(strict_types=1);

/*
 * One of two concurrent writers of tests/Database/ConcurrentWritersTest (ported from audit QD's stress run): each call is
 * one request of a FrankenPHP worker with kernel reset off; after it, what the next request would find is recorded (a
 * transaction left open, a closed manager), then the request boundary runs.
 *
 *   concurrent-writer.php <send|mixed|menu> <calls> <tag> <start timestamp>
 *
 * 1.35: `menu` saves, unsaves, marks unread from and reads the newest message (message info on: read times too);
 * `savecap` saves the first message under `max_per_user: 1`; `unread` marks unread and reads in turn; `readonly` reads;
 * `optout` turns "Share read times" off and on (ending off).
 *
 * 1.36: `forward` forwards the first message into the conversation under one shared `Idempotency-Key` (one effect for
 * both workers); `thread` replies in the first message's thread (a key per call); `edit` edits the first message (edit
 * history on); `delreply` deletes the first message's replies one by one (both workers the same ones); `delroot`
 * deletes the first message halfway through.
 *
 * 2.0: `purge` deletes the seeded channel conversations `room:race-<n>` one by one through
 * ChatMessagingInterface::purgeChannel() (both workers the same ones, at the same moment: one deletes, the other finds
 * nothing; neither throws).
 *
 * 2.5 (client API v1 writes, REQ-RUNTIME-003): through the client API's HTTP kernel with Bearer tokens (one worker
 * request per call): `capisend` sends as Ana with the key `same-<n>` in both workers (a duplicate send under retry: one
 * message per key); `capireact` sets (worker a) or sets and removes in turn (worker b) Luis's 👍 on the first message;
 * `capichat` sends as Ana (worker a) or as Luis (worker b), each with its own keys (the unread counters and read
 * cursors of two senders).
 *
 * 2.28: `capidirect` opens Ana's direct conversation with `person<n>` through the client API, each worker with its own keys
 * (one conversation per pair, one 201); `capidirectkey` does it with the key `open-<n>` in both workers (a retry racing
 * its first attempt: both answer 201). `created` counts the 201 answers.
 *
 * 2.30 (REQ-RUNTIME-003, two devices): `capiunread` marks Luis's conversation unread from the newest message (even
 * calls) and reads it (odd calls) through the client API; `capiread` reads it through the client API; `capithread` moves
 * Luis's read cursor of the first message's thread through the client API, worker a over the replies oldest first,
 * worker b newest first (the cursor ends on the newest reply).
 *
 * 2.33: `capifwd` forwards each `more <n>` message into the conversation through the client API (404 accepted: deleted
 * meanwhile) while `capifwddel` deletes the same messages one by one; `capifwd2` forwards the same `more <n>` messages
 * in both workers, into two different conversations (audit ZOV-M1).
 *
 * 2.34 (the person, REQ-RUNTIME-003): `capiqr` adds Ana's quick replies `qr <n>` with the key `qr-<n>` in both workers for
 * the first 40 calls (a double add: one row per key); `capiqrcap` adds them with each worker's own keys past the cap of
 * 50 (`422 too_many_quick_replies` accepted); `capiset` changes Ana's settings from two devices, worker a the send key
 * (ending `ctrl_enter`), worker b the volume (ending at the last call's number): no change is lost.
 *
 * 2.35 (pinned links, REQ-RUNTIME-003): `capilinkcap` pins links `<tag> <n>` to the seeded conversation with each worker's
 * own keys past `links.max_pinned` (20; `422 too_many_links` accepted); `capilinkkey` pins `same <n>` with the key
 * `link-<n>` in both workers for the first 15 calls (a double add: one link per key); `capilinkedit` (worker a) changes
 * the seeded links `seed <n>` in turn while `capilinkdel` (worker b) removes them one by one (a change after the removal
 * answers 404); `linkdockdel` removes the same links through the dock's path (ChatLinks without a key; `not_found` when
 * the other worker removed it first) and counts its removals in `created`. Audit ZOX-v-M1: `capilinkfirst` pins the
 * first link of Ana's direct conversation with `fresh<n>` (worker a even, worker b odd n), `capiqrfirst` adds the first
 * quick reply of `fresh<n>`: first writes of different conversations / people into neighbouring index ranges.
 *
 * 2.36 (own support tickets, REQ-RUNTIME-003): `capisupfirst` opens support and chooses the topic of `fresh<n>` through the
 * client API (worker a even, worker b odd n; first drafts and tickets of different people); `capisupkey` does it for
 * `person<n>` with the keys `open-<n>` / `topic-<n>` in both workers (one draft, one ticket per key); `capisuptopic`
 * chooses the topic of `person<n>`'s seeded draft through the client API (404 accepted: opened meanwhile) while
 * `supdocktopic` chooses another topic of the same draft through the dock's path; `capisupreopen` reopens
 * `person<n>`'s resolved ticket through the client API (422 `read_only` accepted) while `supclose` has an agent close it.
 *
 * 2.37 (the agents' inbox, REQ-RUNTIME-003): the agent tokens are `agent-a` (Agent Zed) for worker a and `agent-b` (Agent
 * Yan) for worker b. `capiagassign` assigns `person<n>`'s ticket to Agent Zed in both workers with each worker's own keys
 * (two agents assigning one ticket: one line); `capiagassignab` has worker a assign the even people's tickets to Agent
 * Zed and worker b the odd ones to Agent Yan (different tickets and agents); `capiagclose` closes the ticket while
 * `capiagreopen` reopens it; `capiagstatus` sets it waiting while the other worker runs `capiagassign`. 2.37 (audit
 * ZOZ-I6, ZOZ-L2): `capiagtopic` changes the ticket's topic to `incident`; `dockresolve` runs the dock's resolve button
 * on it (ChatSupportTickets::changeStatus() from open or waiting only, Agent Zed).
 *
 * 2.6 (spec 259, REQ-RUNTIME-003): with the test card providers: `cardsend` sends a message with a typed card (canShare
 * asked outside the unit), `carddel` deletes Ana's newest message that still holds a card (card create against delete),
 * `cardread` reads the newest messages as Luis with their cards rendered (a reader against the deletions).
 *
 * Prints one JSON line: {ok, failures, poisoned, closed}.
 */

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Service\ChatForwarder;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatMessaging;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Nowo\ChatKitBundle\Worker\ChatRequestBoundaryListener;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $mode, $calls, $tag, $start] = $argv + [null, 'send', '50', 'a', '0'];
$warm                           = str_starts_with((string) $mode, 'warm-');
$mode                           = $warm ? substr((string) $mode, 5) : $mode;
$menuModes                      = ['menu', 'savecap', 'unread', 'readonly', 'optout'];
$threadModes                    = ['forward', 'thread', 'edit', 'delreply', 'delroot', 'bcast', 'bcastab'];
$clientModes                    = ['capisend', 'capireact', 'capichat', 'capidirect', 'capidirectkey', 'capiunread', 'capiread', 'capithread', 'capipin', 'capisave', 'capisaveflip', 'capifwd', 'capifwddel', 'capifwd2', 'capiqr', 'capiqrcap', 'capiset', 'capilinkcap', 'capilinkkey', 'capilinkedit', 'capilinkdel', 'linkdockdel', 'capilinkfirst', 'capiqrfirst', 'capisupfirst', 'capisupkey', 'capisuptopic', 'supdocktopic', 'capisupreopen', 'supclose', 'capisupresume', 'capisupresumeab', 'capiagassign', 'capiagassignab', 'capiagclose', 'capiagreopen', 'capiagstatus', 'capiagtopic', 'dockresolve'];
$cardModes                      = ['cardsend', 'carddel', 'cardread'];
$kernel                         = new TestKernel(match (true) {
    in_array($mode, $menuModes, true)   => ['profiles' => ['default' => ['message_menu' => ['save' => ['enabled' => true, 'max_per_user' => $mode === 'savecap' ? 1 : 500], 'message_info' => ['enabled' => true]]]]],
    in_array($mode, $threadModes, true) => ['profiles' => ['default' => ['message_menu' => ['forward' => ['enabled' => true], 'threads' => ['enabled' => true], 'edit_history' => ['enabled' => true, 'max_revisions' => 200]]]]],
    in_array($mode, $clientModes, true) => ['profiles' => ['default' => [
        'client_api'   => ['principal_resolver' => TestClientPrincipalResolver::class, 'writes' => true, 'contacts' => true, 'support' => true, 'support_agents' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        'limits'       => ['reads_per_minute' => 100_000, 'actions_per_minute' => 100_000, 'send_per_minute' => 100_000],
        'message_menu' => ['threads' => ['enabled' => true], 'save' => ['enabled' => true], 'forward' => ['enabled' => true]],
        // 2.32: every message of the pin race may be pinned.
        'max_pins' => 1000,
    ]]],
    default => [],
}, cardProviders: in_array($mode, $cardModes, true));
$kernel->boot();
$container = $kernel->getContainer();
$registry  = $container->get('doctrine');
assert($registry instanceof ManagerRegistry);
$chat = $container->get(ChatService::class);
assert($chat instanceof ChatService);
$menu = $container->get(ChatMessageActions::class);
assert($menu instanceof ChatMessageActions);
$forwarder = $container->get(ChatForwarder::class);
assert($forwarder instanceof ChatForwarder);
$threads = $container->get(ChatThreads::class);
assert($threads instanceof ChatThreads);
$settings = $container->get(ChatUserSettingsRepository::class);
assert($settings instanceof ChatUserSettingsRepository);
$boundary = $container->get(ChatRequestBoundaryListener::class);
assert($boundary instanceof ChatRequestBoundaryListener);
$messaging = $container->get(ChatMessaging::class);
assert($messaging instanceof ChatMessaging);
$http = $container->get('http_kernel');
assert($http instanceof HttpKernelInterface && $http instanceof TerminableInterface);
$testServices = $container->get('test.service_container');
assert($testServices instanceof ContainerInterface);
$created = 0;
// 2.5: one client API request of this worker (Bearer token, JSON body, Idempotency-Key); a 2xx is a success.
// 2.33: `$gone` accepts a 404 (a forward of a message deleted meanwhile) as an answer.
$api = static function (string $method, string $uri, string $token, ?string $body, string $key, bool $gone = false, int $accept = 0) use ($http, &$created): array {
    $request  = Request::create('/api/chat/v1' . $uri, $method, [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_IDEMPOTENCY_KEY' => $key, 'CONTENT_TYPE' => 'application/json'], $body);
    $response = $http->handle($request);
    $http->terminate($request, $response);
    if ($response->getStatusCode() >= 300 && !($gone && $response->getStatusCode() === 404) && $response->getStatusCode() !== $accept) {
        throw new RuntimeException('HTTP ' . $response->getStatusCode() . ' ' . $response->getContent());
    }
    $created += $response->getStatusCode() === 201 ? 1 : 0;
    // 2.36: the answer, for a write that follows from it.
    $decoded = json_decode((string) $response->getContent(), true);

    return is_array($decoded) ? $decoded : [];
};
$em = static function () use ($registry): EntityManagerInterface {
    $manager = $registry->getManager();
    assert($manager instanceof EntityManagerInterface);

    return $manager;
};
// YB-2: `warm-<mode>` boots this kernel config and writes every Doctrine proxy class to the shared cache, so the racing writers
// never generate proxies concurrently on a cold cache (a half-written proxy file fails the other process's require).
if ($warm) {
    foreach ($registry->getManagers() as $manager) {
        assert($manager instanceof EntityManagerInterface);
        $manager->getProxyFactory()->generateProxyClasses($manager->getMetadataFactory()->getAllMetadata());
    }
    echo json_encode(['ok' => 0, 'failures' => [], 'poisoned' => 0, 'closed' => 0]);

    return;
}
if (in_array($mode, $clientModes, true)) {
    $tokens = $testServices->get(TestClientPrincipalResolver::class);
    assert($tokens instanceof TestClientPrincipalResolver);
    foreach (['ana', 'luis'] as $name) {
        $tokens->grant($name, $em()->getRepository(TestUser::class)->findOneBy(['name' => $name]) ?? throw new RuntimeException($name), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-' . $name);
    }
    $em()->clear();
}
while (microtime(true) < (float) $start) {
    usleep(1000);
}

$ok       = 0;
$failures = [];
$poisoned = 0;
$closed   = 0;
for ($i = 0; $i < (int) $calls; ++$i) {
    $op = match ($mode) {
        'mixed' => ['send', 'react', 'read', 'archive'][$i % 4],
        'menu'  => ['save', 'unread', 'read', 'unsave'][$i % 4],
        // 1.35 (audit TK I3): saves at the cap, unread against read (TK-7), opt-out against read (TK-4).
        'savecap'  => 'savecap',
        'unread'   => $i % 2 === 0 ? 'unread' : 'read',
        'readonly' => 'read',
        'optout'   => 'optout',
        'forward'  => 'forward',
        'thread'   => 'thread',
        // 2.42 (spec 027): broadcast replies — both people in one thread (every other call plain), or two people in two
        // conversations.
        'bcast'   => $i % 2 === 0 ? 'bcast' : 'thread',
        'bcastab' => 'bcastab',
        'edit'    => 'edit',
        // 1.36 (audit UB-4): both workers delete the same replies; one deletes the root while the other replies.
        'delreply' => 'delreply',
        'delroot'  => $i === intdiv((int) $calls, 2) ? 'delroot' : 'idle',
        // 2.0: both workers purge the same channel conversations in the same order.
        'purge' => 'purge',
        // 2.5: client API writes.
        'capisend'  => 'capisend',
        'capireact' => $tag === 'a' || $i % 2 === 0 ? 'capiput' : 'capidelete',
        'capichat'  => 'capichat',
        // 2.28
        'capidirect', 'capidirectkey' => 'capidirect',
        // 2.30
        'capiunread' => $i % 2 === 0 ? 'capiunread' : 'capiread',
        'capiread'   => 'capiread',
        'capithread' => 'capithread',
        // 2.32
        'capipin'  => 'capipin',
        'capisave' => 'capisave',
        // 2.38.1 (audit ZPD-I4): both workers save and unsave in turn, so every save meets the rows the unsaves left.
        'capisaveflip' => 'capisaveflip',
        // 2.33
        'capifwd'    => 'capifwd',
        'capifwddel' => 'capifwddel',
        'capifwd2'   => 'capifwd2',
        // 2.34
        'capiqr'    => $i < 40 ? 'capiqr' : 'idle',
        'capiqrcap' => 'capiqrcap',
        'capiset'   => 'capiset',
        // 2.35
        'capilinkcap'  => 'capilinkcap',
        'capilinkkey'  => $i < 15 ? 'capilinkkey' : 'idle',
        'capilinkedit' => 'capilinkedit',
        'capilinkdel'  => $i < 20 ? 'capilinkdel' : 'idle',
        'linkdockdel'  => $i < 20 ? 'linkdockdel' : 'idle',
        // 2.35 (audit ZOX-v-M1)
        'capilinkfirst', 'capiqrfirst' => $mode,
        // 2.36
        'capisupfirst', 'capisupkey', 'capisuptopic', 'supdocktopic', 'capisupreopen', 'supclose', 'capisupresume', 'capisupresumeab' => $mode,
        // 2.37
        'capiagassign', 'capiagclose', 'capiagreopen', 'capiagstatus', 'capiagtopic', 'dockresolve' => $mode,
        'capiagassignab'                                                                            => $i < intdiv((int) $calls, 2) ? $mode : 'idle',
        // 2.6
        'cardsend' => 'cardsend',
        'carddel'  => 'carddel',
        'cardread' => 'cardread',
        default    => 'send',
    };
    try {
        $ana   = $em()->getRepository(TestUser::class)->findOneBy(['name' => 'ana']) ?? throw new RuntimeException('ana');
        $luis  = $em()->getRepository(TestUser::class)->findOneBy(['name' => 'luis']) ?? throw new RuntimeException('luis');
        $dm    = $em()->getRepository(ChatConversation::class)->findOneBy(['kind' => 'direct'], ['id' => 'ASC']) ?? throw new RuntimeException('dm');
        $last  = static fn (): ChatMessage => $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm], ['id' => 'DESC']) ?? throw new RuntimeException('message');
        $first = static fn (): ChatMessage => $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm], ['id' => 'ASC']) ?? throw new RuntimeException('first');
        match ($op) {
            'send'    => $chat->send($tag === 'a' ? $ana : $luis, $dm, $tag . ' ' . $i . ' @[ana](' . $ana->getChatPublicId() . ')'),
            'react'   => $chat->toggleReaction($luis, $last(), '👍'),
            'read'    => $chat->markRead($luis, $dm, (int) $last()->getId()),
            'archive' => $chat->archive($luis, [$dm], $i % 8 < 4),
            'save'    => $menu->markSaved($luis, $last(), true),
            'unsave'  => $menu->markSaved($luis, $last(), false),
            'unread'  => $menu->markUnreadFrom($luis, $last()),
            // Each call another of the first messages; over the cap the service refuses (a soft cap, docs/CONCURRENCY.md).
            'savecap' => $menu->markSaved($luis, $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm], ['id' => 'ASC']) ?? throw new RuntimeException('first'), true),
            'forward' => $forwarder->forward($luis, $first(), [['conversationUuid' => $dm->getUuid()]], null, 'one-forward'),
            'thread'  => $threads->reply($tag === 'a' ? $ana : $luis, $first(), $tag . ' reply ' . $i, $tag . '-' . $i),
            'bcast'   => $threads->reply($tag === 'a' ? $ana : $luis, $first(), $tag . ' loud ' . $i, $tag . '-' . $i, broadcast: true),
            'bcastab' => (static function () use ($threads, $em, $tag, $i): void {
                $users  = $em()->getRepository(TestUser::class);
                $author = $users->findOneBy(['name' => $tag === 'a' ? 'luis' : 'bea']) ?? throw new RuntimeException('author');
                $room   = $em()->getRepository(ChatConversation::class)->findBy(['kind' => 'direct'], ['id' => 'ASC'])[$tag === 'a' ? 0 : 1] ?? throw new RuntimeException('room');
                $root   = $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $room], ['id' => 'ASC']) ?? throw new RuntimeException('root');
                $threads->reply($author, $root, $tag . ' loud ' . $i, $tag . '-' . $i, broadcast: true);
            })(),
            'edit'     => $chat->edit($first(), $tag . ' edit ' . $i),
            'delreply' => $chat->delete($ana, $em()->getRepository(ChatMessage::class)->findBy(['threadRoot' => $first()], ['id' => 'ASC'])[$i] ?? throw new RuntimeException('reply')),
            'delroot'  => $chat->delete($ana, $first()),
            'idle'     => usleep(2000),
            // True for the worker that deleted it, false for the one that found it gone: both are success.
            'purge'      => $messaging->purgeChannel('room:race-' . $i),
            'capisend'   => $api('POST', '/conversations/' . $dm->getUuid() . '/messages', 'ana', '{"text":"same ' . $i . '"}', 'same-' . $i),
            'capiput'    => $api('PUT', '/conversations/' . $dm->getUuid() . '/messages/' . $first()->getUuid() . '/reactions/' . rawurlencode('👍'), 'luis', null, $tag . '-' . $i),
            'capidelete' => $api('DELETE', '/conversations/' . $dm->getUuid() . '/messages/' . $first()->getUuid() . '/reactions/' . rawurlencode('👍'), 'luis', null, $tag . '-' . $i),
            'capichat'   => $api('POST', '/conversations/' . $dm->getUuid() . '/messages', $tag === 'a' ? 'ana' : 'luis', '{"text":"' . $tag . ' ' . $i . '"}', $tag . '-' . $i),
            'capidirect' => $api('POST', '/direct', 'ana', json_encode(['userUuid' => $em()->getRepository(TestUser::class)->findOneBy(['name' => 'person' . $i])?->getChatPublicId()], \JSON_THROW_ON_ERROR), ($mode === 'capidirectkey' ? 'open' : $tag) . '-' . $i),
            'capiunread' => $api('POST', '/conversations/' . $dm->getUuid() . '/messages/' . $last()->getUuid() . '/unread', 'luis', null, $tag . '-' . $i),
            'capiread'   => $api('POST', '/conversations/' . $dm->getUuid() . '/read', 'luis', json_encode(['messageId' => (int) $last()->getId()], \JSON_THROW_ON_ERROR), $tag . '-' . $i),
            'capithread' => (static function () use ($api, $em, $dm, $first, $tag, $i, $calls): void {
                $replies = $em()->getRepository(ChatMessage::class)->findBy(['threadRoot' => $first()], ['id' => 'ASC']);
                $reply   = $replies[$tag === 'a' ? $i % count($replies) : count($replies) - 1 - ($i % count($replies))] ?? throw new RuntimeException('reply ' . $calls);
                $api('POST', '/conversations/' . $dm->getUuid() . '/messages/' . $first()->getUuid() . '/thread/read', 'luis', json_encode(['messageId' => (int) $reply->getId()], \JSON_THROW_ON_ERROR), $tag . '-' . $i);
            })(),
            // 2.32: both workers pin the same message under their own keys (one line per message), and save the same one.
            'capipin'      => $api('POST', '/conversations/' . $dm->getUuid() . '/messages/' . ($em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm, 'body' => 'more ' . $i]) ?? throw new RuntimeException('more ' . $i))->getUuid() . '/pin', 'ana', null, $tag . '-' . $i),
            'capisave'     => $api($i % 3 === 2 ? 'DELETE' : 'PUT', '/conversations/' . $dm->getUuid() . '/messages/' . $first()->getUuid() . '/save', 'luis', null, $tag . '-' . $i),
            'capisaveflip' => $api($i % 2 === 1 ? 'DELETE' : 'PUT', '/conversations/' . $dm->getUuid() . '/messages/' . $first()->getUuid() . '/save', 'luis', null, $tag . '-' . $i),
            // 2.33: Ana forwards each `more <n>` message into the conversation through the client API while the other
            // worker deletes it: a forward after the delete answers 404, never a copy of a tombstone.
            'capifwd' => (static function () use ($api, $em, $dm, $tag, $i): void {
                $source = $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm, 'body' => 'more ' . $i, 'forwarded' => false]);
                if (!$source instanceof ChatMessage) {
                    // Deleted before this worker read it (a tombstone has no body): nothing to forward.
                    return;
                }
                $api('POST', '/conversations/' . $dm->getUuid() . '/messages/' . $source->getUuid() . '/forward', 'ana', json_encode(['targets' => [['conversationUuid' => $dm->getUuid()]]], \JSON_THROW_ON_ERROR), $tag . '-' . $i, true);
            })(),
            // 2.33 (audit ZOV-M1): both workers forward the same `more <n>` message as Ana, worker a into the seeded
            // conversation, worker b into Ana's conversation with Bea: two units holding the copies' foreign keys on one source.
            'capifwd2' => (static function () use ($api, $em, $dm, $tag, $i): void {
                $source = $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm, 'body' => 'more ' . $i, 'forwarded' => false]) ?? throw new RuntimeException('more ' . $i);
                $target = $tag === 'a' ? $dm : ($em()->getRepository(ChatConversation::class)->findOneBy(['kind' => 'direct'], ['id' => 'DESC']) ?? throw new RuntimeException('bea'));
                $api('POST', '/conversations/' . $dm->getUuid() . '/messages/' . $source->getUuid() . '/forward', 'ana', json_encode(['targets' => [['conversationUuid' => $target->getUuid()]]], \JSON_THROW_ON_ERROR), $tag . '-' . $i);
            })(),
            'capifwddel' => (static function () use ($chat, $em, $ana, $dm, $i): void {
                $source = $em()->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm, 'body' => 'more ' . $i, 'forwarded' => false]);
                if ($source instanceof ChatMessage) {
                    $chat->delete($ana, $source);
                }
            })(),
            // 2.34: a double add under one key per call, the cap under a race, and settings from two devices.
            'capiqr'    => $api('POST', '/person/quick-replies', 'ana', json_encode(['title' => 'qr ' . $i, 'body' => 'x'], \JSON_THROW_ON_ERROR), 'qr-' . $i),
            'capiqrcap' => $api('POST', '/person/quick-replies', 'ana', json_encode(['title' => $tag . ' ' . $i, 'body' => 'x'], \JSON_THROW_ON_ERROR), $tag . '-' . $i, false, 422),
            'capiset'   => $api('PATCH', '/person/settings', 'ana', json_encode($tag === 'a' ? ['sendKey' => $i % 2 === 0 ? 'enter' : 'ctrl_enter'] : ['volume' => $i], \JSON_THROW_ON_ERROR), $tag . '-' . $i),
            // 2.35: the cap under a race, a double add under one key per call, and changes against removals.
            'capilinkcap'                 => $api('POST', '/conversations/' . $dm->getUuid() . '/pinned-links', 'ana', json_encode(['url' => 'https://example.com/' . $tag . '/' . $i, 'title' => $tag . ' ' . $i], \JSON_THROW_ON_ERROR), $tag . '-' . $i, false, 422),
            'capilinkkey'                 => $api('POST', '/conversations/' . $dm->getUuid() . '/pinned-links', 'ana', json_encode(['url' => 'https://example.com/same/' . $i, 'title' => 'same ' . $i], \JSON_THROW_ON_ERROR), 'link-' . $i),
            'capilinkedit', 'capilinkdel' => (static function () use ($api, $em, $dm, $op, $tag, $i): void {
                $link = $em()->getRepository(ChatConversationLink::class)->findOneBy(['conversation' => $dm, 'title' => 'seed ' . ($i % 20)]);
                if (!$link instanceof ChatConversationLink) {
                    // Removed before this worker read it: nothing to change.
                    return;
                }
                $path = '/conversations/' . $dm->getUuid() . '/pinned-links/' . $link->getUuid();
                $op === 'capilinkdel'
                    ? $api('DELETE', $path, 'luis', null, $tag . '-' . $i, true)
                    : $api('PATCH', $path, 'ana', json_encode(['url' => 'https://example.com/edited/' . $i, 'title' => 'seed ' . ($i % 20)], \JSON_THROW_ON_ERROR), $tag . '-' . $i, true);
            })(),
            // Audit ZOX-v-M1: first writes into neighbouring empty index ranges (worker a the even, worker b the odd
            // `fresh<n>`): the first pinned link of Ana's direct conversation with that person, the person's first quick
            // reply. No 1213 / 503.
            'capilinkfirst' => (static function () use ($api, $em, $tag, $i): void {
                $index = 2 * $i + ($tag === 'b' ? 1 : 0);
                $fresh = $em()->getRepository(ChatConversation::class)->findBy(['kind' => 'direct'], ['id' => 'ASC'], 1, 1 + $index)[0] ?? throw new RuntimeException('fresh conversation ' . $index);
                $api('POST', '/conversations/' . $fresh->getUuid() . '/pinned-links', 'ana', json_encode(['url' => 'https://example.com/first/' . $index], \JSON_THROW_ON_ERROR), $tag . '-' . $i);
            })(),
            'capiqrfirst' => (static function () use ($api, $em, $testServices, $tag, $i): void {
                $name   = 'fresh' . (2 * $i + ($tag === 'b' ? 1 : 0));
                $tokens = $testServices->get(TestClientPrincipalResolver::class);
                assert($tokens instanceof TestClientPrincipalResolver);
                $tokens->grant($name, $em()->getRepository(TestUser::class)->findOneBy(['name' => $name]) ?? throw new RuntimeException($name), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-' . $name);
                $api('POST', '/person/quick-replies', $name, json_encode(['title' => 'first', 'body' => 'x'], \JSON_THROW_ON_ERROR), $tag . '-' . $i);
            })(),
            // The dock's removal (ChatLinks without a key) against the client API's: a link gone meanwhile is the
            // dock's 404 (`not_found`), never a second removal.
            'linkdockdel' => (static function () use ($testServices, $em, $dm, $ana, $i, &$created): void {
                $link = $em()->getRepository(ChatConversationLink::class)->findOneBy(['conversation' => $dm, 'title' => 'seed ' . ($i % 20)]);
                if (!$link instanceof ChatConversationLink) {
                    return;
                }
                $links = $testServices->get(ChatLinks::class);
                assert($links instanceof ChatLinks);
                try {
                    $links->remove($ana, $link);
                    ++$created;
                } catch (InvalidArgumentException $gone) {
                    if ($gone->getMessage() !== 'not_found') {
                        throw $gone;
                    }
                }
            })(),
            // 2.36: first tickets of different people, one ticket per key, the client's topic against the dock's, a
            // reopen against an agent's close.
            'capisupfirst', 'capisupkey' => (static function () use ($api, $em, $testServices, $mode, $tag, $i): void {
                $name   = $mode === 'capisupkey' ? 'person' . $i : 'fresh' . (2 * $i + ($tag === 'b' ? 1 : 0));
                $tokens = $testServices->get(TestClientPrincipalResolver::class);
                assert($tokens instanceof TestClientPrincipalResolver);
                $tokens->grant($name, $em()->getRepository(TestUser::class)->findOneBy(['name' => $name]) ?? throw new RuntimeException($name), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-' . $name);
                $key  = $mode === 'capisupkey' ? (string) $i : $tag . '-' . $i;
                $uuid = $api('POST', '/support', $name, '{}', 'open-' . $key)['conversation']['uuid'] ?? throw new RuntimeException('no conversation');
                $api('POST', '/support/' . $uuid . '/topic', $name, '{"topic":"billing"}', 'topic-' . $key);
            })(),
            'capisuptopic', 'capisupreopen' => (static function () use ($api, $em, $testServices, $mode, $tag, $i): void {
                $name   = 'person' . $i;
                $person = $em()->getRepository(TestUser::class)->findOneBy(['name' => $name]) ?? throw new RuntimeException($name);
                $tokens = $testServices->get(TestClientPrincipalResolver::class);
                assert($tokens instanceof TestClientPrincipalResolver);
                $tokens->grant($name, $person, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-' . $name);
                $support = $em()->getRepository(ChatConversation::class)->findOneBy(['kind' => 'support', 'supportOwner' => $person]) ?? throw new RuntimeException('support ' . $name);
                $mode === 'capisuptopic'
                    ? $api('POST', '/support/' . $support->getUuid() . '/topic', $name, '{"topic":"billing"}', $tag . '-' . $i, true)
                    : $api('POST', '/support/' . $support->getUuid() . '/status', $name, '{"status":"open"}', $tag . '-' . $i, false, 422);
            })(),
            // Audit ZOY-L1: "continue" with the person's draft against a topic choice of that draft (`capisupresume`), and
            // continues of different people whose drafts hold messages (`capisupresumeab`: worker a even, b odd people).
            'capisupresume', 'capisupresumeab' => (static function () use ($api, $em, $testServices, $mode, $tag, $i, $calls): void {
                if ($mode === 'capisupresumeab' && $i >= intdiv((int) $calls, 2)) {
                    return;
                }
                $name   = 'person' . ($mode === 'capisupresume' ? $i : 2 * $i + ($tag === 'b' ? 1 : 0));
                $person = $em()->getRepository(TestUser::class)->findOneBy(['name' => $name]) ?? throw new RuntimeException($name);
                $tokens = $testServices->get(TestClientPrincipalResolver::class);
                assert($tokens instanceof TestClientPrincipalResolver);
                $tokens->grant($name, $person, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-' . $name);
                $rows   = $em()->getRepository(ChatConversation::class)->findBy(['kind' => 'support', 'supportOwner' => $person], ['id' => 'ASC']);
                $ticket = $rows[0] ?? throw new RuntimeException('ticket ' . $name);
                $draft  = $rows[1] ?? throw new RuntimeException('draft ' . $name);
                $api('POST', '/support/' . $ticket->getUuid() . '/resume', $name, json_encode(['draftUuid' => $draft->getUuid()], \JSON_THROW_ON_ERROR), $tag . '-' . $i);
            })(),
            // 2.37: an agent's changes of `person<n>`'s ticket through the client API (worker a: Agent Zed, b: Agent Yan).
            'capiagassign', 'capiagassignab', 'capiagclose', 'capiagreopen', 'capiagstatus', 'capiagtopic' => (static function () use ($api, $em, $testServices, $mode, $tag, $i): void {
                $agentName = $tag === 'b' ? 'Agent Yan' : 'Agent Zed';
                $token     = 'agent-' . $tag;
                $tokens    = $testServices->get(TestClientPrincipalResolver::class);
                assert($tokens instanceof TestClientPrincipalResolver);
                $tokens->grant($token, $em()->getRepository(TestUser::class)->findOneBy(['name' => $agentName]) ?? throw new RuntimeException($agentName), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE, ChatClientPrincipal::SCOPE_SUPPORT], null, 'tok-' . $token);
                $person         = $em()->getRepository(TestUser::class)->findOneBy(['name' => 'person' . ($mode === 'capiagassignab' ? 2 * $i + ($tag === 'b' ? 1 : 0) : $i)]) ?? throw new RuntimeException('person ' . $i);
                $ticket         = $em()->getRepository(ChatConversation::class)->findOneBy(['kind' => 'support', 'supportOwner' => $person], ['id' => 'ASC']) ?? throw new RuntimeException('ticket ' . $i);
                $assignee       = $em()->getRepository(TestUser::class)->findOneBy(['name' => $mode === 'capiagassignab' ? $agentName : 'Agent Zed']) ?? throw new RuntimeException('assignee');
                [$route, $body] = match ($mode) {
                    'capiagassign', 'capiagassignab' => ['assign', ['assignee' => $assignee->getChatPublicId()]],
                    'capiagclose'                    => ['status', ['status' => 'closed']],
                    'capiagreopen'                   => ['status', ['status' => 'open']],
                    'capiagtopic'                    => ['topic', ['topic' => 'incident']],
                    default                          => ['status', ['status' => 'waiting']],
                };
                $api('POST', '/support/inbox/' . $ticket->getUuid() . '/' . $route, $token, json_encode($body, \JSON_THROW_ON_ERROR), $tag . '-' . $i);
            })(),
            // 2.37 (audit ZOZ-L2): the dock's resolve button on a ticket (ChatApiController::resolve()), by Agent Zed.
            'dockresolve' => (static function () use ($em, $testServices, $i): void {
                $person  = $em()->getRepository(TestUser::class)->findOneBy(['name' => 'person' . $i]) ?? throw new RuntimeException('person ' . $i);
                $ticket  = $em()->getRepository(ChatConversation::class)->findOneBy(['kind' => 'support', 'supportOwner' => $person], ['id' => 'ASC']) ?? throw new RuntimeException('ticket ' . $i);
                $tickets = $testServices->get(ChatSupportTickets::class);
                assert($tickets instanceof ChatSupportTickets);
                $tickets->changeStatus($em()->getRepository(TestUser::class)->findOneBy(['name' => 'Agent Zed']) ?? throw new RuntimeException('agent'), $ticket, SupportStatus::Resolved, true, onlyFrom: [SupportStatus::Open, SupportStatus::Waiting]);
            })(),
            'supdocktopic', 'supclose' => (static function () use ($em, $testServices, $mode, $i): void {
                $person = $em()->getRepository(TestUser::class)->findOneBy(['name' => 'person' . $i]) ?? throw new RuntimeException('person ' . $i);
                // The person's draft (the newest support conversation) for a topic choice, their ticket for a close.
                $rows    = $em()->getRepository(ChatConversation::class)->findBy(['kind' => 'support', 'supportOwner' => $person], ['id' => 'DESC'], 1);
                $support = $rows[0] ?? throw new RuntimeException('support ' . $i);
                $tickets = $testServices->get(ChatSupportTickets::class);
                assert($tickets instanceof ChatSupportTickets);
                // The dock's topic route only lets the requester choose the topic of a draft.
                $mode === 'supdocktopic'
                    ? ($support->isSupportDraft() ? $tickets->chooseTopic($person, $support, 'incident') : null)
                    : $tickets->changeStatus($em()->getRepository(TestUser::class)->findOneBy(['name' => 'Agent Zed']) ?? throw new RuntimeException('agent'), $support, SupportStatus::Closed, true);
            })(),
            'cardsend' => $chat->send($ana, $dm, 'card ' . $i . "\n\n#[…](note:n" . $i . ')'),
            'carddel'  => (static function () use ($em, $chat, $ana, $dm): void {
                $carded = $em()->createQueryBuilder()->select('m')->from(ChatMessage::class, 'm')
                    ->where('m.conversation = :dm AND m.deletedAt IS NULL AND m.body LIKE :card')->setParameter('dm', $dm)->setParameter('card', '%(note:%')
                    ->orderBy('m.id', 'DESC')->setMaxResults(1)->getQuery()->getResult();
                $carded === [] ? usleep(2000) : $chat->delete($ana, $carded[0]);
            })(),
            'cardread' => (static function () use ($em, $testServices, $luis, $dm): void {
                $presenter  = $testServices->get(ChatPresenter::class);
                $references = $testServices->get(ChatReferences::class);
                assert($presenter instanceof ChatPresenter && $references instanceof ChatReferences);
                $page = $em()->getRepository(ChatMessage::class)->findBy(['conversation' => $dm], ['id' => 'DESC'], 20);
                $references->prime($luis, $page);
                foreach ($page as $message) {
                    $view = $presenter->message($message, $luis);
                    if ($message->isDeleted() && $view['references'] !== []) {
                        throw new RuntimeException('a deleted message showed a card');
                    }
                }
            })(),
            'optout' => (static function () use ($settings, $luis, $i): void {
                $mine = $settings->forUser($luis);
                $mine->setShareReadTimes($i % 2 === 0);
                $settings->save($mine);
            })(),
        };
        ++$ok;
    } catch (InvalidArgumentException $refused) {
        // `too_many_saved`: the cap answered, as it should.
        // 1.36: `not_threadable`: a reply to a root deleted meanwhile is refused, as it should.
        in_array($refused->getMessage(), ['too_many_saved', 'not_threadable'], true) ? ++$ok : $failures[$op . ': ' . $refused->getMessage()] = ($failures[$op . ': ' . $refused->getMessage()] ?? 0) + 1;
    } catch (Throwable $failure) {
        // 2.38.1: an API answer keeps its status (`HTTP 409`: a lock conflict reported, `HTTP 500`: a failure), not only the class.
        $label            = $op . ': ' . $failure::class . (str_starts_with($failure->getMessage(), 'HTTP ') ? ' ' . substr($failure->getMessage(), 0, 8) : '');
        $failures[$label] = ($failures[$label] ?? 0) + 1;
    }
    // What the next request of this worker finds.
    if ($em()->getConnection()->getTransactionNestingLevel() > 0) {
        ++$poisoned;
    }
    $boundary->clear();
    if (!$em()->isOpen()) {
        ++$closed;
        $registry->resetManager();
    }
    $em()->clear();
}

echo json_encode(['ok' => $ok, 'failures' => $failures, 'poisoned' => $poisoned, 'closed' => $closed, 'created' => $created], \JSON_THROW_ON_ERROR), "\n";
