<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionState;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The store on a Redis Cluster through \RedisCluster. Skipped unless
 * REDIS_CLUSTER_DSN names the cluster's seeds.
 *
 * The other store tests run through a plain \Redis, so these carry what only
 * a cluster shows: a call reaches the master of its session's slot, the
 * cluster refuses a function that reaches into another slot, and an id
 * change, an end and a lock's release work between two masters.
 */
#[Group('cluster')]
final class ClusterTest extends TestCase
{
    private const FUNCTIONS = ['append', 'arrive', 'end', 'increment', 'leave', 'lock', 'moved', 'read', 'release', 'remove', 'restore', 'set', 'shut', 'snapshot', 'take', 'touch'];

    private \RedisCluster $cluster;

    private string $prefix;

    /**
     * @var list<Process>
     */
    private array $processes = [];

    /**
     * The libraries a test loaded itself, deleted on every master after it.
     *
     * @var list<string>
     */
    private array $loaded = [];

    /**
     * The master of each slot, read once per test.
     *
     * @var array<int, string>|null
     */
    private ?array $owners = null;

    protected function setUp(): void
    {
        $this->cluster = Connection::openCluster();
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }

        $this->processes = [];

        if (!isset($this->cluster)) {
            return;
        }

        foreach ($this->loaded as $library) {
            foreach ($this->masters() as $master) {
                try {
                    $this->cluster->rawCommand($master, 'FUNCTION', 'DELETE', $library);
                } catch (\Throwable) {
                    // not loaded there
                }

                $this->cluster->clearLastError();
            }
        }

