<?php

declare(strict_types=1);

/*
 * One process of ChatChannelTrashProcessRaceTest (2.40, spec 025), on the real database of CHAT_KIT_RACE_DATABASE_URL.
 * That has to be a throwaway database: `setup` drops everything in it. A database whose name has no `test`, `race` or
 * `throwaway` part is refused.
 *
 *     channel_trash.php setup                                     prints the channel's uuid
 *     channel_trash.php count <table>
 *     channel_trash.php delete <email> <channel uuid> <start timestamp> [hold ms]
 *     channel_trash.php send <email> <channel uuid> <start timestamp> [hold ms]
 *
 * `delete` puts the channel in the trash and prints the message count of its `deleted` event; `send` writes a message.
 * With a hold, the call runs inside an outer transaction kept open that long, so its locks stay taken.
 */

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$database = ltrim((string) parse_url((string) TestKernel::databaseUrl(), \PHP_URL_PATH), '/');
if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
    throw new RuntimeException(sprintf('Refusing to use database "%s": setup drops everything in it.', $database));
}

$kernel = new TestKernel(['profiles' => ['default' => [
    'channels' => ['enabled' => true, 'key_prefix' => 'chatkit:', 'policy' => TestChannelPolicy::class, 'group_source' => TestGroupSource::class],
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
    $channel = $manager->create($user('ana@example.test'), new ChatChannelDraft('ops', null, ChatChannelVisibility::Public, null, [$bob->getChatPublicId() => ChatChannelRole::Member], []), ChatChannelOrigin::Web)[0];
    echo $channel->getUuid();

    return;
}
if ($command === 'count') {
    echo (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . ($argv[2] ?? 'nowo_chat_message'));

    return;
}

[, , $email, $uuid, $start] = $argv;
$hold                       = (int) ($argv[6] ?? 0);
$person                     = $user($email);
$channel                    = $em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $uuid]);
assert($channel instanceof ChatChannel);
$conversation = $channel->getConversation();
$answer       = ['result' => '', 'messages' => null];
$dispatcher   = $services->get(EventDispatcherInterface::class);
assert($dispatcher instanceof EventDispatcherInterface);
$dispatcher->addListener(ChatChannelChangedEvent::class, static function (ChatChannelChangedEvent $event) use (&$answer): void {
    $answer['messages'] = $event->details['messages'] ?? null;
});
time_sleep_until((float) $start);
if ($hold > 0) {
    $connection->beginTransaction();
}

try {
    if ($command === 'delete') {
        $trash = $services->get(ChatChannelTrash::class);
        assert($trash instanceof ChatChannelTrash);
        $trash->delete($person, $channel, 'ops', ChatChannelOrigin::Web);
        $answer['result'] = 'deleted';
    } else {
        $chat = $services->get(ChatService::class);
        assert($chat instanceof ChatService);
        $chat->send($person, $conversation, 'just in time');
        $answer['result'] = 'sent';
    }
} catch (ChatChannelActionException $refused) {
    $answer['result'] = $refused->error;
} catch (ChatNotFoundException) {
    $answer['result'] = 'not_found';
} catch (Throwable $thrown) {
    $answer['result'] = $thrown::class . ': ' . $thrown->getMessage();
}
if ($hold > 0) {
    usleep($hold * 1000);
    $connection->isTransactionActive() ? $connection->commit() : null;
}
echo json_encode($answer, \JSON_THROW_ON_ERROR);
