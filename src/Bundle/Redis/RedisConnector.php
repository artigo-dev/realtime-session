<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Bundle\Redis;

use Artigo\Session\Store\StoreException;

/**
 * Opens the connections a DSN of the bundle names:
 *
 *     redis://[[user:]password@]host[:port][/database][?timeout=2&read_timeout=2]
 *     redis://[[user:]password@]host:port,host:port[,...]?cluster=1[&timeout=2&read_timeout=2]
 *
 * The second form lists seeds of a cluster. The timeouts are in seconds:
 * timeout bounds the connect and defaults to 2, read_timeout bounds each
 * reply and defaults to timeout, so a server that stops answering fails a
 * call rather than holding the request. A user name or password with a
 * reserved character in it is percent-encoded; an IPv6 address is written in
 * brackets. Anything else, TLS among it, takes a client service of the
 * application's own.
 *
 * A user named in the DSN is kept with an empty password, as Symfony's own
 * Redis DSNs keep it: "app:@" authenticates as app with an empty password,
 * which a server refuses unless app takes none. The user "default", or none,
 * authenticates with the password alone, and without a password not at all.
 *
 * No message here quotes the DSN, and the DSN and the credentials are
 * sensitive parameters, so no password reaches a log or a stack trace.
 */
final class RedisConnector
{
    private const SHAPE = 'redis://[[user:]password@]host[:port][,host[:port]...][/database][?cluster=1&timeout=&read_timeout=]';

