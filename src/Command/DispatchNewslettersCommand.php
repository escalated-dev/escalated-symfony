<?php

declare(strict_types=1);

namespace Escalated\Symfony\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Service\Newsletter\NewsletterDispatcher;
use Escalated\Symfony\Service\Newsletter\NewsletterPlanner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'escalated:newsletters:dispatch',
    description: 'Plan scheduled newsletters whose time has come and dispatch a batch of pending deliveries.',
)]
class DispatchNewslettersCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NewsletterPlanner $planner,
        private readonly NewsletterDispatcher $dispatcher,
        private readonly bool $enabled = false,
        private readonly ?ManagerRegistry $registry = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->enabled) {
            $io->info('Newsletter feature disabled — skipping.');

            return Command::SUCCESS;
        }

        // Ids, not entities: each newsletter is read once it is claimed.
        $due = $this->em->createQueryBuilder()
            ->select('n.id')
            ->from(Newsletter::class, 'n')
            ->where('n.status = :status')
            ->andWhere('n.scheduledAt <= :now')
            ->setParameter('status', 'scheduled')
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getSingleColumnResult();

        $failed = 0;
        foreach ($due as $id) {
            try {
                // Planned only by the run that claims it, and only while it is
                // still scheduled and due. Undone together when planning fails.
                $this->em->getConnection()->transactional(function () use ($io, $id): void {
                    $newsletter = $this->claim((int) $id);
                    if (null !== $newsletter) {
                        $io->writeln(sprintf('Planning newsletter #%d', $id));
                        $this->planner->plan($newsletter);
                    }
                });
            } catch (\Throwable $e) {
                // Still scheduled, so the next run tries it again.
                ++$failed;
                $io->error(sprintf('Newsletter #%d could not be planned: %s', $id, $e->getMessage()));
                $this->resetEntityManager();
            }
        }

        $io->writeln('Dispatching batch...');
        $this->dispatcher->dispatchBatch();
        if ($failed > 0) {
            return Command::FAILURE;
        }
        $io->success('Done.');

        return Command::SUCCESS;
    }

    /** Forget what the undone plan left in memory; a failed flush closes the manager. */
    private function resetEntityManager(): void
    {
        if ($this->em->isOpen()) {
            $this->em->clear();

            return;
        }
        foreach ($this->registry?->getManagers() ?? [] as $name => $manager) {
            if ($manager === $this->em) {
                $this->registry->resetManager($name);
            }
        }
    }

    private function claim(int $id): ?Newsletter
    {
        $claimed = $this->em->createQueryBuilder()
            ->update(Newsletter::class, 'n')
            ->set('n.status', ':sending')
            ->where('n.id = :id')
            ->andWhere('n.status = :scheduled')
            ->andWhere('n.scheduledAt <= :now')
            ->setParameter('sending', 'sending')
            ->setParameter('id', $id)
            ->setParameter('scheduled', 'scheduled')
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->execute();
        if (1 !== $claimed) {
            return null;
        }
        $newsletter = $this->em->find(Newsletter::class, $id);
        if (null !== $newsletter) {
            // A copy loaded before the claim still says it is scheduled.
            $this->em->refresh($newsletter);
        }

        return $newsletter;
    }
}
