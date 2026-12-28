<?php

declare(strict_types=1);

/*
 * One process of ChatImportedDirectRaceTest (2.47), on the real database of CHAT_KIT_RACE_DATABASE_URL. That has to be
 * a throwaway database: `setup` drops everything in it. A database whose name has no `test`, `race` or `throwaway` part
 * is refused.
 *
 *     imported_direct.php setup                                    prints the conversation's channel uuid
 *     imported_direct.php count <table>
 *     imported_direct.php discard <channel uuid> <start timestamp> [hold ms]
 *     imported_direct.php import <email> <start timestamp> [hold ms]
 *
 * `setup` imports the direct conversation `other_chat:T1:D1` of Ana and Bob (one message, sealed). `discard` discards it
 * through the host port; `import` imports the same key again in a new run (once more after a `conflict`, as a host
 * does). With a hold, the call runs inside an outer transaction kept open that long, so its locks stay taken.
 */

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Channel\ChatImportedDirectException;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestImportPolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Psr\Container\ContainerInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$database = ltrim((string) parse_url((string) TestKernel::databaseUrl(), \PHP_URL_PATH), '/');
if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
    throw new RuntimeException(sprintf('Refusing to use database "%s": setup drops everything in it.', $database));
}

$kernel = new TestKernel(['profiles' => ['default' => [
    'channels'       => ['enabled' => true, 'key_prefix' => 'chatkit:', 'policy' => TestChannelPolicy::class, 'group_source' => TestGroupSource::class],
    'import'         => ['enabled' => true, 'policy' => TestImportPolicy::class],
    'retention_days' => 3650,
]]]);
$kernel->boot();
$container = $kernel->getContainer();
$em        = $container->get(TestKernel::ENTITY_MANAGER_ALIAS);
assert($em instanceof EntityManagerInterface);
$connection = $em->getConnection();
$services   = $container->get('test.service_container');
assert($services instanceof ContainerInterface);
$import = $services->get(ChatImportInterface::class);
assert($import instanceof ChatImportInterface);
$command = $argv[1] ?? '';
$key     = 'other_chat:T1:D1';

$user = static function (string $email) use ($em): TestUser {
    $user = $em->getRepository(TestUser::class)->findOneBy(['email' => $email]);
    assert($user instanceof TestUser);

    return $user;
};
$input = static fn (TestUser ...$people): ChatImportChannel => new ChatImportChannel($key, 'mpdm-ana--bob', null, ChatChannelVisibility::Private, array_values(array_map(static fn (TestUser $person): ChatImportMember => new ChatImportMember($person), $people)), direct: true);

if ($command === 'setup') {
    $tool = new SchemaTool($em);
    $tool->dropDatabase();
    $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    foreach (['Ana', 'Bob'] as $name) {
        $em->persist(new TestUser($name, strtolower($name) . '@example.test'));
    }
    $em->flush();
    [$ana, $bob] = [$user('ana@example.test'), $user('bob@example.test')];
    $run         = $import->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', 'job-setup', $ana))->uuid;
    $view        = $import->upsertChannel($run, $input($ana, $bob));
    $import->importMessages($run, $key, [new ChatImportMessage('1.0', ChatImportAuthor::user($ana), 'a private word', new DateTimeImmutable('2024-01-01 10:00:00'))]);
    $import->sealChannel($run, $key);
    $import->finish($run);
    echo $view->channelUuid;

    return;
}
if ($command === 'count') {
    echo (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . ($argv[2] ?? 'nowo_chat_channel'));

    return;
}

$answer = ['result' => ''];
if ($command === 'discard') {
    [, , $uuid, $start] = $argv;
    $hold               = (int) ($argv[4] ?? 0);
    $host               = $services->get(ChatImportedDirectChannelsInterface::class);
    assert($host instanceof ChatImportedDirectChannelsInterface);
    time_sleep_until((float) $start);
    $hold > 0 ? $connection->beginTransaction() : null;

    try {
        $answer['result'] = $host->discard($uuid, null, 'race', 50)->state;
    } catch (ChatImportedDirectException $refused) {
        $answer['result'] = $refused->reason;
    } catch (Throwable $thrown) {
        $answer['result'] = $thrown::class . ': ' . $thrown->getMessage();
    }
} else {
    [, , $email, $start] = $argv;
    $hold                = (int) ($argv[4] ?? 0);
    $person              = $user($email);
    $run                 = $import->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', 'job-' . $email, $person))->uuid;
    $em->clear();
    time_sleep_until((float) $start);
    $hold > 0 ? $connection->beginTransaction() : null;
    for ($attempt = 1; $attempt <= 2; ++$attempt) {
        try {
            $answer['result'] = $import->upsertChannel($run, $input($user('ana@example.test'), $user('bob@example.test')))->target;

            break;
        } catch (ChatImportException $refused) {
            $answer['result'] = $refused->reason;
            if ($refused->reason !== ChatImportException::CONFLICT) {
                break;
            }
            $em->clear();
        } catch (Throwable $thrown) {
            $answer['result'] = $thrown::class . ': ' . $thrown->getMessage();

            break;
        }
    }
}
if ($hold > 0) {
    usleep($hold * 1000);
    $connection->isTransactionActive() ? $connection->commit() : null;
}
echo json_encode($answer, \JSON_THROW_ON_ERROR);
