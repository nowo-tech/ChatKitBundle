<?php

declare(strict_types=1);

/*
 * One process of ChatImportHistoryRaceTest (2.45, contract "merge into native"), on the real database of
 * CHAT_KIT_RACE_DATABASE_URL. That has to be a throwaway database: `setup` drops everything in it. A database whose name
 * has no `test`, `race` or `throwaway` part is refused.
 *
 *     import_history.php setup <natives>                      prints {channel, ids} (Ana's natives, Bob an admin)
 *     import_history.php begin <channel uuid> <merge|replace>  prints {run}
 *     import_history.php chunk <run> <first> <count> [start hold|crash]
 *     import_history.php seal|advance|discard <run> [start hold|crash]
 *     import_history.php post <email> <channel uuid> <start>   prints {result, ms}
 *     import_history.php check <channel uuid>
 *
 * With `start hold` the call waits for `start`, runs inside an outer transaction (its locks stay taken) and commits after
 * `hold` ms; with `crash` the process exits inside that transaction, before the commit (the database rolls the unit
 * back, as for a killed worker).
 */

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Service\ChatDraft;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestImportPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Psr\Container\ContainerInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const KEY = 'slack:T1:C9';

$database = ltrim((string) parse_url((string) TestKernel::databaseUrl(), \PHP_URL_PATH), '/');
if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
    throw new RuntimeException(sprintf('Refusing to use database "%s": setup drops everything in it.', $database));
}

// One row per step and a short budget: a seal or a clearing takes several calls.
$kernel = new TestKernel(['profiles' => ['default' => [
    'channels'       => ['enabled' => true, 'key_prefix' => 'chatkit:', 'policy' => TestChannelPolicy::class, 'group_source' => TestGroupSource::class],
    'import'         => ['enabled' => true, 'policy' => TestImportPolicy::class, 'replace_policy' => TestReplacePolicy::class, 'merge_batch' => 1, 'step_budget_ms' => 100],
    'message_menu'   => ['threads' => ['enabled' => true]],
    'retention_days' => 3650,
]]]);
$kernel->boot();
$container = $kernel->getContainer();
$em        = $container->get(TestKernel::ENTITY_MANAGER_ALIAS);
assert($em instanceof EntityManagerInterface);
$connection = $em->getConnection();
// A hang fails fast: no lock wait of this process lasts more than 15 s (the servers' default is 50 s, or none).
$platform = $connection->getDatabasePlatform();
if ($platform instanceof AbstractMySQLPlatform) {
    $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 15');
} elseif ($platform instanceof PostgreSQLPlatform) {
    $connection->executeStatement("SET lock_timeout = '15s'");
}
$services = $container->get('test.service_container');
assert($services instanceof ContainerInterface);
$import = $services->get(ChatImportInterface::class);
assert($import instanceof ChatImportInterface && $import instanceof ChatImportChannelAdvanceInterface);
$command = $argv[1] ?? '';

$user = static function (string $email) use ($em): TestUser {
    $user = $em->getRepository(TestUser::class)->findOneBy(['email' => $email]);
    assert($user instanceof TestUser);

    return $user;
};
$view = static fn (ChatImportChannelView $view): array => ['state' => $view->state, 'phase' => $view->phase, 'remaining' => $view->remaining, 'counts' => $view->counts];
/**
 * Runs `$call` as the command's options say (now; at `start` with its locks held `hold` ms; or crashing before the
 * commit) and prints its answer.
 */
$run = static function (Closure $call, array $options) use ($connection): void {
    $crash = ($options[0] ?? '') === 'crash';
    $hold  = $crash ? 0 : (int) ($options[1] ?? 0);
    if (!$crash && isset($options[0])) {
        time_sleep_until((float) $options[0]);
    }
    if ($crash || $hold > 0) {
        $connection->beginTransaction();
    }

    try {
        $answer = ['result' => $call()];
    } catch (ChatImportException $refused) {
        $answer = ['result' => $refused->reason];
    }
    if ($crash) {
        // A killed worker: the connection goes with the transaction open.
        exit(3); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test process that has to die like a killed worker)
    }
    if ($hold > 0) {
        usleep($hold * 1000);
        $connection->commit();
    }
    echo json_encode($answer, \JSON_THROW_ON_ERROR);
};

