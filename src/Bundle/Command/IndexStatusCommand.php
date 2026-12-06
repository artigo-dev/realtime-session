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
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Says whether the session index exists as configured: exits with 0 when it
 * does, ready or still reading the keys of database 0, MISSING when it does
 * not, DIFFERS when the index there is was made from other fields, and
 * STOPPED when the server stopped reading before it had read them all, when
 * every search throws until the index is made anew.
 */
#[AsCommand(name: 'realtime-session:index:status', description: 'Says whether the session index exists as configured')]
final class IndexStatusCommand extends Command
{
    use IndexOption;

    public const MISSING = 1;

    public const DIFFERS = 2;

    public const STOPPED = 3;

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
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $this->index($input, $this->index)->status();

        if (!$status->exists) {
            $output->writeln(\sprintf('Missing: %s', $status->name));

            foreach ($status->others as $other) {
                $output->writeln(\sprintf('Made from other fields: %s', $other));
            }

            return [] === $status->others ? self::MISSING : self::DIFFERS;
        }

        if ([] !== $status->differences) {
            $output->writeln(\sprintf('Differs: %s', $status->name));

            foreach ($status->differences as $difference) {
                $output->writeln(\sprintf('  %s', $difference));
            }

            return self::DIFFERS;
        }

        if (null !== $status->buildFailure) {
            $output->writeln(\sprintf('Stopped: %s', $status->name));
            $output->writeln(\sprintf('  the server stopped building it after %d sessions (%s); %s makes it again', $status->sessions, $status->buildFailure, SessionIndex::CREATE_COMMAND));

            return self::STOPPED;
        }

        $output->writeln($status->building
            ? \sprintf('Building, %d%% read: %s', (int) floor($status->indexed * 100), $status->name)
            : \sprintf('Ready: %s', $status->name));
        $output->writeln(\sprintf('Sessions: %d', $status->sessions));

        if ($status->failures > 0) {
            $output->writeln(\sprintf('Left out %d times: a session whose value has another type than its field (%s)', $status->failures, $status->lastFailure ?? 'no detail'));
        }

        foreach ($status->others as $other) {
            $output->writeln(\sprintf('Made from other fields, dropped by %s: %s', SessionIndex::CREATE_COMMAND, $other));
        }

        return Command::SUCCESS;
    }
}
