<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Store;

/**
 * What a connection needs after a command failed.
 *
 * @internal
 */
final class ConnectionGuard
{
    /**
     * Closes the connection after a failure that may have left an answer on
     * it, a read that timed out say, so a late answer is never read as the
     * next command's. A failure the server answered with an error leaves
     * nothing behind, and nothing but a Redis failure is looked at. True
     * when the failure left no answer: the server may still have run the
     * command.
     */
    public static function closeIfUnanswered(\Redis|\RedisCluster $redis, \Throwable $failure): bool
    {
        if (!$failure instanceof \RedisException && !$failure instanceof \RedisClusterException) {
            return false;
        }

        if ($failure->getMessage() === $redis->getLastError()) {
            return false;
        }

        try {
            if (!$redis instanceof \Redis || $redis->isConnected()) {
                $redis->close();
            }
        } catch (\Throwable) {
            // nothing left to close
        }

        return true;
    }
}
