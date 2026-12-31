<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The server side of the legal hold e2e spec (`make test-e2e-hold`), in the conversation of Alice and Bob.
 *
 * `prepare` stores an expired message and runs `nowo:chat:purge`: the hold keeps it, hidden. `verify` checks that the
 * hold still keeps it, and the texts the spec deleted in the browser: without that, a page that shows no trace of them
 * would prove nothing.
 */
#[AsCommand(name: 'app:demo:legal-hold', description: 'Prepare or verify the data of the legal hold e2e spec')]
final class LegalHoldDemoCommand extends Command
{
    /** The words of e2e/tests/legal-hold.spec.ts. */
    private const string EXPIRED = 'heldexpired zebrawood4711';

    private const string DELETED = 'velvetfern';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
        private readonly ChatService $chat,
        private readonly ChatMessageRepository $messages,
        private readonly ChatHeldContentInterface $held,
        #[Autowire('%env(bool:DEMO_LEGAL_HOLD)%')]
        private readonly bool $enabled,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io, Application $application, #[Argument('"prepare" or "verify"')] string $step): int
    {
        if (!$this->enabled) {
            $io->error('The legal hold is off: start the demo with DEMO_LEGAL_HOLD=1.');

            return Command::FAILURE;
        }
        $alice = $this->users->findOneBy(['username' => 'alice']) ?? throw new \LogicException('Seed the demo first.');
        $bob = $this->users->findOneBy(['username' => 'bob']) ?? throw new \LogicException('Seed the demo first.');
        $dm = $this->chat->openDirect($alice, $bob);

        if ('prepare' === $step) {
            $uuid = $this->chat->send($alice, $dm, self::EXPIRED)->getUuid();
            $this->entityManager->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE uuid = ?', ['2020-01-01 00:00:00', $uuid]);
            $this->entityManager->clear();
            if (!$this->messages->findOneByUuid($uuid) instanceof ChatMessage) {
                throw new \LogicException('The message is not in the conversation before the purge.');
            }
            if (Command::SUCCESS !== $application->find('nowo:chat:purge')->run(new ArrayInput([]), $io)) {
                return Command::FAILURE;
            }
            $this->entityManager->clear();
            if ($this->messages->findOneByUuid($uuid) instanceof ChatMessage) {
                throw new \LogicException('The purge left the expired message in the conversation.');
            }
        }

        $expired = in_array(self::EXPIRED, array_column($this->held->expiredMessages($dm->getUuid(), 500), 'text'), true);
        $deleted = $this->deletedTexts($dm);
        $io->writeln(sprintf('Kept: the expired message: %s; deleted texts: %d.', $expired ? 'yes' : 'no', $deleted));
        if (!$expired || ('verify' === $step && $deleted < 4)) {
            $io->error('The hold does not keep what the spec needs.');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * The messages the spec deleted (two on each screen size) whose text the hold keeps.
     */
    private function deletedTexts(ChatConversation $dm): int
    {
        $uuids = $this->entityManager->getConnection()->fetchFirstColumn('SELECT uuid FROM nowo_chat_message WHERE conversation_id = ? AND deleted_at IS NOT NULL', [$dm->getId()]);

        return count(array_filter($uuids, fn (mixed $uuid): bool => str_contains((string) $this->held->heldBody((string) $uuid), self::DELETED)));
    }
}
