<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Bundle\Command;

use Artigo\Session\Store\RedisJsonSessionStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes every function library of this package on the server but this
 * version's: the earlier versions of this application, and the libraries of
 * every other application on the server too. For once every application on
 * the server runs this version; a process whose library is gone loads it
 * again only if its Redis user may load functions.
 */
#[AsCommand(name: 'realtime-session:functions:prune', description: 'Deletes the session store\'s Redis function libraries of other versions, other applications\' too')]
final class PruneFunctionsCommand extends Command
{
    use StoreOption;

    /**
     * @param \Closure(): RedisJsonSessionStore $store the store of the bundle's configuration
     */
    public function __construct(
        private readonly \Closure $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dsn', null, InputOption::VALUE_REQUIRED, 'Another DSN of the same server, for a user that may delete functions');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deleted = $this->store($input, $this->store)->deleteOtherLibraries();

        foreach ($deleted as $library) {
            $output->writeln(\sprintf('Deleted: %s', $library));
        }

        $output->writeln(\sprintf('%d deleted, %s kept.', \count($deleted), RedisJsonSessionStore::libraryName()));

        return Command::SUCCESS;
    }
}
