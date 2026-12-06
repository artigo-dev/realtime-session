<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\Store\RedisJsonSessionStore;
use PHPUnit\Framework\Assert;

/**
 * The servers the suite runs against, named by environment variables:
 *
 *   REDIS_DSN          one Redis 8.10 or later node, redis://host[:port][/db];
 *                      the tests that need a server skip without it
 *   REDIS_CLUSTER_DSN  seeds of a Redis Cluster, host:port[,host:port...];
 *                      the cluster tests skip without it
 *   REDIS_ADMIN_DSN    a Redis 8.10 or later node no one else uses,
 *                      redis://host[:port], whose memory limit, users and
 *                      libraries the tests change and whose database 0
 *                      one of them flushes; those tests skip without it
 */
final class Connection
{
    /**
     * REDIS_DSN, '' when it is not set.
     */
    public static function dsn(): string
    {
        return (string) getenv('REDIS_DSN');
    }

    /**
     * A connection to REDIS_DSN; skips the calling test where it is not set,
     * none answers or RedisJSON is missing.
     */
    public static function open(): \Redis
    {
        if ('' === self::dsn()) {
            Assert::markTestSkipped('REDIS_DSN is not set: no server to run against.');
        }

        try {
            $redis = self::connect();
        } catch (\Throwable $e) {
            Assert::markTestSkipped(\sprintf('Redis is not reachable at "%s": %s', self::dsn(), $e->getMessage()));
        }

        try {
            $modules = $redis->rawCommand('MODULE', 'LIST');
        } catch (\Throwable) {
            $modules = false;
        }

        if (!\is_array($modules) || !str_contains(strtolower((string) json_encode($modules)), 'rejson')) {
            Assert::markTestSkipped(\sprintf('Redis at "%s" has no RedisJSON.', self::dsn()));
        }

        return $redis;
    }

    /**
     * A connection to REDIS_DSN, or an exception: for the bootstrap and the
     * fixtures, which run outside a test. $redis is a client to connect, of
     * a subclass say; a new \Redis without it.
     *
     * @template T of \Redis
     *
     * @param T|null $redis
     *
     * @return ($redis is null ? \Redis : T)
     */
    public static function connect(?\Redis $redis = null): \Redis
    {
        if ('' === self::dsn()) {
            throw new \InvalidArgumentException('REDIS_DSN is not set.');
        }

        $parts = parse_url(self::dsn());

        if (!\is_array($parts) || 'redis' !== ($parts['scheme'] ?? null) || !isset($parts['host'])) {
            throw new \InvalidArgumentException(\sprintf('REDIS_DSN must be redis://host[:port][/db], "%s" given.', self::dsn()));
        }

        $redis ??= new \Redis();
        $redis->connect($parts['host'], $parts['port'] ?? 6379, 2.0);

        if (isset($parts['pass'])) {
            $redis->auth(isset($parts['user']) ? [$parts['user'], $parts['pass']] : $parts['pass']);
        }

        if ('' !== $database = trim($parts['path'] ?? '', '/')) {
            $redis->select((int) $database);
        }

        return $redis;
    }

    /**
     * A cluster client on the seeds of REDIS_CLUSTER_DSN; skips the calling
     * test without them.
     */
    public static function openCluster(): \RedisCluster
    {
        $seeds = self::clusterSeeds();

        if ([] === $seeds) {
            Assert::markTestSkipped('REDIS_CLUSTER_DSN is not set.');
        }

        try {
            return self::connectCluster();
        } catch (\Throwable $e) {
            Assert::markTestSkipped(\sprintf('The cluster at "%s" is not reachable: %s', implode(',', $seeds), $e->getMessage()));
        }
    }

    /**
     * A cluster client on the seeds of REDIS_CLUSTER_DSN, or an exception:
     * for the bootstrap and the fixtures, which run outside a test.
     */
    public static function connectCluster(): \RedisCluster
    {
        $seeds = self::clusterSeeds();

        if ([] === $seeds) {
            throw new \InvalidArgumentException('REDIS_CLUSTER_DSN is not set.');
        }

        return new \RedisCluster(null, $seeds, 2.0, 2.0);
    }

