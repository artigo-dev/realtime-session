<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\ConverterInterface;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Every test writes under a prefix of its own and deletes what it wrote, so
 * nothing is flushed and no test sees another's keys.
 *
 * The helpers that build keys follow the layout the store documents; a test
 * that reads or plants a key there checks that layout as well.
 */
abstract class StoreTestCase extends TestCase
{
    protected \Redis $redis;

    protected string $prefix;

    /**
     * @var list<Process>
     */
    private array $processes = [];

    /**
     * The connections pauseWrites() paused the server through, which end the
     * pause after the test.
     *
     * @var list<\Redis>
     */
    private array $pausing = [];

    protected function setUp(): void
    {
        $this->redis = Connection::open();
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }

        $this->processes = [];

        foreach ($this->pausing as $redis) {
            $redis->rawCommand('CLIENT', 'UNPAUSE');
            $redis->close();
        }

        $this->pausing = [];

        if (isset($this->redis)) {
            Connection::sweep($this->redis, $this->prefix.':*');
        }
    }

    /**
     * A store under the test's prefix with a lifetime of 60 seconds. Two
     * stores are two holders of locks, as two requests are.
     *
     * @param iterable<ConverterInterface> $converters
     */
    protected function store(int $lockTtlMs = 3_000, int $lockWaitMs = 6_000, bool $subscriber = true, ?\Redis $redis = null, iterable $converters = []): RedisJsonSessionStore
    {
        return new RedisJsonSessionStore(
            $redis ?? $this->redis,
            $this->prefix,
            60,
            lockTtlMs: $lockTtlMs,
            lockWaitMs: $lockWaitMs,
            subscriberFactory: $subscriber ? static fn (): \Redis => Connection::connect() : null,
            converters: $converters,
        );
    }

    protected static function id(): string
    {
        return bin2hex(random_bytes(16));
    }

    protected function documentKey(string $id): string
    {
        return $this->prefix.':{'.$id.'}';
    }

    protected function markKey(string $id): string
    {
        return $this->documentKey($id).':ended';
    }

    /**
     * @param list<string> $path
     */
    protected function lockKey(string $id, array $path): string
    {
        return $this->documentKey($id).':lock:'.json_encode($path, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * The Pub/Sub channel a release of the lock is announced on.
     *
     * @param list<string> $path
     */
    protected function channel(string $id, array $path): string
    {
        return RedisJsonSessionStore::CHANNEL_PREFIX.$this->prefix.':'.sha1($this->lockKey($id, $path));
    }

    /**
     * A key a fixture raises to say where it is.
     */
    protected function signalKey(string $name, string $id): string
    {
        return $this->prefix.':'.$name.':{'.$id.'}';
    }

    /**
     * The document as stored, null when there is none.
     *
     * @return array<array-key, mixed>|null
     */
    protected function document(string $id): ?array
    {
        $raw = $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$');

        if (!\is_string($raw)) {
            return null;
        }

        $matches = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        $document = \is_array($matches) ? ($matches[0] ?? null) : null;

        return \is_array($document) ? $document : null;
    }

    /**
     * What the document holds at the keys, null when nothing is there.
     */
    protected function stored(string $id, string ...$keys): mixed
    {
        $value = $this->document($id);

        foreach ($keys as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    protected function exists(string $key): bool
    {
        return 1 === $this->redis->exists($key);
    }

    /**
     * A document written past the store, as a JSON text.
     */
    protected function plantDocument(string $id, string $json): void
    {
        self::assertTrue($this->redis->rawCommand('JSON.SET', $this->documentKey($id), '$', $json));
    }

    protected function plantMark(string $id, string $value = RedisJsonSessionStore::NO_SUCCESSOR, int $ms = 60_000): void
    {
        self::assertTrue($this->redis->set($this->markKey($id), $value, ['PX' => $ms]));
    }

    /**
     * A lock of another holder, gone after $ms.
     *
     * @param list<string> $path
     */
    protected function plantLock(string $id, array $path, int $ms, string $token = 'foreign'): void
    {
        self::assertTrue($this->redis->set($this->lockKey($id, $path), $token, ['PX' => $ms]));
    }

    /**
     * Calls a function of the library past the store, as the store calls it,
     * for the tests that need a step of their own between two of its calls.
     *
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    protected function fcall(string $function, array $keys, array $arguments): mixed
    {
        // any call of the store loads the library when it is missing
        $this->store()->touch(self::id());

        $this->redis->clearLastError();
        $reply = $this->redis->rawCommand('FCALL', RedisJsonSessionStore::libraryName().'_'.$function, (string) \count($keys), ...$keys, ...$arguments);
        self::assertNull($this->redis->getLastError(), 'the function ran');

        return $reply;
    }

    /**
     * Has the server of REDIS_DSN hold every write it is sent for $ms, a
     * function call of the store's that writes among them: such a command
     * runs, and is answered, once the pause is over. The server keeps the
     * time, so the load on the client's machine does not move it, and the
     * pause has begun when this returns.
     */
    protected function pauseWrites(int $ms): void
    {
        $redis = Connection::connect();
        $this->pausing[] = $redis;
        self::assertTrue($redis->rawCommand('CLIENT', 'PAUSE', (string) $ms, 'WRITE'));
    }

    /**
     * A MONITOR connection to the server of REDIS_DSN.
     */
    protected function monitor(): Monitor
    {
        $parts = parse_url(Connection::dsn());
        self::assertIsArray($parts);

        return Monitor::open($parts['host'] ?? '127.0.0.1', $parts['port'] ?? 6379, $parts['user'] ?? null, $parts['pass'] ?? null);
    }

    /**
     * Starts a second client of the session; stopped at the end of the test.
     */
    protected function client(string $mode, string $id, int $lockTtlMs, string ...$arguments): Process
    {
        return $this->processes[] = Process::client($mode, $this->prefix, $id, (string) $lockTtlMs, ...$arguments);
    }

    /**
     * The same on the server of REDIS_ADMIN_DSN, which the test opened.
     */
    protected function adminClient(string $mode, string $id, int $lockTtlMs, string ...$arguments): Process
    {
        return $this->processes[] = Process::adminClient($mode, $this->prefix, $id, (string) $lockTtlMs, ...$arguments);
    }

    /**
     * Waits until the key exists; false when it did not within $seconds.
     */
    protected function waitForKey(string $key, float $seconds = 15.0): bool
    {
        // the monotonic clock: a step of the wall clock cuts no wait short
        $deadline = hrtime(true) + (int) ($seconds * 1e9);

        while (hrtime(true) < $deadline) {
            if ($this->exists($key)) {
                return true;
            }

            usleep(10_000);
        }

        return false;
    }

    /**
     * Waits until someone listens on the channel.
     */
    protected function waitForSubscriber(string $channel, float $seconds = 15.0): bool
    {
        // the monotonic clock: a step of the wall clock cuts no wait short
        $deadline = hrtime(true) + (int) ($seconds * 1e9);

        while (hrtime(true) < $deadline) {
            // [channel, number of subscribers]
            $reply = $this->redis->rawCommand('PUBSUB', 'NUMSUB', $channel);
            $subscribers = \is_array($reply) ? ($reply[1] ?? 0) : 0;

            if (\is_int($subscribers) && $subscribers > 0) {
                return true;
            }

            usleep(5_000);
        }

        return false;
    }

    /**
     * How long the call took, in seconds.
     */
    protected static function timed(\Closure $call): float
    {
        // the clock that only runs forward at its own pace: a step of the
        // wall clock within the call is no time the call took
        $startedAt = hrtime(true);
        $call();

        return (hrtime(true) - $startedAt) / 1e9;
    }
}
