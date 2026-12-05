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
 * Loads the store's function library ahead of the first request, for a
 * deploy whose application user may not run FUNCTION LOAD.
 */
#[AsCommand(name: 'realtime-session:functions:load', description: 'Loads the session store\'s Redis function library where it is missing')]
final class LoadFunctionsCommand extends Command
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
        $this->addOption('dsn', null, InputOption::VALUE_REQUIRED, 'Another DSN of the same server, for a user that may load functions');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->store($input, $this->store)->loadLibrary();
        $output->writeln(\sprintf('Loaded: %s', RedisJsonSessionStore::libraryName()));

        return Command::SUCCESS;
    }
}
