<?php

declare(strict_types=1);

/*
 * One process of ChatChannelTrashProcessRaceTest (2.40, spec 025), on the real database of CHAT_KIT_RACE_DATABASE_URL.
 * That has to be a throwaway database: `setup` drops everything in it. A database whose name has no `test`, `race` or
 * `throwaway` part is refused.
 *
 *     channel_trash.php setup                                     prints the channel's uuid
 *     channel_trash.php count <table>
 *     channel_trash.php root <email> <channel uuid>                prints the uuid of a new message
 *     channel_trash.php delete <email> <channel uuid> <start timestamp> [hold ms]
 *     channel_trash.php send <email> <channel uuid> <start timestamp> [hold ms]
 *     channel_trash.php unroot <email> <channel uuid> <start timestamp> <hold ms> <message uuid>
 *     channel_trash.php reply <email> <channel uuid> <start timestamp> 0 <message uuid>
 *     channel_trash.php demote <email> <channel uuid> <start timestamp> <hold ms> <demoted email>
 *     channel_trash.php rename <email> <channel uuid> <start timestamp>
 *
 * `delete` puts the channel in the trash and prints the message count of its `deleted` event; `send` writes a message;
 * `unroot` deletes the message, `reply` answers in its thread; `demote` makes the person a member (locking the channel
 * and its conversation like ChatKit's writers), `rename` renames the channel. With a hold, the call runs inside an outer
 * transaction kept open that long, so its locks stay taken. Ana and Bob are admins of the public channel `ops`.
 */

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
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
    'channels'     => ['enabled' => true, 'key_prefix' => 'chatkit:', 'policy' => TestChannelPolicy::class, 'group_source' => TestGroupSource::class],
    'message_menu' => ['threads' => ['enabled' => true]],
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
    $channel = $manager->create($user('ana@example.test'), new ChatChannelDraft('ops', null, ChatChannelVisibility::Public, null, [$bob->getChatPublicId() => ChatChannelRole::Admin], []), ChatChannelOrigin::Web)[0];
    echo $channel->getUuid();

    return;
}
if ($command === 'count') {
    echo (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . ($argv[2] ?? 'nowo_chat_message'));

    return;
}

if ($command === 'root') {
    $channel = $em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $argv[3] ?? '']);
    assert($channel instanceof ChatChannel);
    $chat = $services->get(ChatService::class);
    assert($chat instanceof ChatService);
    echo $chat->send($user($argv[2] ?? ''), $channel->getConversation(), 'the root')->getUuid();

    return;
}

[, , $email, $uuid, $start] = $argv;
$hold                       = (int) ($argv[5] ?? 0);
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
    } elseif ($command === 'unroot' || $command === 'reply') {
        $root = $em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $argv[6] ?? '']);
        assert($root instanceof ChatMessage);
        if ($command === 'unroot') {
            $chat = $services->get(ChatService::class);
            assert($chat instanceof ChatService);
            $chat->delete($person, $root);
            $answer['result'] = 'deleted';
        } else {
            $threads = $services->get(ChatThreads::class);
            assert($threads instanceof ChatThreads);
            $threads->reply($person, $root, 'too late', 'reply-' . $email);
            $answer['result'] = 'replied';
        }
    } elseif ($command === 'demote') {
        $demoted = $user($argv[6] ?? '');
        $rule    = $em->getRepository(ChatChannelRule::class)->findOneBy(['channel' => $channel, 'user' => $demoted]);
        assert($rule instanceof ChatChannelRule);
        $connection->fetchOne('SELECT id FROM nowo_chat_channel WHERE id = ? FOR UPDATE', [$channel->getId()], [ParameterType::INTEGER]);
        $connection->fetchOne('SELECT id FROM nowo_chat_conversation WHERE id = ? FOR UPDATE', [$conversation->getId()], [ParameterType::INTEGER]);
        $connection->executeStatement('UPDATE nowo_chat_channel_rule SET role = ? WHERE id = ?', [ChatChannelRole::Member->value, $rule->getId()], [ParameterType::STRING, ParameterType::INTEGER]);
        $answer['result'] = 'demoted';
    } elseif ($command === 'rename') {
        // The request read the channel and its rules while the person was still an admin.
        $owned = $services->get(ChatOwnedChannels::class);
        assert($owned instanceof ChatOwnedChannels);
        $owned->isAdmin($person, $channel);
        $manager = $services->get(ChatChannelManager::class);
        assert($manager instanceof ChatChannelManager);
        $manager->update($person, $channel, 'ops-renamed', null, null, null, ChatChannelOrigin::Web);
        $answer['result'] = 'renamed';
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
} catch (InvalidArgumentException $refused) {
    $answer['result'] = $refused->getMessage();
} catch (Throwable $thrown) {
    $answer['result'] = $thrown::class . ': ' . $thrown->getMessage();
}
if ($hold > 0) {
    usleep($hold * 1000);
    $connection->isTransactionActive() ? $connection->commit() : null;
}
echo json_encode($answer, \JSON_THROW_ON_ERROR);
