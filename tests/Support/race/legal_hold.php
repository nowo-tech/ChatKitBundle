<?php

declare(strict_types=1);

/*
 * One process of ChatHoldProcessRaceTest (2.51, spec 028), on the real database of CHAT_KIT_RACE_DATABASE_URL. That has to
 * be a throwaway database: `setup` drops everything in it. A database whose name has no `test`, `race` or `throwaway` part
 * is refused.
 *
 *     legal_hold.php setup <messages of each person>        prints the conversation's uuid
 *     legal_hold.php count <email>                          prints how many live messages the person has (hidden or not)
 *     legal_hold.php place <email> <start timestamp>        places a hold on the person
 *     legal_hold.php purge <start timestamp> [pause ms]     one run of nowo:chat:purge
 *     legal_hold.php unheld <start timestamp> [option]      the same in an application without a hold service
 *     legal_hold.php delete <email> <start> [pause ms]      the person deletes their oldest message; prints its uuid
 *     legal_hold.php edit <email> <start> [pause ms]        the person edits their oldest message; prints its uuid
 *     legal_hold.php erase <email> <start timestamp>        erases the person
 *     legal_hold.php ticket <email>                         gives the person a support ticket with an old message
 *     legal_hold.php kept <message uuid>                    prints the kept text
 *     legal_hold.php left <text>                            prints the tables that still have the text
 *     legal_hold.php replaced                               a channel with a history snapshot; prints both uuids
 *     legal_hold.php restore <channel> <snapshot> <start timestamp>
 *     legal_hold.php bodies <text>                          how many messages and kept texts are exactly this text
 *
 * `start` is a timestamp. The holds are rows of the table `test_hold`, read again on every question, as a host does.
 * `pause` is waited in the first unit of the purge, between its locks and its delete, or in the unit of a delete or an
 * edit, under its locks.
 */

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestImportPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Tester\CommandTester;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$database = ltrim((string) parse_url((string) TestKernel::databaseUrl(), \PHP_URL_PATH), '/');
if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
    throw new RuntimeException(sprintf('Refusing to use database "%s": setup drops everything in it.', $database));
}

$kernel = new TestKernel(['profiles' => ['default' => [
    'retention_days' => 365,
    'channels'       => ['enabled' => true, 'key_prefix' => 'chatkit:', 'policy' => TestChannelPolicy::class, 'group_source' => TestGroupSource::class],
    'import'         => ['enabled' => true, 'policy' => TestImportPolicy::class, 'replace_policy' => TestReplacePolicy::class, 'merge_batch' => 2],
]]], purgeHolds: ($argv[1] ?? '') !== 'unheld');
$kernel->boot();
$container = $kernel->getContainer();
$em        = $container->get(TestKernel::ENTITY_MANAGER_ALIAS);
assert($em instanceof EntityManagerInterface);
$connection = $em->getConnection();
$services   = $container->get('test.service_container');
assert($services instanceof ContainerInterface);
$messaging = $services->get(ChatMessagingInterface::class);
$command   = $argv[1] ?? '';
$hold      = $command === 'unheld' ? new TestPurgeHold() : $services->get(TestPurgeHold::class);
assert($messaging instanceof ChatMessagingInterface && $hold instanceof TestPurgeHold);

$user = static function (string $email) use ($em): TestUser {
    $user = $em->getRepository(TestUser::class)->findOneBy(['email' => $email]);
    assert($user instanceof TestUser);

    return $user;
};

if ($command === 'setup') {
    $tool = new SchemaTool($em);
    $tool->dropDatabase();
    $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    $connection->executeStatement('CREATE TABLE test_hold (author_key VARCHAR(64) NOT NULL)');
    [$ana, $luis] = [new TestUser('Ana', 'ana@example.test'), new TestUser('Luis', 'luis@example.test')];
    $em->persist($ana);
    $em->persist($luis);
    $em->flush();
    $uuid         = $messaging->openDirect($ana, $luis)->uuid;
    $conversation = $em->getRepository(ChatConversation::class)->findOneBy(['uuid' => $uuid]);
    assert($conversation instanceof ChatConversation);
    [$ana, $luis] = [$user('ana@example.test'), $user('luis@example.test')];
    for ($i = 0; $i < (int) ($argv[2] ?? 1); ++$i) {
        $em->persist(new ChatMessage($conversation, $ana, 'of Ana', 'of Ana'));
        $em->persist(new ChatMessage($conversation, $luis, 'of Luis', 'of Luis'));
    }
    $em->flush();
    $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ?', ['2000-01-01 00:00:00']);
    echo $uuid;

    return;
}
if ($command === 'count') {
    echo $em->getRepository(ChatMessage::class)->count(['author' => $user($argv[2] ?? ''), 'deletedAt' => null]);

    return;
}
if ($command === 'kept') {
    echo (string) $services->get(ChatHeldContentInterface::class)->heldBody($argv[2] ?? '');

    return;
}
if ($command === 'place') {
    $key = (string) ChatUserReferences::key($user($argv[2] ?? ''));
    time_sleep_until(max((float) ($argv[3] ?? 0), microtime(true) + 0.01));
    $connection->insert('test_hold', ['author_key' => $key]);
    echo 'placed';

    return;
}

