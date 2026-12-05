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
    /**
     * Counts to ARGV[1].
     */
    private const BUSY_SCRIPT = 'local x = 0 for i = 1, tonumber(ARGV[1]) do x = x + 1 end return x';

    protected \Redis $redis;

    protected string $prefix;

    /**
     * @var list<Process>
     */
    private array $processes = [];

    /**
     * The connections keepBusy() opened, closed after the test.
     *
     * @var list<resource>
     */
    private array $busySockets = [];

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

        foreach ($this->busySockets as $socket) {
            fclose($socket);
        }

        $this->busySockets = [];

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
     * Keeps the server of REDIS_DSN busy with a script for $ms, and returns
     * while the script runs: a command sent meanwhile is run after it, and
     * its answer comes that late. The script's own answer is never read.
     */
    protected function keepBusy(int $ms): void
    {
        $loops = (int) ($ms / 1000 * $this->loopsPerSecond());
        $parts = parse_url(Connection::dsn());
        self::assertIsArray($parts);
        $socket = stream_socket_client(\sprintf('tcp://%s:%d', $parts['host'] ?? '127.0.0.1', $parts['port'] ?? 6379), $code, $message, 2.0);
        self::assertIsResource($socket, (string) $message);
        $commands = [];

        if (isset($parts['pass'])) {
            $commands[] = isset($parts['user']) ? ['AUTH', $parts['user'], $parts['pass']] : ['AUTH', $parts['pass']];
        }

        // a script reads one time from TIME throughout, so it counts instead
        $commands[] = ['EVAL', self::BUSY_SCRIPT, '0', (string) $loops];
        $resp = '';

        foreach ($commands as $command) {
            $resp .= '*'.\count($command)."\r\n";

            foreach ($command as $part) {
                $resp .= '$'.\strlen($part)."\r\n".$part."\r\n";
            }
        }

        self::assertSame(\strlen($resp), fwrite($socket, $resp));
        $this->busySockets[] = $socket;
        // the script is running before the caller's command is sent
        usleep(20_000);
    }

    /**
     * How many loops of BUSY_SCRIPT the server runs in a second, measured
     * by short runs at each call: the speed changes with the load on the
     * machine, and a busy time from a speed measured earlier may be far off.
     */
    private function loopsPerSecond(): float
    {
        $count = 2_000_000;
        $fastest = \INF;

        // the faster of two: a run the machine held up reads as too slow
        for ($run = 0; $run < 2; ++$run) {
            $fastest = min($fastest, self::timed(fn () => $this->redis->eval(self::BUSY_SCRIPT, [(string) $count])));
        }

        return $count / max($fastest, 0.001);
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
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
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
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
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
        $startedAt = microtime(true);
        $call();

        return microtime(true) - $startedAt;
    }
}
