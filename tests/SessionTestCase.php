<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeMetadataBag;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionStoreInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;

/**
 * The Symfony layer on a real Redis. Every test writes under a prefix of its
 * own and deletes what it wrote, so nothing is flushed and no test sees
 * another's keys.
 */
abstract class SessionTestCase extends TestCase
{
    protected \Redis $redis;

    protected string $prefix;

    /**
     * @var list<SessionProcess>
     */
    private array $processes = [];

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

        if (isset($this->redis)) {
            Connection::sweep($this->redis, $this->prefix.':*');
        }
    }

    /**
     * A store under the test's prefix with a lifetime of 60 seconds. Two
     * stores are two holders of locks, as two requests are.
     */
    protected function store(int $lockTtlMs = 3_000): RedisJsonSessionStore
    {
        return new RedisJsonSessionStore(
            $this->redis,
            $this->prefix,
            60,
            lockTtlMs: $lockTtlMs,
            lockWaitMs: 2 * $lockTtlMs,
            subscriberFactory: static fn (): \Redis => Connection::connect(),
        );
    }

    protected function storage(?SessionStoreInterface $store = null, string $name = 'PHPSESSID', int $cookieLifetime = 0, ?LoggerInterface $logger = null): RealtimeSessionStorage
    {
        return new RealtimeSessionStorage($store ?? $this->store(), $name, new RealtimeMetadataBag('_sf2_meta', $cookieLifetime), $logger);
    }

    /**
     * A session on a storage of its own, with the given id.
     */
    protected function session(string $id = '', ?SessionStoreInterface $store = null): RealtimeSession
    {
        $storage = $this->storage($store);
        $storage->setId($id);

        return new RealtimeSession($storage);
    }

    /**
     * A session listener whose sessions are RealtimeSessions on a store of
     * the test; each session it makes gets a storage of its own.
     *
     * @param array<string, mixed> $sessionOptions
     */
    protected function listener(array $sessionOptions = [], ?SessionStorageFactoryInterface $storageFactory = null, bool $debug = false): RealtimeSessionListener
    {
        $requestStack = new RequestStack();
        $container = new ServiceContainer();
        $listener = new RealtimeSessionListener($container, $debug, $sessionOptions);
        $container->set('request_stack', $requestStack);
        $container->set('session_factory', new RealtimeSessionFactory(
            $requestStack,
            $storageFactory ?? new RealtimeSessionStorageFactory($this->store()),
            $listener->onSessionUsage(...),
        ));

        return $listener;
    }

    /**
     * A session id that has a document holding the attributes, written as a
     * request before this one would have.
     *
     * @param array<string, mixed> $attributes
     */
    protected function liveId(array $attributes = ['seed' => 'value']): string
    {
        $session = $this->session();

        foreach ($attributes as $name => $value) {
            $session->set($name, $value);
        }

        $session->save();

        return $session->getId();
    }

    /**
     * An id in the form the storage issues, never used.
     */
    protected static function unusedId(): string
    {
        return substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(48))), 0, 32);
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
     * The attributes as stored, without the store's encoding of objects.
     *
     * @return array<array-key, mixed>|null
     */
    protected function storedAttributes(string $id, string $storageKey = '_sf2_attributes'): ?array
    {
        $part = $this->document($id)[$storageKey] ?? null;

        return \is_array($part) ? $part : null;
    }

    /**
     * Every key of the id: its document, its mark and its locks.
     *
     * @return list<string>
     */
    protected function keysOf(string $id): array
    {
        $keys = [];
        $cursor = null;

        do {
            $found = $this->redis->scan($cursor, $this->documentKey($id).'*', 500);

            foreach (\is_array($found) ? $found : [] as $key) {
                $keys[] = $key;
            }
        } while ($cursor > 0);

        sort($keys);

        return $keys;
    }

    /**
     * The id the mark of an ended id names, '1' for none, null when the id is
     * not ended.
     */
    protected function mark(string $id): ?string
    {
        $mark = $this->redis->get($this->markKey($id));

        return \is_string($mark) ? $mark : null;
    }

    protected function exists(string $key): bool
    {
        return 1 === $this->redis->exists($key);
    }

    /**
     * A key a fixture raises to say where it is.
     */
    protected function signalKey(string $name, string $id): string
    {
        return $this->prefix.':'.$name.':{'.$id.'}';
    }

    /**
     * Starts a request of the same browser as a process of its own; stopped
     * at the end of the test.
     */
    protected function request(string $mode, string $id, string ...$arguments): SessionProcess
    {
        return $this->processes[] = SessionProcess::start($mode, $this->prefix, $id, ...$arguments);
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

            usleep(5_000);
        }

        return false;
    }
}
