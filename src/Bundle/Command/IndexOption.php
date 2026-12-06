<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Bundle\Command;

use Artigo\Session\Bundle\Redis\RedisConnector;
use Artigo\Session\Search\SessionIndex;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The index a command acts on: the configured one, through its own client
 * or through the connection the --dsn option names.
 *
 * @internal
 */
trait IndexOption
{
    private function addDsnOption(): void
    {
        $this->addOption('dsn', null, InputOption::VALUE_REQUIRED, 'Another DSN of the same server, for a user that may make and drop indexes');
    }

    /**
     * @param \Closure(): SessionIndex $configured
     */
    private function index(InputInterface $input, \Closure $configured): SessionIndex
    {
        $index = $configured();
        $dsn = $input->getOption('dsn');

        if (!\is_string($dsn) || '' === $dsn) {
            return $index;
        }

        // the configured prefix and fields, as the user the DSN names
        return $index->withClient(RedisConnector::connect($dsn));
    }
}
