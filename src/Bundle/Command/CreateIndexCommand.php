<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Bundle\Command;

use Artigo\Session\Search\SessionIndex;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Makes the session index at deploy, where it is missing, made from other
 * fields or stopped before it was built; waits until the server has read
 * every key of database 0, then drops the indexes of the same name made
 * from other fields. When the server stops reading, out of memory say, or
 * the index there is then not the configured one, it fails and drops none:
 * the indexes there were go on serving, and a search of the new fields
 * throws until this command has run again.
 */
#[AsCommand(name: SessionIndex::CREATE_COMMAND, description: 'Makes the session index where it is missing or made from other fields')]
final class CreateIndexCommand extends Command
{
    use IndexOption;

    private const POLL_MS = 100;

    /**
     * @param \Closure(): SessionIndex $index the index of the bundle's configuration
     */
    public function __construct(
        private readonly \Closure $index,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addDsnOption();
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Says what it would do, and does nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $index = $this->index($input, $this->index);

        if (true === $input->getOption('dry-run')) {
            $status = $index->status();
            $output->writeln(match (true) {
                !$status->exists => \sprintf('Would create: %s', $status->name),
                [] !== $status->differences => \sprintf('Would drop and create again: %s, as %s', $status->name, implode('; ', $status->differences)),
                null !== $status->buildFailure => \sprintf('Would drop and create again: %s, as the server stopped building it (%s)', $status->name, $status->buildFailure),
                default => \sprintf('Exists: %s', $status->name),
            });

            foreach ($status->others as $other) {
                $output->writeln(\sprintf('Would drop once it is built: %s', $other));
            }

            return Command::SUCCESS;
        }

        $output->writeln(\sprintf($index->create() ? 'Created: %s' : 'Exists: %s', $index->name()));
        $shown = null;

        // the server reads every key of database 0 in the background
        while (($status = $index->status())->building) {
            $percent = (int) floor($status->indexed * 100);

            if ($percent !== $shown) {
                $output->writeln(\sprintf('Indexed: %d%%', $percent), OutputInterface::VERBOSITY_VERBOSE);
                $shown = $percent;
            }

            usleep(self::POLL_MS * 1000);
        }

        if (!$status->exists) {
            $output->writeln(\sprintf('<error>Dropped while it was being built: %s</error>', $status->name));

            return Command::FAILURE;
        }

        // the index holds part of the sessions and takes no new ones, so
        // its searches throw; the ones there were keep serving
        if (null !== $status->buildFailure) {
            $output->writeln(\sprintf('<error>The server stopped building the index after %d sessions (%s): %s</error>', $status->sessions, $status->buildFailure, $status->name));
            $output->writeln('<error>No other index was dropped. Give the server more memory if it ran out, then run this command again: it makes the index again.</error>');

            return Command::FAILURE;
        }

        // made otherwise meanwhile, by another deploy say: the indexes there
        // were may be what searches read
        if (!$status->isReady()) {
            $output->writeln(\sprintf('<error>The index there is not the configured one: %s, as %s</error>', $status->name, implode('; ', $status->differences)));
            $output->writeln('<error>No other index was dropped. Run this command again: it makes the index again.</error>');

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('Ready: %d sessions', $status->sessions));

        if ($status->failures > 0) {
            $output->writeln(\sprintf('<comment>Left out %d times: a session whose value has another type than its field (%s)</comment>', $status->failures, $status->lastFailure ?? 'no detail'));
        }

        foreach ($index->dropOthers() as $name) {
            $output->writeln(\sprintf('Dropped: %s', $name));
        }

        return Command::SUCCESS;
    }
}
