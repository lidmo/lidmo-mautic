<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Command;

use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStatRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Safety net for a lost message.status webhook: pending stats that never advanced
 * are marked stale instead of sitting pending forever.
 */
#[AsCommand(
    name: 'lidmo:whatsapp:sweep-pending',
    description: 'Marks WhatsApp message stats stuck in pending for too long as stale'
)]
final class SweepPendingCommand extends Command
{
    private const DEFAULT_HOURS = 24;

    public function __construct(
        private readonly WhatsAppMessageStatRepository $statRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Age in hours after which a pending stat is stale', (string) self::DEFAULT_HOURS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hours = (int) $input->getOption('hours');
        if ($hours < 1) {
            $output->writeln('<error>--hours must be a positive integer.</error>');

            return Command::INVALID;
        }

        $marked = $this->statRepository->markStalePending(new \DateTimeImmutable(sprintf('-%d hours', $hours)));

        $output->writeln(sprintf('Marked %d pending stat(s) older than %dh as stale.', $marked, $hours));

        return Command::SUCCESS;
    }
}
