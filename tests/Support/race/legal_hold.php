<?php

declare(strict_types=1);

/*
 * One process of ChatHoldProcessRaceTest (2.51, spec 028), on the real database of CHAT_KIT_RACE_DATABASE_URL. That has to
 * be a throwaway database: `setup` drops everything in it. A database whose name has no `test`, `race` or `throwaway` part
 * is refused.
 *
 *     legal_hold.php setup <messages of each person>        prints the conversation's uuid
 *     legal_hold.php count <email>                          prints how many live messages the person has
 *     legal_hold.php place <email> <start timestamp>        places a hold on the person
 *     legal_hold.php purge <start timestamp> [pause ms]     one run of nowo:chat:purge
 *     legal_hold.php delete <email> <start timestamp>       the person deletes their oldest message; prints its uuid
 *     legal_hold.php kept <message uuid>                    prints the kept text
 *
 * The holds are rows of the table `test_hold`, read again on every question, as a host does. `pause` is waited in the
 * first unit of the purge, between its locks and its delete.
 */

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Tester\CommandTester;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$database = ltrim((string) parse_url((string) TestKernel::databaseUrl(), \PHP_URL_PATH), '/');
if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
    throw new RuntimeException(sprintf('Refusing to use database "%s": setup drops everything in it.', $database));
}

$kernel = new TestKernel(['profiles' => ['default' => ['retention_days' => 365]]], purgeHolds: true);
$kernel->boot();
$container = $kernel->getContainer();
$em        = $container->get(TestKernel::ENTITY_MANAGER_ALIAS);
assert($em instanceof EntityManagerInterface);
$connection = $em->getConnection();
$services   = $container->get('test.service_container');
assert($services instanceof ContainerInterface);
$messaging = $services->get(ChatMessagingInterface::class);
$hold      = $services->get(TestPurgeHold::class);
assert($messaging instanceof ChatMessagingInterface && $hold instanceof TestPurgeHold);
$command = $argv[1] ?? '';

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
    echo (string) $messaging->heldBody($argv[2] ?? '');

    return;
}
if ($command === 'place') {
    $key = (string) ChatUserReferences::key($user($argv[2] ?? ''));
    time_sleep_until(max((float) ($argv[3] ?? 0), microtime(true) + 0.01));
    $connection->insert('test_hold', ['author_key' => $key]);
    echo 'placed';

    return;
}

$pause      = $command === 'purge' ? (int) ($argv[3] ?? 0) : 0;
$hold->hook = static function (string $question) use ($connection, $hold, &$pause): void {
    $hold->authors = array_values(array_map(strval(...), $connection->fetchFirstColumn('SELECT author_key FROM test_hold')));
    if ($question === 'heldAuthors' && $pause > 0) {
        usleep($pause * 1000);
        $pause = 0;
    }
};

if ($command === 'delete') {
    $person  = $user($argv[2] ?? '');
    $message = $em->getRepository(ChatMessage::class)->findOneBy(['author' => $person], ['id' => 'ASC']);
    assert($message instanceof ChatMessage);
    $uuid = $message->getUuid();
    $chat = $services->get(ChatService::class);
    assert($chat instanceof ChatService);
    time_sleep_until(max((float) ($argv[3] ?? 0), microtime(true) + 0.01));
    try {
        // The service, not the facade: the message is far past the 15 minutes the facade allows.
        $chat->delete($person, $message);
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
echo $tester->execute([]), ' ', trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
