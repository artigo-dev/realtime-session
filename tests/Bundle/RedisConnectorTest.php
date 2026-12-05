<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Bundle;

use Artigo\Session\Bundle\Redis\RedisConnector;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The DSNs of the bundle's configuration.
 */
final class RedisConnectorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function dsns(): iterable
    {
        yield 'a host' => ['redis://cache', ['hosts' => [['cache', 6379]], 'user' => null, 'password' => null, 'database' => 0, 'cluster' => false, 'timeout' => 2.0, 'read_timeout' => null]];
        yield 'a port and a database' => ['redis://127.0.0.1:6391/3', ['hosts' => [['127.0.0.1', 6391]], 'database' => 3]];
        yield 'a password alone' => ['redis://s%40cret@cache', ['user' => null, 'password' => 's@cret']];
        yield 'a password with an empty user' => ['redis://:s3cret@cache', ['user' => null, 'password' => 's3cret']];
        yield 'a user and a password' => ['redis://app:p%3Ass@cache:6390', ['user' => 'app', 'password' => 'p:ss', 'hosts' => [['cache', 6390]]]];
        yield 'a user with an empty password' => ['redis://app:@cache', ['user' => 'app', 'password' => '']];
        yield 'the default user and a password' => ['redis://default:s3cret@cache', ['user' => null, 'password' => 's3cret']];
        yield 'the default user without a password' => ['redis://default:@cache', ['user' => null, 'password' => null]];
        yield 'an empty password alone' => ['redis://@cache', ['user' => null, 'password' => null]];
        yield 'an IPv6 address' => ['redis://[::1]:6390', ['hosts' => [['::1', 6390]]]];
        yield 'timeouts' => ['redis://cache?timeout=0.5&read_timeout=3', ['timeout' => 0.5, 'read_timeout' => 3.0]];
        yield 'the seeds of a cluster' => ['redis://a:7100,b:7101,[::1]:7102?cluster=1', ['hosts' => [['a', 7100], ['b', 7101], ['::1', 7102]], 'cluster' => true]];
        yield 'no cluster' => ['redis://cache?cluster=0', ['cluster' => false]];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('dsns')]
    public function testADsnIsRead(string $dsn, array $expected): void
    {
        $parts = RedisConnector::parse($dsn);

        foreach ($expected as $key => $value) {
            self::assertSame($value, $parts[$key], $key);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'another scheme' => ['rediss://cache', 'A Redis DSN must look like'];
        yield 'no host' => ['redis://', 'A Redis DSN must look like'];
        yield 'an unknown option' => ['redis://cache?persistent=1', 'takes the options cluster, timeout and read_timeout, "persistent" given'];
        yield 'two servers without cluster' => ['redis://a,b', 'names one server, or the seeds of a cluster'];
        yield 'a database of a cluster' => ['redis://a,b/2?cluster=1', 'only database 0'];
        yield 'a timeout that is no number' => ['redis://cache?timeout=soon', 'The "timeout" option of a Redis DSN is a number of seconds.'];
        yield 'a negative read timeout' => ['redis://cache?read_timeout=-1', 'The "read_timeout" option of a Redis DSN is a number of seconds.'];
        yield 'a cluster option of yes' => ['redis://a,b?cluster=yes', 'The "cluster" option of a Redis DSN is 0 or 1.'];
        yield 'a cluster option of true' => ['redis://a,b?cluster=true', 'The "cluster" option of a Redis DSN is 0 or 1.'];
        yield 'a cluster option of no' => ['redis://cache?cluster=no', 'The "cluster" option of a Redis DSN is 0 or 1.'];
        yield 'an empty cluster option' => ['redis://cache?cluster=', 'The "cluster" option of a Redis DSN is 0 or 1.'];
        yield 'a cluster option given twice as a list' => ['redis://a,b?cluster[]=1', 'The "cluster" option of a Redis DSN is 0 or 1.'];
    }

    #[DataProvider('refused')]
    public function testADsnOfAnotherShapeIsRefused(string $dsn, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        RedisConnector::parse($dsn);
    }

    public function testItConnectsToTheServer(): void
    {
        Connection::open();

        $redis = RedisConnector::connect(Connection::dsn());

        self::assertInstanceOf(\Redis::class, $redis);
        self::assertTrue($redis->ping());
        self::assertInstanceOf(\Redis::class, RedisConnector::connectSubscriber(Connection::dsn()));
    }

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function serverTimeouts(): iterable
    {
        yield 'neither given' => ['', 2.0, 2.0];
        yield 'the connect timeout given' => ['?timeout=0.5', 0.5, 0.5];
        yield 'both given' => ['?timeout=0.5&read_timeout=3', 0.5, 3.0];
    }

    /**
     * A server that stops answering fails a call after the read timeout, not
     * after PHP's default_socket_timeout.
     */
    #[DataProvider('serverTimeouts')]
    public function testTheReadTimeoutOfAServerDefaultsToTheConnectTimeout(string $query, float $connect, float $read): void
    {
        Connection::open();

        $redis = RedisConnector::connect(Connection::dsn().$query);

        self::assertInstanceOf(\Redis::class, $redis);
        self::assertEqualsWithDelta($connect, $redis->getTimeout(), 1e-9);
        self::assertEqualsWithDelta($read, $redis->getReadTimeout(), 1e-9);
    }

    /**
     * @return iterable<string, array{string, float, float, float}>
     */
    public static function boundedTimeouts(): iterable
    {
        yield 'the DSN\'s, longer than the time left' => ['?timeout=5&read_timeout=7', 0.25, 0.25, 0.25];
        yield 'the DSN\'s, shorter' => ['?timeout=0.1&read_timeout=0.2', 0.25, 0.1, 0.2];
        yield 'no read timeout in the DSN, which phpredis takes for its default' => ['', 0.25, 0.25, 0.25];
        yield 'no time left' => ['?read_timeout=0', 0.0, 0.001, 0.001];
    }

    /**
     * A waiter's connection takes no longer to open or to read than its wait
     * has left.
     */
    #[DataProvider('boundedTimeouts')]
    public function testASubscribersTimeoutsAreBoundedByTheTimeLeft(string $query, float $left, float $connect, float $read): void
    {
        Connection::open();

        $redis = RedisConnector::connectSubscriber(Connection::dsn().$query, $left);

        self::assertEqualsWithDelta($connect, $redis->getTimeout(), 1e-9);
        self::assertEqualsWithDelta($read, $redis->getReadTimeout(), 1e-9);
    }

    /**
     * The factory opens a new connection on each call, given the time left;
     * a DSN that names no reachable server fails the call, not the factory.
     */
    public function testTheSubscriberFactoryOpensANewConnectionOnEachCall(): void
    {
        Connection::open();
        $factory = RedisConnector::subscriberFactory(Connection::dsn());

        $first = $factory(1.5);
        $second = $factory(1.5);

        self::assertNotSame($first->client('id'), $second->client('id'));
        self::assertEqualsWithDelta(1.5, $first->getReadTimeout(), 1e-9);

        $unreachable = RedisConnector::subscriberFactory('redis://127.0.0.1:9?timeout=0.2');
        $this->expectException(StoreException::class);
        $unreachable(1.0);
    }

    /**
     * "app:@" is the user app with an empty password, as Symfony reads it,
     * not the default user.
     */
    public function testAUserWithAnEmptyPasswordIsTheUserTheConnectionIsFor(): void
    {
        $admin = Connection::openAdmin();
        $server = parse_url((string) getenv('REDIS_ADMIN_DSN'));
        self::assertIsArray($server);
        $address = ($server['host'] ?? '').':'.($server['port'] ?? 6379);
        $user = 'connector-'.bin2hex(random_bytes(4));
        self::assertTrue($admin->rawCommand('ACL', 'SETUSER', $user, 'reset', 'on', 'nopass', '+@all', '~*', '&*'));

        try {
            $redis = RedisConnector::connect('redis://'.$user.':@'.$address);
            self::assertSame($user, $redis->rawCommand('ACL', 'WHOAMI'));
            $subscriber = RedisConnector::connectSubscriber('redis://'.$user.':@'.$address);
            self::assertSame($user, $subscriber->rawCommand('ACL', 'WHOAMI'));

            // a user that takes a password is refused, not let in as another
            self::assertTrue($admin->rawCommand('ACL', 'SETUSER', $user, 'resetpass', '>s3cret'));
            $this->expectException(StoreException::class);
            RedisConnector::connect('redis://'.$user.':@'.$address);
        } finally {
            $admin->rawCommand('ACL', 'DELUSER', $user);
            // the refused sign-in is an entry of the ACL log, which some
            // phpredis builds for Windows cannot read in a later test
            $admin->rawCommand('ACL', 'LOG', 'RESET');
        }
    }

    /**
     * @return iterable<string, array{\Closure(): mixed}>
     */
    public static function failedConnections(): iterable
    {
        $dsn = 'redis://app:do-not-show@127.0.0.1:9?timeout=0.2';

        yield 'connect' => [static fn (): mixed => RedisConnector::connect($dsn)];
        yield 'connectSubscriber' => [static fn (): mixed => RedisConnector::connectSubscriber($dsn, 0.2)];
        yield 'subscriberFactory' => [static fn (): mixed => RedisConnector::subscriberFactory($dsn)(0.2)];
        yield 'a cluster' => [static fn (): mixed => RedisConnector::connect('redis://app:do-not-show@127.0.0.1:9,127.0.0.1:10?cluster=1&timeout=0.2')];
        yield 'parse' => [static fn (): mixed => RedisConnector::parse('redis://app:do-not-show@cache?cluster=maybe')];
    }

    /**
     * A trace keeps the arguments of each call where the configuration asks
     * for them: the DSN and the credentials are left out.
     *
     * @param \Closure(): mixed $open
     */
    #[DataProvider('failedConnections')]
    public function testNoTraceCarriesTheDsnOrThePassword(\Closure $open): void
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        try {
            $open();
            self::fail('The connection was opened.');
        } catch (StoreException|\InvalidArgumentException $e) {
            $connectorFrames = 0;

            for ($failure = $e; null !== $failure; $failure = $failure->getPrevious()) {
                self::assertStringNotContainsString('do-not-show', $failure->getMessage());

                foreach ($failure->getTrace() as $frame) {
                    if (!\in_array($frame['class'] ?? null, [RedisConnector::class, \Redis::class, \RedisCluster::class], true)) {
                        continue;
                    }

                    $connectorFrames += RedisConnector::class === $frame['class'] ? 1 : 0;
                    $arguments = $frame['args'] ?? null;
                    self::assertIsArray($arguments, 'the trace keeps the arguments');
                    self::assertStringNotContainsString('do-not-show', print_r($arguments, true), $frame['function']);
                }
            }

            self::assertGreaterThan(0, $connectorFrames);
        } finally {
            ini_set('zend.exception_ignore_args', false === $ignoreArgs ? '1' : $ignoreArgs);
        }
    }

    public function testAServerThatDoesNotAnswerIsNamedWithoutThePassword(): void
    {
        try {
            // a port nothing listens on: the discard port
            RedisConnector::connect('redis://user:do-not-show@127.0.0.1:9?timeout=0.2');
            self::fail('The connection was opened.');
        } catch (StoreException $e) {
            self::assertStringContainsString('"127.0.0.1:9"', $e->getMessage());
            self::assertStringNotContainsString('do-not-show', $e->getMessage());
        }
    }
}
