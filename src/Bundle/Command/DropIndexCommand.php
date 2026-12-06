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
 * Drops the session index, and the indexes of the same name made from other
 * fields, without their documents: the sessions stay, but under an index made
 * TEMPORARY, which deletes every key it covers when dropped. FT.INFO does not
 * show that option: with the rights docs/server.md gives on a server several
 * applications share, only the deploy user can make an index.
 */
#[AsCommand(name: 'realtime-session:index:drop', description: 'Drops the session index and those of earlier fields; the sessions stay, unless one was made TEMPORARY')]
final class DropIndexCommand extends Command
{
    use IndexOption;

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
        $index = $this->index($input, $this->index);
        $dropped = $index->drop();

        foreach ($dropped as $name) {
            $output->writeln(\sprintf('Dropped: %s', $name));
        }

        if ([] === $dropped) {
            $output->writeln(\sprintf('Missing: %s', $index->name()));
        }

        return Command::SUCCESS;
    }
}
