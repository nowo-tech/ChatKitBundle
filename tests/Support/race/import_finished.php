<?php

declare(strict_types=1);

/*
 * One process of ChatImporterFinishedRunRaceTest (2.50, audit ZRW-M1), on the real database of
 * CHAT_KIT_RACE_DATABASE_URL. That has to be a throwaway database: `setup` drops everything in it. A database whose name
 * has no `test`, `race` or `throwaway` part is refused.
 *
 *     import_finished.php setup
 *     import_finished.php count <table>
 *     import_finished.php hold <run key> <external key>     begins the run, prints a line, waits for a line on stdin, then
 *                                                           upserts the key with the copy of the run it read before
 *     import_finished.php finish                            finishes every running run as the import sweep does
 *     import_finished.php import <run key> <external key>   begins the run and upserts the key
 */

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportSweeper;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestImportPolicy;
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
$services = $container->get('test.service_container');
assert($services instanceof ContainerInterface);
$command = $argv[1] ?? '';

if ($command === 'setup') {
    $tool = new SchemaTool($em);
    $tool->dropDatabase();
    $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    echo json_encode(['result' => 'setup'], \JSON_THROW_ON_ERROR);

    return;
}
if ($command === 'count') {
    echo json_encode(['result' => (string) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . ($argv[2] ?? 'nowo_chat_import_channel'))], \JSON_THROW_ON_ERROR);

    return;
}
if ($command === 'finish') {
    $policy = $services->get(TestImportPolicy::class);
    assert($policy instanceof TestImportPolicy);
    $policy->allowed = false;
    $sweeper         = $services->get(ChatImportSweeper::class);
    assert($sweeper instanceof ChatImportSweeper);
    echo json_encode(['result' => implode(',', array_column($sweeper->sweep(), 'outcome'))], \JSON_THROW_ON_ERROR);

    return;
}

$import = $services->get(ChatImportInterface::class);
assert($import instanceof ChatImportInterface);
$run  = $import->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', $argv[2] ?? '', null))->uuid;
$copy = null;
if ($command === 'hold') {
    $copy = $em->getRepository(ChatImport::class)->findOneBy(['uuid' => $run]);
    assert($copy instanceof ChatImport && !$copy->isFinished());
    echo "ready\n";
    fgets(\STDIN);
}

try {
    $result = $import->upsertChannel($run, new ChatImportChannel($argv[3] ?? '', 'general', allowSuffix: true))->target;
} catch (ChatImportException $refused) {
    $result = $refused->reason;
} catch (Throwable $thrown) {
    $result = $thrown::class . ': ' . $thrown->getMessage();
}
echo json_encode(['result' => $result], \JSON_THROW_ON_ERROR);