        Connection::sweep($this->cluster, $this->prefix.':*');
    }

    public function testTheLibraryIsLoadedOnEveryMaster(): void
    {
        Connection::dropLibrary($this->cluster);

        self::assertTrue($this->store()->set(self::id(), ['a'], 1));

        $masters = $this->masters();
        self::assertGreaterThan(1, \count($masters));

        foreach ($masters as $master) {
            self::assertTrue($this->hasLibrary($master), 'loaded on '.json_encode($master));
        }
    }

    public function testALibraryLostOnEveryMasterIsLoadedAgain(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        Connection::dropLibrary($this->cluster);

        self::assertSame(1, $store->get($id, ['a']));
        self::assertTrue($store->set(self::id(), ['b'], 2));
    }

    /**
     * The other masters answer "already exists" to the load, which is no
     * failure.
     */
    public function testALibraryLostOnOneMasterOnlyIsLoadedThereAgain(): void
    {
        $store = $this->store();
        $store->set(self::id(), ['a'], 1);
        $masters = $this->masters();

        foreach ($masters as $lost) {
            $this->cluster->rawCommand($lost, 'FUNCTION', 'DELETE', RedisJsonSessionStore::libraryName());

            foreach ($masters as $master) {
                self::assertSame($master !== $lost, $this->hasLibrary($master), 'deleted on '.json_encode($lost).' alone');
            }

            $id = $this->idOn($lost);
            self::assertTrue($store->set($id, ['a'], 2));
            self::assertSame(2, $store->get($id, ['a']));

            foreach ($masters as $master) {
                self::assertTrue($this->hasLibrary($master), 'loaded on '.json_encode($master));
            }
        }
    }

    /**
     * The libraries of the package's other versions are deleted on every
     * master; the test runs only where every such library is its own.
     */
    public function testDeleteOtherLibrariesDeletesThePackagesOtherVersionsOnEveryMaster(): void
    {
        $store = $this->store();
        $store->loadLibrary();
        $current = RedisJsonSessionStore::libraryName();

        foreach ($this->masters() as $master) {
            $others = array_diff($this->packageLibraries($master), [$current]);

            if ([] !== $others) {
                self::markTestSkipped(\sprintf('The cluster holds libraries of another run: %s.', implode(', ', $others)));
            }
        }

        $source = (string) file_get_contents(\dirname(__DIR__, 2).'/src/Store/Resources/functions.lua');
        $older = RedisJsonSessionStore::compileLibrary($source."-- an earlier version\n");
        $this->loaded[] = $older['name'];

        foreach ($this->masters() as $master) {
            $this->cluster->clearLastError();
            self::assertSame($older['name'], $this->cluster->rawCommand($master, 'FUNCTION', 'LOAD', $older['code']), (string) $this->cluster->getLastError());
        }

        self::assertSame([$older['name']], $store->deleteOtherLibraries());

        foreach ($this->masters() as $master) {
            self::assertSame([$current], $this->packageLibraries($master), 'on '.json_encode($master));
        }
    }

    public function testTheOperationsRunOnEveryNode(): void
    {
        $store = $this->store();
        $nodes = [];
        // one id of each master first, then random ones
        $ids = $this->idOnEveryMaster();

        while (\count($ids) < 24) {
            $ids[] = self::id();
        }

        foreach ($ids as $id) {
            $nodes[$this->nodeOf($id)] = true;

            self::assertTrue($store->set($id, ['ns', 'a'], ['x' => 1]));
            self::assertSame(['x' => 1], $store->get($id, ['ns', 'a']));
            self::assertTrue($store->has($id, ['ns']));
            self::assertSame([['x' => 1], null], $store->getMany($id, [['ns', 'a'], ['none']]));
            self::assertSame(2, $store->increment($id, ['ns', 'a', 'x']));
            self::assertTrue($store->append($id, ['list'], 'e', 2));
            self::assertSame(['e'], $store->take($id, ['list']));
            self::assertTrue($store->remove($id, ['ns', 'a']));
            self::assertSame(['ns' => []], $store->all($id));
            self::assertSame(SessionState::Empty, $store->touch($id)->state, 'only an empty map is left');
            self::assertTrue($store->set($id, ['n'], null));
            self::assertSame(SessionState::Live, $store->touch($id)->state);
            $store->end($id);
            self::assertSame(SessionState::Ended, $store->touch($id)->state);
            self::assertFalse($store->set($id, ['late'], 1));
            self::assertNull($store->take($id, ['n']));
            self::assertNull($store->increment($id, ['n']));
            self::assertFalse($store->append($id, ['l'], 1));
            self::assertFalse($store->remove($id, ['n']));
            self::assertSame([], $store->all($id));
        }

        self::assertSame(\count($this->masters()), \count($nodes), 'the ids reached every master');
    }

    /**
     * The topology is read once before the writes; no failover runs here, so
     * it names the master of each slot throughout.
     */
    public function testEveryKeyOfASessionIsOnTheMasterThatServesItsSlot(): void
    {
        $owners = $this->slotOwners(true);
        $store = $this->store();

        foreach ($this->idOnEveryMaster() as $id) {
            $newId = $this->idOnAnotherNode($id);
            $store->set($id, ['a'], 1);
            $store->copy($id, $this->idOnAnotherNode($id));
            $store->rename($id, $newId);
            $store->lock($newId, ['a', 'b']);
        }

        $store->end(self::id());
        $seen = 0;

        foreach ($this->masters() as [$host, $port]) {
            $node = $this->node($host, $port);
            $cursor = null;

            do {
                $keys = $node->scan($cursor, $this->prefix.':*', 100);

                foreach (\is_array($keys) ? $keys : [] as $key) {
                    $slot = KeySlot::of($key);
                    self::assertSame($slot, $node->rawCommand('CLUSTER', 'KEYSLOT', $key), 'the slot as the cluster computes it');
                    self::assertSame($owners[$slot] ?? null, $host.':'.$port, $key.' is on the master of its slot');
                    ++$seen;
                }
            } while ($cursor > 0);
        }

        // per id the old id's mark, the copy, the new id and its lock; then the last mark
        self::assertSame(4 * \count($this->masters()) + 1, $seen);
    }

    public function testRenameAndCopyMoveBetweenNodes(): void
    {
        $store = $this->store();
        $id = self::id();
        $newId = $this->idOnAnotherNode($id);
        $copyId = $this->idOnAnotherNode($newId);
        $store->set($id, ['a'], 1);

        self::assertTrue($store->copy($id, $copyId));
        self::assertTrue($store->rename($id, $newId));

        self::assertSame(['a' => 1], $store->all($newId));
        self::assertSame(['a' => 1], $store->all($copyId));
        self::assertSame(SessionState::Ended, $store->touch($id)->state);
        self::assertSame($newId, $this->cluster->get($this->markKey($id)));
        self::assertFalse($store->rename($id, self::id()));
    }

    public function testAnIdChangeOntoAnEndedOrTakenIdOnAnotherNodeIsRefused(): void
    {
        $store = $this->store();
        $id = self::id();
        $ended = $this->idOnAnotherNode($id);
        $taken = $this->idOnAnotherNode($id);
        $store->set($id, ['a'], 'moved');
        $store->end($ended);
        $store->set($taken, ['a'], 'there before');

        self::assertFalse($store->copy($id, $ended));
        self::assertFalse($store->copy($id, $taken));
        self::assertFalse($store->rename($id, $taken));

        self::assertSame(['a' => 'there before'], $store->all($taken));
        self::assertSame(0, $this->cluster->exists($this->documentKey($ended)));
        self::assertSame(SessionState::Ended, $store->touch($id)->state, 'the old id is ended all the same');
    }

    public function testEndFollowsTheIdChangeToTheOtherNode(): void
    {
        $store = $this->store();
        $id = self::id();
        $newId = $this->idOnAnotherNode($id);
        $store->set($id, ['a'], 1);
        $store->rename($id, $newId);

        $store->end($id);

        self::assertSame(SessionState::Ended, $store->touch($newId)->state);
        self::assertSame(0, $this->cluster->exists($this->documentKey($newId)));
    }

    /**
     * An id change between two masters that stopped after its first step is
     * undone by a touch of the old id: the new id's master is shut first,
     * then the old id's master takes the session back.
     */
    public function testAnIdChangeThatStoppedBetweenNodesIsUndone(): void
    {
        $store = $this->store();
        $id = self::id();
        $newId = $this->idOnAnotherNode($id);
        $store->set($id, ['a'], 'kept');
        $this->strand($id, $newId);

        $next = $this->store();

        self::assertSame(SessionState::Live, $next->touch($id)->state);
        self::assertSame(['a' => 'kept'], $next->all($id));
        self::assertSame(0, $this->cluster->exists($this->markKey($id)));
        self::assertSame(0, $this->cluster->exists($this->documentKey($id).':moving'));
        self::assertSame(0, $this->cluster->exists($this->documentKey($newId)));
        self::assertSame('0', $this->cluster->get($this->markKey($newId)), 'the new id is shut');
    }

    public function testEndFollowsAChainOfIdChangesAcrossNodes(): void
    {
        $store = $this->store();
        $first = self::id();
        $second = $this->idOnAnotherNode($first);
        $third = $this->idOnAnotherNode($second);
        $store->set($first, ['a'], 1);
        $late = $this->store();
        $store->rename($first, $second);
        $store->rename($second, $third);
        self::assertSame(['a' => 1], $store->all($third));

        // a logout from a request still on the first id
        $late->end($first);

        self::assertSame($second, $this->cluster->get($this->markKey($first)));
        self::assertSame($third, $this->cluster->get($this->markKey($second)));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->cluster->get($this->markKey($third)));

        foreach ([$first, $second, $third] as $id) {
            self::assertSame(0, $this->cluster->exists($this->documentKey($id)));
            self::assertSame(SessionState::Ended, $store->touch($id)->state);
        }

        self::assertFalse($store->set($third, ['b'], 2));
        self::assertFalse($store->rename($third, self::id()));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waiters(): iterable
    {
        yield 'polling' => [false];
        yield 'listening on one node' => [true];
    }

    #[DataProvider('waiters')]
    public function testALockHoldsUpAnotherHolderAcrossTheCluster(bool $listens): void
    {
        $id = self::id();
        $store = $this->store(3_000, $listens);
        $store->set($id, ['v'], 'value');
        $lockKey = $this->lockKey($id, ['v']);
        self::assertTrue($this->cluster->set($lockKey, 'foreign', ['PX' => 400]));

        $startedAt = hrtime(true) / 1e9;
        self::assertSame('value', $store->get($id, ['v']));
        $elapsed = hrtime(true) / 1e9 - $startedAt;

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.0, $elapsed);

        $store->lock($id, ['v']);
        self::assertTrue($store->set($id, ['v'], 'mine'));
        self::assertSame(0, $this->cluster->exists($lockKey), 'the write gave the lock back');
    }

    /**
     * The holder is a process of its own on the cluster; the release comes
     * long before the lock's lifetime or the waiter's own deadline would end
     * the wait.
     */
    #[DataProvider('waiters')]
    public function testAWaiterIsWokenByAnotherHoldersReleaseOnTheCluster(bool $listens): void
    {
        $id = self::id();
        $holder = $this->processes[] = Process::clusterClient('hold', $this->prefix, $id, '5000', '["v"]', '700', '"theirs"');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));
        $store = $this->store(4_000, $listens);

        $startedAt = hrtime(true) / 1e9;
        self::assertTrue($store->set($id, ['v'], 'mine'));
        $elapsed = hrtime(true) / 1e9 - $startedAt;

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.5, $elapsed, 'woken by the release');
        self::assertSame(['written' => true], $holder->result());
        self::assertSame('mine', $store->get($id, ['v']), 'the waiting write came after the holder\'s');
    }

    /**
     * A release publishes on the master of the lock's slot; a waiter that
     * listens on another master hears it all the same. The wait above ends
     * when the lock is gone even without a message, so this shows the
     * message itself crossing.
     */
    public function testAReleaseIsHeardOnAnotherMaster(): void
    {
        $id = self::id();
        $owner = $this->nodeOf($id);
        $listener = null;

        foreach ($this->masters() as [$host, $port]) {
            if ($host.':'.$port !== $owner) {
                $listener = $this->node($host, $port);

                break;
            }
        }

        self::assertNotNull($listener, 'another master to listen on');
        $holder = $this->processes[] = Process::clusterClient('hold', $this->prefix, $id, '5000', '["v"]', '700', '"theirs"');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));
        $message = null;

        $startedAt = hrtime(true) / 1e9;
        $listener->setOption(\Redis::OPT_READ_TIMEOUT, 5.0);

        try {
            $listener->subscribe([$this->channel($id, ['v'])], static function (\Redis $connection, string $channel, string $received) use (&$message): void {
                $message = $received;
                $connection->unsubscribe([$channel]);
            });
        } catch (\RedisException) {
            // no message within the read timeout
        }

        self::assertSame('1', $message, 'the release was announced on '.$owner.' and heard elsewhere');
        self::assertLessThan(3.0, hrtime(true) / 1e9 - $startedAt);
        self::assertSame(['written' => true], $holder->result());
    }

    public function testLockWaitsForALockAboveThePathAndTheLocksAreGivenBackOnEveryNode(): void
    {
        $store = $this->store();
        $ids = $this->idOnEveryMaster();

        foreach ($ids as $id) {
            self::assertTrue($this->cluster->set($this->lockKey($id, []), 'foreign', ['PX' => 300]));

            $startedAt = hrtime(true) / 1e9;
            $store->lock($id, ['a', 'b']);
            self::assertGreaterThanOrEqual(0.25, hrtime(true) / 1e9 - $startedAt, 'the session lock was waited for');

            $store->lock($id, ['c']);
            $token = $this->cluster->get($this->lockKey($id, ['a', 'b']));
            self::assertIsString($token);
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        }

        $store->release($ids[0], ['a', 'b']);
        self::assertSame(0, $this->cluster->exists($this->lockKey($ids[0], ['a', 'b'])));
        self::assertSame(1, $this->cluster->exists($this->lockKey($ids[0], ['c'])));

        $store->releaseAll();

        foreach ($ids as $id) {
            self::assertSame(0, $this->cluster->exists($this->lockKey($id, ['a', 'b'])));
            self::assertSame(0, $this->cluster->exists($this->lockKey($id, ['c'])));
        }
    }

    /**
     * What makes a function that reached past its keys fail on a cluster. A
     * key it was not given in the same slot passes; the run-time check of
     * KeySlotTest and the one below cover that.
     */
    public function testTheClusterRefusesAFunctionThatTouchesAKeyOfAnotherSlot(): void
    {
        $library = 'artigo_session_test_'.bin2hex(random_bytes(4));
        $this->loaded[] = $library;

        foreach ($this->masters() as $master) {
            $this->cluster->clearLastError();
            self::assertSame($library, $this->cluster->rawCommand($master, 'FUNCTION', 'LOAD', '#!lua name='.$library."\nredis.register_function('".$library."_exists', function(keys, args) return redis.call('EXISTS', args[1]) end)"), (string) $this->cluster->getLastError());
        }

        $id = self::id();
        $document = $this->documentKey($id);

        foreach (['another slot on the same master' => $this->idOnTheSameNodeInAnotherSlot($id), 'another master' => $this->idOnAnotherNode($id)] as $where => $other) {
            $error = $this->callForError($document, $library.'_exists', $document, $this->documentKey($other));

            self::assertMatchesRegularExpression('/non local key|do not hash to the same slot/', (string) $error, $where);
        }

        self::assertNull($this->callForError($document, $library.'_exists', $document, $document.':not-given'));
    }

    /**
     * What every master saw each function run, held against the keys its
     * call gave it, while sessions move between the masters.
     */
    public function testAtRunTimeEveryFunctionTouchesOnlyTheKeysItIsGivenOnEveryMaster(): void
    {
        $nodes = [];
        $monitors = [];

        foreach ($this->masters() as [$host, $port]) {
            $nodes[] = $this->node($host, $port);
            $monitors[] = Monitor::open($host, $port);
        }

        $store = $this->store(300);
        // one id per master, so the moves and the end cross every master
        $ids = $this->idOnEveryMaster();
        $id = $ids[0];
        $newId = $ids[1] ?? $this->idOnAnotherNode($id);
        $last = $ids[2] ?? $this->idOnAnotherNode($newId);
        $commands = [];

        try {
            $store->touch($id);
            $store->set($id, ['a', 'b'], 1);
            $store->touch($id);
            $store->increment($id, ['n']);
            $store->append($id, ['l'], 'x', 1);
            $store->append($id, ['l'], 'y', 1);
            $store->take($id, ['l']);
            $store->remove($id, ['a', 'b']);
            $store->getMany($id, [['a'], ['n']]);
            $store->has($id, ['a']);
            $store->all($id);
            // another holder's lock: found, waited for, then written past
            $this->cluster->set($this->lockKey($id, ['a']), 'foreign', ['PX' => 150]);
            $store->get($id, ['a']);
            $this->cluster->set($this->lockKey($id, ['a']), 'foreign', ['PX' => 150]);
            $store->set($id, ['a', 'c'], 2);
            $store->lock($id, ['a', 'd']);
            $store->set($id, ['a', 'd'], 3);
            $store->lock($id, ['z']);
            $store->release($id, ['z']);
            $store->copy($id, $this->idOnAnotherNode($id));
            $store->rename($id, $newId);
            $store->set($id, ['late'], 1);
            $store->rename($newId, $last);
            $this->store()->end($id);
            $store->touch($last);
            // a change between masters that stopped after its first step,
            // undone by a touch
            $stranded = $this->idOnAnotherNode($last);
            $store->set($stranded, ['a'], 1);
            $this->strand($stranded, $this->idOnAnotherNode($stranded));
            $store->touch($stranded);

            $sentinel = bin2hex(random_bytes(8));

            foreach ($nodes as $i => $node) {
                $node->rawCommand('ECHO', $sentinel);
                $commands[$i] = $monitors[$i]->until($sentinel);
            }
        } finally {
            foreach ($monitors as $monitor) {
                $monitor->close();
            }
        }

        $calls = [];
        $checked = 0;

        foreach ($nodes as $i => $node) {
            $audit = Monitor::audit($commands[$i], $node);
            self::assertSame([], $audit['outside'], 'on master '.$i);
            $checked += $audit['checked'];
            $calls += $audit['calls'];
            self::assertNotSame([], $audit['calls'], 'functions ran on master '.$i);
        }

        self::assertGreaterThan(50, $checked);
        $called = array_keys($calls);
        sort($called);
        self::assertSame(array_map(static fn (string $function): string => RedisJsonSessionStore::libraryName().'_'.$function, self::FUNCTIONS), $called, 'every function ran');
    }

    /**
     * A waiter listens on a plain connection to one node: a message published
     * on any node of a cluster reaches every node.
     */
    private function store(int $lockTtlMs = 3_000, bool $listens = false): RedisJsonSessionStore
    {
        [$host, $port] = explode(':', Connection::clusterSeeds()[0]) + [1 => '6379'];

        $onOneNode = static function () use ($host, $port): \Redis {
            $redis = new \Redis();
            $redis->connect($host, (int) $port, 2.0);

            return $redis;
        };

        return new RedisJsonSessionStore(
            $this->cluster,
            $this->prefix,
            60,
            lockTtlMs: $lockTtlMs,
            subscriberFactory: $listens ? $onOneNode : static fn (): \RedisCluster => Connection::openCluster(),
        );
    }

    /**
     * Calls a function with one key and one argument; the error it answered,
     * null when it ran.
     */
    private function callForError(string $key, string $function, string $given, string $argument): ?string
    {
        $this->cluster->clearLastError();

        try {
            $reply = $this->cluster->rawCommand($key, 'FCALL', $function, '1', $given, $argument);
        } catch (\RedisClusterException $e) {
            return $e->getMessage();
        }

        return false === $reply ? ($this->cluster->getLastError() ?? 'no reply') : null;
    }

    private static function id(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * The first step of an id change, with its mark aged past a lock's
     * lifetime: a change that stopped there.
     */
    private function strand(string $id, string $newId): void
    {
        $this->cluster->clearLastError();
        $document = $this->documentKey($id);
        $reply = $this->cluster->rawCommand($document, 'FCALL', RedisJsonSessionStore::libraryName().'_leave', '3', $document, $this->markKey($id), $document.':moving', (string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), $newId, '0', '240000');
        self::assertIsArray($reply, (string) $this->cluster->getLastError());
        self::assertSame('left', $reply[0] ?? null);
        self::assertTrue($this->cluster->pexpire($this->markKey($id), (RedisJsonSessionStore::ENDED_SECONDS - 60) * 1000));
    }

    private function documentKey(string $id): string
    {
        return $this->prefix.':{'.$id.'}';
    }

    private function markKey(string $id): string
    {
        return $this->documentKey($id).':ended';
    }

    /**
     * @param list<string> $path
     */
    private function lockKey(string $id, array $path): string
    {
        return $this->documentKey($id).':lock:'.json_encode($path, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<string> $path
     */
    private function channel(string $id, array $path): string
    {
        return RedisJsonSessionStore::CHANNEL_PREFIX.$this->prefix.':'.sha1($this->lockKey($id, $path));
    }

    private function signalKey(string $name, string $id): string
    {
        return $this->prefix.':'.$name.':{'.$id.'}';
    }

    private function waitForKey(string $key, float $seconds = 15.0): bool
    {
        $deadline = hrtime(true) / 1e9 + $seconds;

        while (hrtime(true) / 1e9 < $deadline) {
            if (1 === $this->cluster->exists($key)) {
                return true;
            }

            usleep(10_000);
        }

        return false;
    }

    private function node(string $host, int $port): \Redis
    {
        $node = new \Redis();
        $node->connect($host, $port, 2.0);

        return $node;
    }

    /**
     * @param array{string, int} $master
     */
    private function hasLibrary(array $master): bool
    {
        $listed = $this->cluster->rawCommand($master, 'FUNCTION', 'LIST', 'LIBRARYNAME', RedisJsonSessionStore::libraryName());
        self::assertIsArray($listed);

        return [] !== $listed;
    }

    /**
     * The names of the package's libraries on the master, sorted.
     *
     * @param array{string, int} $master
     *
     * @return list<string>
     */
    private function packageLibraries(array $master): array
    {
        $listed = $this->cluster->rawCommand($master, 'FUNCTION', 'LIST', 'LIBRARYNAME', RedisJsonSessionStore::LIBRARY_PREFIX.'*');
        self::assertIsArray($listed);
        $names = [];

        foreach ($listed as $entry) {
            self::assertIsArray($entry);
            $entry = array_values($entry);

            for ($i = 0; $i + 1 < \count($entry); $i += 2) {
                if ('library_name' === $entry[$i] && \is_string($entry[$i + 1]) && 1 === preg_match('/^'.RedisJsonSessionStore::LIBRARY_PREFIX.'[0-9a-f]{12}$/', $entry[$i + 1])) {
                    $names[] = $entry[$i + 1];
                }
            }
        }

        sort($names);

        return $names;
    }

    /**
     * @return list<array{string, int}>
     */
    private function masters(): array
    {
        $masters = [];

        foreach ($this->cluster->_masters() as $master) {
            if (\is_array($master) && \is_string($master[0] ?? null) && \is_int($master[1] ?? null)) {
                $masters[] = [$master[0], $master[1]];
            }
        }

        return $masters;
    }

    /**
     * The master of every slot, as "host:port", from CLUSTER SLOTS; read
     * again when $fresh.
     *
     * @return array<int, string>
     */
    private function slotOwners(bool $fresh = false): array
    {
        if (null !== $this->owners && !$fresh) {
            return $this->owners;
        }

        $ranges = $this->cluster->rawCommand($this->documentKey(self::id()), 'CLUSTER', 'SLOTS');
        self::assertIsArray($ranges);
        $owners = [];

        // each range: first slot, last slot, then its master as [host, port, ...]
        foreach ($ranges as $range) {
            if (!\is_array($range) || !\is_int($range[0] ?? null) || !\is_int($range[1] ?? null) || !\is_array($range[2] ?? null)) {
                continue;
            }

            [$host, $port] = $range[2] + [null, null];

            if (\is_string($host) && \is_int($port)) {
                for ($slot = $range[0]; $slot <= $range[1]; ++$slot) {
                    $owners[$slot] = $host.':'.$port;
                }
            }
        }

        self::assertCount(16384, $owners, 'every slot is served');

        return $this->owners = $owners;
    }

    /**
     * The node that serves the id's slot, as "host:port".
     */
    private function nodeOf(string $id): string
    {
        return $this->slotOwners()[KeySlot::of($this->documentKey($id))];
    }

    /**
     * @param array{string, int} $master
     */
    private function idOn(array $master): string
    {
        $owners = $this->slotOwners();

        for ($i = 0; $i < 500; ++$i) {
            $id = self::id();

            if ($master[0].':'.$master[1] === $owners[KeySlot::of($this->documentKey($id))]) {
                return $id;
            }
        }

        self::fail('No id of the master was found.');
    }

    /**
     * One id for each master, in the masters' order.
     *
     * @return non-empty-list<string>
     */
    private function idOnEveryMaster(): array
    {
        $ids = array_map($this->idOn(...), $this->masters());

        if ([] === $ids) {
            self::fail('The cluster names no master.');
        }

        return $ids;
    }

    private function idOnAnotherNode(string $id): string
    {
        $owners = $this->slotOwners();
        $node = $owners[KeySlot::of($this->documentKey($id))];

        for ($i = 0; $i < 500; ++$i) {
            $other = self::id();

            if ($owners[KeySlot::of($this->documentKey($other))] !== $node) {
                return $other;
            }
        }

        self::fail('No id of another node was found.');
    }

    private function idOnTheSameNodeInAnotherSlot(string $id): string
    {
        $owners = $this->slotOwners();
        $slot = KeySlot::of($this->documentKey($id));

        for ($i = 0; $i < 500; ++$i) {
            $other = self::id();
            $otherSlot = KeySlot::of($this->documentKey($other));

            if ($otherSlot !== $slot && $owners[$otherSlot] === $owners[$slot]) {
                return $other;
            }
        }

        self::fail('No id of another slot on the same node was found.');
    }
}
