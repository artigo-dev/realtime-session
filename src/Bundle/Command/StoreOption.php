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
use Artigo\Session\Store\RedisJsonSessionStore;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The store a command acts through: the configured one, or one on the
 * connection the --dsn option names.
 *
 * @internal
 */
trait StoreOption
{
    /**
     * @param \Closure(): RedisJsonSessionStore $configured
     */
    private function store(InputInterface $input, \Closure $configured): RedisJsonSessionStore
    {
        $dsn = $input->getOption('dsn');

        if (!\is_string($dsn) || '' === $dsn) {
            return $configured();
        }

        // libraries are server-wide: the store's key prefix plays no part
        return new RedisJsonSessionStore(RedisConnector::connect($dsn));
    }
}