if ($command === 'setup') {
    $tool = new SchemaTool($em);
    $tool->dropDatabase();
    $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    foreach (['Ana', 'Bob'] as $name) {
        $em->persist(new TestUser($name, strtolower($name) . '@example.test'));
    }
    $em->flush();
    $manager = $services->get(ChatChannelManager::class);
    assert($manager instanceof ChatChannelManager);
    $ana     = $user('ana@example.test');
    $channel = $manager->create($ana, new ChatChannelDraft('ops', null, ChatChannelVisibility::Private, null, [$user('bob@example.test')->getChatPublicId() => ChatChannelRole::Admin], []), ChatChannelOrigin::Web)[0];
    $chat    = $services->get(ChatService::class);
    assert($chat instanceof ChatService);
    $root = $chat->send($ana, $channel->getConversation(), 'n0');
    $chat->post($ana, [new ChatDraft($channel->getConversation(), 'n0 reply', $root)]);
    for ($i = 1; $i < (int) ($argv[2] ?? 5); ++$i) {
        $chat->send($ana, $channel->getConversation(), 'n' . $i);
    }
    $ids = array_map(intval(...), $connection->fetchFirstColumn('SELECT id FROM nowo_chat_message WHERE conversation_id = ? ORDER BY id', [$channel->getConversation()->getId()]));
    echo json_encode(['channel' => $channel->getUuid(), 'ids' => $ids], \JSON_THROW_ON_ERROR);

    return;
}
if ($command === 'begin') {
    $runUuid = $import->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', 'job-' . bin2hex(random_bytes(4)), $user('ana@example.test')))->uuid;
    $mode    = ChatImportNativeMode::from($argv[3] ?? 'merge');
    $import->upsertChannel($runUuid, new ChatImportChannel(KEY, 'ops', targetChannelUuid: $argv[2] ?? '', nativeMode: $mode));
    echo json_encode(['run' => $runUuid], \JSON_THROW_ON_ERROR);

    return;
}
if ($command === 'chunk') {
    [, , $runUuid, $first, $count] = $argv;
    $messages                      = [];
    for ($i = (int) $first; $i < (int) $first + (int) $count; ++$i) {
        // Imported history: years before the natives.
        $messages[] = new ChatImportMessage('i' . $i, ChatImportAuthor::guest('g1', 'Guest'), 'imported ' . $i, (new DateTimeImmutable('2020-01-01 10:00:00'))->modify('+' . $i . ' minutes'));
    }
    $run(static fn (): array => ['imported' => ($chunk = $import->importMessages($runUuid, KEY, $messages))->imported, 'duplicates' => $chunk->duplicates], array_slice($argv, 5));

    return;
}
if (in_array($command, ['seal', 'advance', 'discard'], true)) {
    $runUuid = $argv[2] ?? '';
    $run(static fn (): array => $view(match ($command) {
        'seal'    => $import->sealChannel($runUuid, KEY),
        'advance' => $import->advanceChannel($runUuid, KEY),
        default   => (static function () use ($import, $runUuid): ChatImportChannelView {
            $import->discardChannel($runUuid, KEY);

            return $import->status($runUuid)->channels[0];
        })(),
    }), array_slice($argv, 3));

    return;
}
if ($command === 'post') {
    [, , $email, $uuid, $start] = $argv;
    $channel                    = $em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $uuid]);
    assert($channel instanceof ChatChannel);
    $chat = $services->get(ChatService::class);
    assert($chat instanceof ChatService);
    $person = $user($email);
    time_sleep_until((float) $start);
    $began   = microtime(true);
    $message = $chat->send($person, $channel->getConversation(), 'posted during the run');
    echo json_encode(['result' => 'post', 'ms' => (int) ((microtime(true) - $began) * 1000), 'id' => $message->getId()], \JSON_THROW_ON_ERROR);

    return;
}
if ($command === 'check') {
    $row = $connection->fetchAssociative('SELECT ch.id, ch.import_state, c.id AS conversation, c.last_sort_key FROM nowo_chat_channel ch JOIN nowo_chat_conversation c ON c.id = ch.conversation_id WHERE ch.uuid = ?', [$argv[2] ?? '']);
    assert(is_array($row));
    $timeline = $connection->fetchAllAssociative('SELECT id, body, history, sort_key, thread_root_id, thread_reply_count FROM nowo_chat_message WHERE conversation_id = ? ORDER BY sort_key, id', [$row['conversation']]);
    echo json_encode([
        'importing'   => $row['import_state'] === 'importing',
        'lastSortKey' => (int) $row['last_sort_key'],
        'timeline'    => array_map(static fn (array $message): array => [(int) $message['id'], (string) $message['body'], (bool) $message['history'], (int) $message['sort_key'], $message['thread_root_id'] === null ? null : (int) $message['thread_root_id'], (int) $message['thread_reply_count']], $timeline),
        'shadows'     => (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_channel WHERE shadow_of_id = ?', [$row['id']]),
        'messages'    => (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'),
        'refs'        => (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_import_ref'),
    ], \JSON_THROW_ON_ERROR);

    return;
}

throw new RuntimeException('Unknown command ' . $command);