    /**
     * The seeds of REDIS_CLUSTER_DSN as host:port, [] when it is not set.
     *
     * @return list<string>
     */
    public static function clusterSeeds(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', (string) getenv('REDIS_CLUSTER_DSN')))));
    }

    /**
     * Deletes the keys matching $pattern, on every master of a cluster.
     */
    public static function sweep(\Redis|\RedisCluster $redis, string $pattern): void
    {
        if ($redis instanceof \RedisCluster) {
            foreach ($redis->_masters() as $master) {
                if (!\is_array($master) && !\is_string($master)) {
                    continue;
                }

                $cursor = null;

                do {
                    $keys = $redis->scan($cursor, $master, $pattern, 500);
                    $keys = \is_array($keys) ? array_values(array_filter($keys, \is_string(...))) : [];

                    foreach ($keys as $key) {
                        $redis->del($key);
                    }
                } while ($cursor > 0);
            }

            return;
        }

        $cursor = null;

        do {
            $keys = $redis->scan($cursor, $pattern, 500);
            $keys = \is_array($keys) ? array_values(array_filter($keys, \is_string(...))) : [];

            // one key per DEL: a server in cluster mode refuses keys of two
            // slots in one command, even when it serves every slot
            foreach ($keys as $key) {
                $redis->del($key);
            }
        } while ($cursor > 0);
    }

    /**
     * Deletes a function library, the store's own without $library, on every
     * master of a cluster. The store loads its own again on its next call.
     */
    public static function dropLibrary(\Redis|\RedisCluster $redis, ?string $library = null): void
    {
        $library ??= RedisJsonSessionStore::libraryName();
        $targets = $redis instanceof \RedisCluster ? $redis->_masters() : [null];

        foreach ($targets as $target) {
            try {
                if ($redis instanceof \RedisCluster) {
                    if (\is_array($target) || \is_string($target)) {
                        $redis->rawCommand($target, 'FUNCTION', 'DELETE', $library);
                    }
                } else {
                    $redis->rawCommand('FUNCTION', 'DELETE', $library);
                }
            } catch (\Throwable) {
                // not loaded there
            }

            $redis->clearLastError();
        }
    }

    /**
     * A connection to REDIS_ADMIN_DSN, a server of its own for the tests that
     * change its configuration or act on every library it holds; skips the
     * calling test without it. Never the server of REDIS_DSN, which other
     * runs may share. $redis is a client to connect, of a subclass say; a
     * new \Redis without it.
     *
     * @template T of \Redis
     *
     * @param T|null $redis
     *
     * @return ($redis is null ? \Redis : T)
     */
    public static function openAdmin(?\Redis $redis = null): \Redis
    {
        $dsn = (string) getenv('REDIS_ADMIN_DSN');

        if ('' === $dsn) {
            Assert::markTestSkipped('REDIS_ADMIN_DSN is not set: no server of its own to change.');
        }

        $parts = parse_url($dsn);

        if (!\is_array($parts) || 'redis' !== ($parts['scheme'] ?? null) || !isset($parts['host'])) {
            throw new \InvalidArgumentException(\sprintf('REDIS_ADMIN_DSN must be redis://host[:port], "%s" given.', $dsn));
        }

        $redis ??= new \Redis();

        try {
            $redis->connect($parts['host'], $parts['port'] ?? 6379, 2.0);
        } catch (\Throwable $e) {
            Assert::markTestSkipped(\sprintf('Redis is not reachable at "%s": %s', $dsn, $e->getMessage()));
        }

        if (isset($parts['pass'])) {
            $redis->auth(isset($parts['user']) ? [$parts['user'], $parts['pass']] : $parts['pass']);
        }

        return $redis;
    }
}