    /**
     * A connection to the server, or a cluster client on the seeds.
     *
     * @throws \InvalidArgumentException for a DSN of another shape
     * @throws StoreException            when the server does not answer or refuses the credentials
     */
    public static function connect(#[\SensitiveParameter] string $dsn): \Redis|\RedisCluster
    {
        $parts = self::parse($dsn);

        if (!$parts['cluster']) {
            return self::server($parts, $parts['hosts'][0]);
        }

        $seeds = array_map(static fn (array $host): string => (str_contains($host[0], ':') ? '['.$host[0].']' : $host[0]).':'.$host[1], $parts['hosts']);
        $credentials = null === $parts['password'] ? null : (null === $parts['user'] ? $parts['password'] : [$parts['user'], $parts['password']]);

        try {
            return new \RedisCluster(null, $seeds, $parts['timeout'], $parts['read_timeout'] ?? $parts['timeout'], false, $credentials);
        } catch (\RedisClusterException $e) {
            throw new StoreException(\sprintf('The Redis cluster at "%s" could not be reached: %s', implode(',', $seeds), $e->getMessage()), 0, $e);
        }
    }

    /**
     * A connection of its own to the first server the DSN names, for a
     * waiter to listen on: Pub/Sub messages reach every node of a cluster.
     * Given $timeout, in seconds, neither the connect nor a read takes
     * longer, whatever the DSN says.
     *
     * @throws \InvalidArgumentException for a DSN of another shape
     * @throws StoreException            when the server does not answer or refuses the credentials
     */
    public static function connectSubscriber(#[\SensitiveParameter] string $dsn, ?float $timeout = null): \Redis
    {
        $parts = self::parse($dsn);

        if (null !== $timeout) {
            // phpredis takes 0 for the stream's default, which may be longer
            $timeout = max(0.001, $timeout);
            $parts['timeout'] = $parts['timeout'] > 0 ? min($parts['timeout'], $timeout) : $timeout;
            $parts['read_timeout'] = null !== $parts['read_timeout'] && $parts['read_timeout'] > 0 ? min($parts['read_timeout'], $timeout) : $timeout;
        }

        return self::server($parts, $parts['hosts'][0]);
    }

    /**
     * The factory of the store's second connections: each call opens a new
     * one with connectSubscriber(), for one wait. The DSN is read by each
     * call, so a wrong one fails a wait, which then polls, and not the
     * store.
     *
     * @return \Closure(float): \Redis
     */
    public static function subscriberFactory(#[\SensitiveParameter] string $dsn): \Closure
    {
        return static fn (float $timeout): \Redis => self::connectSubscriber($dsn, $timeout);
    }

    /**
     * @param array{user: ?string, password: ?string, database: int, cluster: bool, timeout: float, read_timeout: ?float} $parts
     * @param array{string, int}                                                                                          $host
     */
    private static function server(#[\SensitiveParameter] array $parts, array $host): \Redis
    {
        $redis = new \Redis();

        try {
            $redis->connect($host[0], $host[1], $parts['timeout'], null, 0, $parts['read_timeout'] ?? $parts['timeout']);

            if (null !== $parts['password']) {
                $redis->auth(null === $parts['user'] ? $parts['password'] : [$parts['user'], $parts['password']]);
            }

            // a user without SELECT reaches database 0 all the same
            if (0 !== $parts['database'] && !$parts['cluster']) {
                $redis->select($parts['database']);
            }
        } catch (\RedisException $e) {
            throw new StoreException(\sprintf('The Redis server at "%s:%d" could not be reached: %s', $host[0], $host[1], $e->getMessage()), 0, $e);
        }

        return $redis;
    }

    /**
     * @return array{hosts: non-empty-list<array{string, int}>, user: ?string, password: ?string, database: int, cluster: bool, timeout: float, read_timeout: ?float}
     *
     * @throws \InvalidArgumentException for a DSN of another shape
     */
    public static function parse(#[\SensitiveParameter] string $dsn): array
    {
        // as in Symfony's DSNs, the part before "@" is the password unless a
        // colon splits it into user and password
        if (1 !== preg_match('~^redis://(?:(?:(?<user>[^:@/]*):)?(?<password>[^@/]*)@)?(?<hosts>[^/?#@]+)(?:/(?<database>\d+))?/?(?:\?(?<query>[^#]*))?$~', $dsn, $m)) {
            throw new \InvalidArgumentException(\sprintf('A Redis DSN must look like "%s".', self::SHAPE));
        }

        $hosts = [];

        foreach (explode(',', $m['hosts']) as $host) {
            if (1 !== preg_match('~^(?:\[(?<ipv6>[0-9a-fA-F:.]+)\]|(?<name>[^:\[\]]+))(?::(?<port>\d{1,5}))?$~', $host, $h)) {
                throw new \InvalidArgumentException(\sprintf('A Redis DSN must look like "%s".', self::SHAPE));
            }

            $hosts[] = ['' !== ($h['ipv6'] ?? '') ? $h['ipv6'] : ($h['name'] ?? ''), isset($h['port']) ? (int) $h['port'] : 6379];
        }

        parse_str($m['query'] ?? '', $query);
        $unknown = array_diff(array_keys($query), ['cluster', 'timeout', 'read_timeout']);

        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('A Redis DSN takes the options cluster, timeout and read_timeout, "%s" given.', implode('", "', $unknown)));
        }

        $cluster = $query['cluster'] ?? '0';

        if ('0' !== $cluster && '1' !== $cluster) {
            throw new \InvalidArgumentException('The "cluster" option of a Redis DSN is 0 or 1.');
        }

        $cluster = '1' === $cluster;
        $database = (int) ($m['database'] ?? 0);

        if ($cluster && 0 !== $database) {
            throw new \InvalidArgumentException('A Redis cluster has only database 0.');
        }

        if (!$cluster && \count($hosts) > 1) {
            throw new \InvalidArgumentException('A Redis DSN names one server, or the seeds of a cluster with "?cluster=1".');
        }

        $user = rawurldecode($m['user']);
        $password = rawurldecode($m['password']);

        if ('' === $user || 'default' === $user) {
            $user = null;
            $password = '' === $password ? null : $password;
        }

        return [
            'hosts' => $hosts,
            'user' => $user,
            'password' => $password,
            'database' => $database,
            'cluster' => $cluster,
            'timeout' => self::seconds($query, 'timeout') ?? 2.0,
            'read_timeout' => self::seconds($query, 'read_timeout'),
        ];
    }

    /**
     * @param array<mixed> $query
     */
    private static function seconds(array $query, string $name): ?float
    {
        if (!isset($query[$name])) {
            return null;
        }

        $value = $query[$name];

        if (!\is_string($value) || !is_numeric($value) || (float) $value < 0) {
            throw new \InvalidArgumentException(\sprintf('The "%s" option of a Redis DSN is a number of seconds.', $name));
        }

        return (float) $value;
    }
}