if ($command === 'ticket') {
    $chat = $services->get(ChatService::class);
    assert($chat instanceof ChatService);
    $person = $user($argv[2] ?? '');
    $chat->send($person, $chat->openSupport($person), 'of Ana in a ticket');
    $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ?', ['2000-01-01 00:00:00']);
    echo 'ready';

    return;
}
if ($command === 'left') {
    $tables = [];
    foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
        foreach ($connection->fetchAllAssociative('SELECT * FROM ' . $connection->getDatabasePlatform()->quoteSingleIdentifier($metadata->getTableName())) as $row) {
            if (str_contains((string) json_encode($row, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR), $argv[2] ?? '')) {
                $tables[$metadata->getTableName()] = true;
            }
        }
    }
    echo implode(' ', array_keys($tables));

    return;
}
if ($command === 'bodies') {
    $text = $argv[2] ?? '';
    echo count($em->getRepository(ChatMessage::class)->findBy(['body' => $text])), ' ', count($em->getRepository(ChatMessageHeld::class)->findBy(['body' => $text]));

    return;
}
if ($command === 'erase') {
    $person = $user($argv[2] ?? '');
    $data   = $services->get(ChatPersonalData::class);
    assert($data instanceof ChatPersonalData);
    time_sleep_until(max((float) ($argv[3] ?? 0), microtime(true) + 0.01));
    $data->erase($person);
    echo 'erased';

    return;
}
if ($command === 'replaced') {
    $ana      = $user('ana@example.test');
    $importer = $services->get(ChatImportInterface::class);
    $advance  = $services->get(ChatImportChannelAdvanceInterface::class);
    assert($importer instanceof ChatImportInterface && $advance instanceof ChatImportChannelAdvanceInterface);
    $text = static fn (string $body): ChatImportMessage => new ChatImportMessage('m1', ChatImportAuthor::user($ana), $body, new DateTimeImmutable('-1 day'));
    $run  = $importer->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', 'job-1', $ana))->uuid;
    $importer->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'imported', null, ChatChannelVisibility::Public, [new ChatImportMember($ana, ChatChannelRole::Admin)], allowSuffix: true));
    $importer->importMessages($run, 'other_chat:T1:C1', [$text('from the first export')]);
    $key = $importer->sealChannel($run, 'other_chat:T1:C1')->channelKey;
    $importer->finish($run);
    $channel = $em->getRepository(ChatChannel::class)->findOneBy(['conversation' => $em->getRepository(ChatConversation::class)->findOneBy(['channelKey' => $key])]);
    assert($channel instanceof ChatChannel);
    $again = $importer->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', 'job-2', $ana))->uuid;
    $importer->upsertChannel($again, new ChatImportChannel('other_chat:T1:C1', $channel->getName(), null, ChatChannelVisibility::Public, targetChannelUuid: $channel->getUuid(), nativeMode: ChatImportNativeMode::Replace));
    $advance->advanceChannel($again, 'other_chat:T1:C1');
    $importer->importMessages($again, 'other_chat:T1:C1', [$text('from the second export')]);
    echo $channel->getUuid(), ' ', $importer->sealChannel($again, 'other_chat:T1:C1')->snapshotUuid;
    $importer->finish($again);

    return;
}

$pause      = in_array($command, ['purge', 'delete', 'edit'], true) ? (int) ($argv[$command === 'purge' ? 3 : 4] ?? 0) : 0;
$hold->hook = static function (string $question) use ($connection, $hold, &$pause): void {
    $hold->authors = array_values(array_map(strval(...), $connection->fetchFirstColumn('SELECT author_key FROM test_hold')));
    if (in_array($question, ['heldAuthors', 'keepsDeletedBody'], true) && $pause > 0) {
        usleep($pause * 1000);
        $pause = 0;
    }
};

if ($command === 'restore') {
    $history = $services->get(ChatChannelHistoryInterface::class);
    assert($history instanceof ChatChannelHistoryInterface);
    $ana = $user('ana@example.test');
    time_sleep_until(max((float) ($argv[4] ?? 0), microtime(true) + 0.01));
    try {
        $history->restoreHistory($ana, $argv[2] ?? '', $argv[3] ?? '');
        echo 'restored';
    } catch (Throwable $refused) {
        echo $refused::class, ' ', $refused->getMessage();
    }

    return;
}
if ($command === 'delete' || $command === 'edit') {
    $person  = $user($argv[2] ?? '');
    $message = $em->getRepository(ChatMessage::class)->findOneBy(['author' => $person], ['id' => 'ASC']);
    assert($message instanceof ChatMessage);
    $uuid = $message->getUuid();
    $chat = $services->get(ChatService::class);
    assert($chat instanceof ChatService);
    time_sleep_until(max((float) ($argv[3] ?? 0), microtime(true) + 0.01));
    try {
        // The service, not the facade: the message is far past the 15 minutes the facade allows.
        $command === 'edit' ? $chat->edit($message, 'edited by Ana') : $chat->delete($person, $message);
        echo $uuid;
    } catch (Throwable $refused) {
        echo $refused::class;
    }

    return;
}

$purge = $services->get(ChatPurgeCommand::class);
assert($purge instanceof ChatPurgeCommand);
$tester = new CommandTester($purge);
time_sleep_until(max((float) ($argv[2] ?? 0), microtime(true) + 0.01));
echo $tester->execute($command === 'unheld' && isset($argv[3]) ? [$argv[3] => true] : []), ' ', trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
