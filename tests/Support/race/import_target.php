<?php

declare(strict_types=1);

/*
 * One process of ChatImporterTargetRaceTest (2.39, spec 024, audit ZPE-L1), on the real database of
 * CHAT_KIT_RACE_DATABASE_URL. That has to be a throwaway database: `setup` drops everything in it. A database whose name
 * has no `test`, `race` or `throwaway` part is refused.
 *
 *     import_target.php setup                                  prints the target channel's uuid
 *     import_target.php count <table>
 *     import_target.php import <email> <external key> <channel uuid> <start timestamp> [hold ms]
 *     import_target.php demote <email> <channel uuid> <start timestamp> <hold ms>
 *     import_target.php post <email> <channel uuid> <start timestamp> <hold ms>
 *
 * `import` upserts the key into the channel (with a hold, inside an outer transaction kept open that long, so its locks
 * stay taken); `demote` and `post` lock the channel and its conversation like ChatKit's writers do, then change the
 * person's role to `member` or write a message of theirs, and commit after the hold.
 */

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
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
    foreach (['Ana', 'Bob'] as $name) {
        $em->persist(new TestUser($name, strtolower($name) . '@example.test'));
    }
    $em->flush();
    $manager = $services->get(ChatChannelManager::class);
    assert($manager instanceof ChatChannelManager);
    $bob     = $user('bob@example.test');
    $channel = $manager->create($user('ana@example.test'), new ChatChannelDraft('ops', null, ChatChannelVisibility::Private, null, [$bob->getChatPublicId() => ChatChannelRole::Admin], []), ChatChannelOrigin::Web)[0];
    echo $channel->getUuid();

    return;
}
if ($command === 'count') {
    echo (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . ($argv[2] ?? 'nowo_chat_import_channel'));

    return;
}

$email   = $argv[2] ?? '';
$person  = $user($email);
$channel = null;
$uuid    = $command === 'import' ? ($argv[4] ?? '') : ($argv[3] ?? '');
$channel = $em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $uuid]);
assert($channel instanceof ChatChannel);

if ($command === 'import') {
    [, , , $key, , $start] = $argv;
    $hold                  = (int) ($argv[6] ?? 0);
    $import                = $services->get(ChatImportInterface::class);
    assert($import instanceof ChatImportInterface);
    $run = $import->begin(new ChatImportStart(TestChannelPolicy::SCOPE, 'other_chat', 'job-' . $email, $person))->uuid;
    $em->clear();
    time_sleep_until((float) $start);
    $answer = ['result' => ''];
    if ($hold > 0) {
        $connection->beginTransaction();
    }

    try {
        $answer['result'] = $import->upsertChannel($run, new ChatImportChannel($key, 'ops', targetChannelUuid: $uuid))->target;
    } catch (ChatImportException $refused) {
        $answer['result'] = $refused->reason;
    } catch (Throwable $thrown) {
        $answer['result'] = $thrown::class . ': ' . $thrown->getMessage();
    }
    if ($hold > 0) {
        usleep($hold * 1000);
        $connection->isTransactionActive() ? $connection->commit() : null;
    }
    echo json_encode($answer, \JSON_THROW_ON_ERROR);

    return;
}

[, , , , $start, $hold] = $argv;
$channelId              = (int) $channel->getId();
$conversationId         = (int) $channel->getConversation()->getId();
$rule                   = $em->getRepository(ChatChannelRule::class)->findOneBy(['channel' => $channel, 'user' => $person]);
$ruleId                 = $rule instanceof ChatChannelRule ? (int) $rule->getId() : 0;
$em->clear();
time_sleep_until((float) $start);
$connection->beginTransaction();
$connection->fetchOne('SELECT id FROM nowo_chat_channel WHERE id = ? FOR UPDATE', [$channelId], [ParameterType::INTEGER]);
$connection->fetchOne('SELECT id FROM nowo_chat_conversation WHERE id = ? FOR UPDATE', [$conversationId], [ParameterType::INTEGER]);
if ($command === 'demote') {
    $connection->executeStatement('UPDATE nowo_chat_channel_rule SET role = ? WHERE id = ?', [ChatChannelRole::Member->value, $ruleId], [ParameterType::STRING, ParameterType::INTEGER]);
} else {
    $conversation = $em->getRepository(ChatChannel::class)->find($channelId)?->getConversation();
    assert($conversation !== null);
    $em->persist(ChatMessage::buzz($conversation, $user($email)));
    $em->flush();
}
usleep((int) $hold * 1000);
$connection->commit();
echo json_encode(['result' => $command], \JSON_THROW_ON_ERROR);
