<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\RealtimeSession;
use Artigo\Session\Storage\RealtimeMetadataBag;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionState;
use Artigo\Session\Store\SlowIdChangeException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\RecordingStore;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The store when the server answers late, keeps a waiter listening, refuses
 * a waiter's command, or is full.
 *
 * A late answer comes from a CLIENT PAUSE of PAUSE_MS on the server of
 * REDIS_DSN, longer than the client's read timeout; it ends by itself, and
 * every test waits for its end. What needs a server of its own runs on
 * REDIS_ADMIN_DSN and skips without it.
 */
final class ServerTroubleTest extends StoreTestCase
{
    private const READ_TIMEOUT = 0.25;

    private const PAUSE_MS = 400;

    private const USER_PASSWORD = 'waiter-secret';

    private ?\Redis $pauser = null;

    private ?\Redis $admin = null;

    /**
     * The admin server's settings to put back, by name.
     *
     * @var array<string, string>
     */
    private array $settings = [];

    /**
     * The users made on the admin server, deleted after the test.
     *
     * @var list<string>
     */
    private array $users = [];

    protected function tearDown(): void
    {
        if (null !== $this->pauser) {
            try {
                // answered once the pause is over
                $this->pauser->rawCommand('CLIENT', 'UNPAUSE');
            } catch (\Throwable) {
                // the pause ended by itself
            }

            $this->pauser = null;
        }

        if (null !== $this->admin) {
            if ([] !== $this->users) {
                // closes their connections too
                $this->admin->rawCommand('ACL', 'DELUSER', ...$this->users);
                $this->users = [];
            }

            foreach ($this->settings as $name => $value) {
                $this->admin->config('SET', $name, $value);
            }

            Connection::sweep($this->admin, $this->prefix.':*');
            $this->admin = null;
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function looks(): iterable
    {
        yield 'a polling waiter' => ['EXISTS', false];
        yield 'a listening waiter' => ['PTTL', true];
    }

    /**
     * The answer to the waiter's look at the lock comes after its read
     * timeout; the next call reads its own answer.
     */
    #[DataProvider('looks')]
    public function testAWaitersLookThatTimedOutLeavesNoAnswerForTheNextCall(string $look, bool $subscriber): void
    {
        $id = self::id();
        $this->store()->set($id, ['v'], 'value of v');
        $this->store()->set($id, ['w'], 'value of w');
        $this->plantLock($id, ['v'], 3_000);
        $store = $this->store(lockTtlMs: 5_000, subscriber: $subscriber, redis: $this->slowClient($look));

        self::assertSame('value of v', $store->get($id, ['v']), 'read past the lock once the look failed');
        self::assertSame('value of w', $store->get($id, ['w']));
        self::assertNotNull($this->pauser, 'the server was paused at the look');
    }

    public function testALockCallThatTimedOutLeavesNoAnswerForTheNextCall(): void
    {
        $id = self::id();
        $this->store()->set($id, ['w'], 'value of w');
        $store = $this->store(lockTtlMs: 2_000, redis: $this->slowClient('FCALL', '_lock'));
        $failure = null;

        try {
            $store->lock($id, ['v']);
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure, 'no answer within the read timeout');
        self::assertSame('value of w', $store->get($id, ['w']));
        self::assertTrue($store->has($id, ['w']));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waitEnds(): iterable
    {
        yield 'a wait the lock\'s expiry ends' => [false];
        yield 'a wait a release ends' => [true];
    }

    /**
     * One connection for a wait, and none to close it: a read timeout drops
     * the connection, so listening in slices would open one per slice, and
     * phpredis connects again to close a connection that is closed already.
     * Counted on a server of its own, where no other client connects
     * meanwhile but the fixture that releases the lock.
     */
    #[DataProvider('waitEnds')]
    public function testAListeningWaiterOpensOneConnectionForAWait(bool $released): void
    {
        $admin = $this->admin();
        $id = self::id();
        $opened = 0;
        $store = new RedisJsonSessionStore($admin, $this->prefix, 60, lockTtlMs: 5_000, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;

            return Connection::openAdmin();
        });
        $store->set($id, ['v'], 'value');
        self::assertTrue($admin->set($this->lockKey($id, ['v']), 'foreign', ['PX' => 3_000]));
        $before = self::connectionsReceived($admin);
        // deletes the lock and announces it 500 ms after the waiter listens
        $releaser = $released ? $this->adminClient('burst', $id, 3_000, $this->channel($id, ['v']), $this->lockKey($id, ['v']), '0', '0', '500') : null;

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        if (null === $releaser) {
            self::assertGreaterThanOrEqual(2.9, $elapsed, 'it waited until the lock expired');
        } else {
            self::assertSame(['listening' => true, 'heard' => 0, 'released' => 1], $releaser->result());
            self::assertGreaterThanOrEqual(0.45, $elapsed);
            self::assertLessThan(2.0, $elapsed, 'the release ended it');
        }

        self::assertSame(1, $opened);
        self::assertSame(null === $releaser ? 1 : 2, self::connectionsReceived($admin) - $before, 'the waiter\'s connection, and the fixture\'s');
    }

    /**
     * The application's user of the README: its waiter listens for the
     * release, and nothing the store sends is refused.
     */
    public function testTheReadmesUserListensForAReleaseWithNothingRefused(): void
    {
        $admin = $this->admin();
        $user = $this->user(...self::readmeRules($this->prefix));
        [$store, $opened] = $this->storeOf($user);
        $id = self::id();
        $store->set($id, ['v'], 'before');
        $lockKey = $this->lockKey($id, ['v']);
        self::assertTrue($admin->set($lockKey, 'foreign', ['PX' => 5_000]));
        $releaser = $this->adminClient('burst', $id, 3_000, $this->channel($id, ['v']), $lockKey, '0', '0', '300');

        $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, ['v'], 'after')));

        self::assertSame(['listening' => true, 'heard' => 0, 'released' => 1], $releaser->result(), 'the waiter was subscribed');
        self::assertGreaterThanOrEqual(0.25, $elapsed);
        self::assertLessThan(2.0, $elapsed);
        self::assertTrue($admin->set($this->lockKey($id, ['w']), 'foreign', ['PX' => 400]));
        self::assertGreaterThanOrEqual(0.3, self::timed(static fn () => self::assertTrue($store->set($id, ['w'], 1))));
        self::assertSame(2, $opened->count, 'the later wait listened too');
        self::assertSame([], $this->refusals($user));
        self::assertSame('after', $store->get($id, ['v']));
    }

    /**
     * Every step of a session the README's user runs: a write, a lock, an id
     * change, a copy, an end, and the undoing of an id change that stopped
     * after its first step.
     */
    public function testTheReadmesUserRunsEveryStepOfASession(): void
    {
        $this->admin();
        $user = $this->user(...self::readmeRules($this->prefix));
        [$store] = $this->storeOf($user);
        $id = self::id();
        $newId = self::id();
        $copy = self::id();

        self::assertTrue($store->set($id, ['a'], 1));
        $store->lock($id, ['a']);
        self::assertSame(2, $store->increment($id, ['a']));
        $store->release($id, ['a']);
        self::assertTrue($store->rename($id, $newId));
        self::assertTrue($store->copy($newId, $copy));
        $store->end($newId);

        self::assertSame(['a' => 2], $store->all($copy));
        self::assertSame(SessionState::Ended, $store->touch($id)->state);
        self::assertSame(SessionState::Ended, $store->touch($newId)->state);

        $stranded = self::id();
        self::assertTrue($store->set($stranded, ['b'], 1));
        $this->strand($stranded, self::id());
        self::assertSame(SessionState::Live, $store->touch($stranded)->state);
        self::assertSame(['b' => 1], $store->all($stranded));
        self::assertSame(0, $this->admin()->exists($this->markKey($stranded)), 'put back');
    }

    /**
     * A user that may not run RENAME is refused the id change before the old
     * id is marked: the session stays where it was, and can still be used.
     */
    public function testAUserWithoutRenameLeavesTheSessionWhereItWas(): void
    {
        $this->admin();
        $rules = self::readmeRules($this->prefix);
        self::assertContains('+rename', $rules);
        $user = $this->user(...array_values(array_diff($rules, ['+rename'])));
        [$store] = $this->storeOf($user);
        $id = self::id();
        $store->set($id, ['a'], 1);

        try {
            $store->rename($id, self::id());
            self::fail('an id change went through without RENAME');
        } catch (StoreException $e) {
            self::assertStringContainsString('rename', $e->getMessage());
        }

        $fresh = $this->storeOf($user)[0];
        self::assertSame(SessionState::Live, $fresh->touch($id)->state);
        self::assertTrue($fresh->set($id, ['b'], 2));
        self::assertSame(['a' => 1, 'b' => 2], $fresh->all($id));
    }

    /**
     * The README's user reaches the keys and the release channels of its own
     * prefix and of no other.
     */
    public function testTheReadmesUserReachesOnlyItsOwnPrefix(): void
    {
        $admin = $this->admin();
        $user = $this->user(...self::readmeRules($this->prefix));
        $other = $this->prefix.'-other';
        $hash = sha1('a lock key');

        foreach (['SUBSCRIBE', 'PUBLISH'] as $command) {
            $own = $admin->rawCommand('ACL', 'DRYRUN', $user, $command, RedisJsonSessionStore::CHANNEL_PREFIX.$this->prefix.':'.$hash, ...('PUBLISH' === $command ? ['m'] : []));
            self::assertTrue(true === $own || 'OK' === $own, $command.' on its own channel');
            $foreign = $admin->rawCommand('ACL', 'DRYRUN', $user, $command, RedisJsonSessionStore::CHANNEL_PREFIX.$other.':'.$hash, ...('PUBLISH' === $command ? ['m'] : []));
            self::assertIsString($foreign);
            self::assertStringContainsString('no permissions', $foreign, $command.' on another prefix\'s channel');
        }

        $foreign = $admin->rawCommand('ACL', 'DRYRUN', $user, 'GET', $other.':{'.self::id().'}');
        self::assertIsString($foreign);
        self::assertStringContainsString('no permissions', $foreign);
    }

    /**
     * The same user without +subscribe: its waiter polls, the write still
     * waits for the lock, and the refusal is in the ACL log, as the README
     * says.
     */
    public function testAUserWithoutSubscribeLeavesItsWaiterPolling(): void
    {
        $admin = $this->admin();
        $rules = self::readmeRules($this->prefix);
        self::assertContains('+subscribe', $rules);
        $user = $this->user(...array_values(array_diff($rules, ['+subscribe'])));
        [$store, $opened] = $this->storeOf($user);
        $id = self::id();
        $store->set($id, ['v'], 'before');

        foreach (['v', 'w'] as $path) {
            self::assertTrue($admin->set($this->lockKey($id, [$path]), 'foreign', ['PX' => 600]));
            $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, [$path], 'after')));

            self::assertGreaterThanOrEqual(0.5, $elapsed, 'the lock on '.$path.' was waited for');
            self::assertLessThan(2.0, $elapsed);
        }

        self::assertSame(1, $opened->count, 'the later wait polled without a connection');
        $refusals = $this->refusals($user);
        self::assertNotSame([], $refusals);
        self::assertSame(['subscribe'], array_values(array_unique($refusals)));
    }

    /**
     * Starting and reading a session, ending it, giving a lock back and
     * removing a value free memory or hold it level; adding data is refused,
     * and so is an id change, as a whole.
     */
    public function testWhatEndsGivesBackOrRemovesWorksOnAFullServer(): void
    {
        $admin = $this->admin();
        $store = new RedisJsonSessionStore($admin, $this->prefix, 60);
        $ended = self::id();
        $locked = self::id();
        $taken = self::id();
        $read = self::id();
        $moved = self::id();
        $store->set($ended, ['a'], 1);
        $store->set($taken, ['a'], 'taken');
        $store->set($taken, ['b'], 'removed');
        $store->set($read, ['a'], 'read');
        $store->set($moved, ['a'], 'moved');
        $store->lock($locked, ['a']);
        $this->remember('maxmemory');
        $this->remember('maxmemory-policy');
        $memory = $admin->info('memory');
        $used = \is_array($memory) ? ($memory['used_memory'] ?? null) : null;
        self::assertIsNumeric($used);

        $admin->config('SET', 'maxmemory-policy', 'noeviction');
        $admin->config('SET', 'maxmemory', (string) intdiv((int) $used, 2));

        try {
            $store->set(self::id(), ['a'], 1);
            self::fail('a write that adds data went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('OOM', $e->getMessage());
        }

        // a new store, as a request's: its start is a touch
        $starting = new RedisJsonSessionStore($admin, $this->prefix, 60);
        self::assertSame(SessionState::Live, $starting->touch($read)->state);
        self::assertSame('read', $starting->get($read, ['a']));

        try {
            $store->rename($moved, self::id());
            self::fail('an id change went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('OOM', $e->getMessage());
        }

        self::assertSame('moved', $store->get($moved, ['a']), 'the session stayed where it was');
        self::assertSame(0, $admin->exists($this->markKey($moved)));

        $store->end($ended);
        $store->release($locked, ['a']);
        self::assertSame('taken', $store->take($taken, ['a']));
        self::assertTrue($store->remove($taken, ['b']));

        self::assertSame(0, $admin->exists($this->documentKey($ended)));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $admin->get($this->markKey($ended)));
        self::assertSame(0, $admin->exists($this->lockKey($locked, ['a'])));
    }

    /**
     * The server becomes full after the first step of an id change: the
     * second is refused, and one function that runs on a full server puts
     * the session back on its id.
     */
    public function testAnIdChangeThatMeetsAFullServerBetweenItsStepsLeavesTheSessionOnItsId(): void
    {
        $admin = $this->admin();
        $id = self::id();
        $newId = self::id();
        (new RedisJsonSessionStore($admin, $this->prefix, 60))->set($id, ['a'], 'kept');
        $spy = $this->fullAfterLeave();
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60);

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e, 'a change the server refused is not tried again');
            self::assertStringStartsWith('The session id could not be changed; the session stays on its id: ', $e->getMessage());
            self::assertStringContainsString('OOM', $e->getMessage());
        }

        $calls = array_map(static fn (array $call): string => substr($call[0], \strlen(RedisJsonSessionStore::libraryName()) + 1), $spy->functionCalls());
        self::assertSame(['leave', 'arrive', 'restore'], $calls, 'refused once, then put back in one call');
        // the server is still full
        self::assertSame(SessionState::Live, (new RedisJsonSessionStore($admin, $this->prefix, 60))->touch($id)->state);
        self::assertSame('kept', $store->get($id, ['a']));
        self::assertFalse($store->isKnownEnded($id));
        self::assertSame(0, $admin->exists($this->markKey($id)));
        self::assertSame(0, $admin->exists($this->documentKey($id).':moving'));
        self::assertSame(0, $admin->exists($this->documentKey($newId)));
        self::assertSame(0, $admin->exists($this->markKey($newId)), 'a refused step leaves no try behind');
    }

    /**
     * A login whose id change meets a full server between the steps fails
     * and is not tried again. The request keeps its session on its id and
     * reads it, but writes nothing more to it, even once the server has room
     * again: the login's token is not stored, and the next request finds
     * the session as it was.
     */
    public function testALoginThatMeetsAFullServerBetweenTheStepsFailsAndKeepsTheSession(): void
    {
        $admin = $this->admin();
        $id = $this->sessionOnAdmin(['cart' => ['sku' => 2]]);
        $store = new RecordingStore(new RedisJsonSessionStore($this->fullAfterLeave(), $this->prefix, 60));
        $session = new RealtimeSession(new RealtimeSessionStorage($store, 'PHPSESSID', new RealtimeMetadataBag()));
        $session->setId($id);
        $session->start();

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e);
            self::assertStringContainsString('OOM', $e->getMessage());
        }

        self::assertSame(['rename'], array_values(array_intersect($store->drain(), ['rename'])), 'not tried again');
        self::assertSame($id, $session->getId());
        self::assertFalse($session->isEnded());
        self::assertTrue($session->isReadOnly());
        self::assertSame(['sku' => 2], $session->get('cart'));

        // the server has room again: the writes are dropped all the same
        $admin->config('SET', 'maxmemory', '0');
        $session->set('cart', ['sku' => 3]);
        $session->set('_security_main', 'token');
        $session->save();

        self::assertSame(['sku' => 2], $session->get('cart'), 'reads answer the stored values');
        $next = $this->sessionOnAdminWith($id);
        self::assertSame(['cart' => ['sku' => 2]], $next->all());
        self::assertFalse($next->isEnded());
        self::assertFalse($next->isReadOnly());
    }

    /**
     * A login whose id change a full server refuses at its first step leaves
     * the session where it was, is not tried again, and writes nothing more.
     */
    public function testALoginThatAFullServerRefusesAtTheFirstStepWritesNothingMore(): void
    {
        $admin = $this->admin();
        $id = $this->sessionOnAdmin(['cart' => ['sku' => 2]]);
        $store = new RecordingStore(new RedisJsonSessionStore($admin, $this->prefix, 60));
        $session = new RealtimeSession(new RealtimeSessionStorage($store, 'PHPSESSID', new RealtimeMetadataBag()));
        $session->setId($id);
        $session->start();
        $this->remember('maxmemory');
        $this->remember('maxmemory-policy');
        $admin->config('SET', 'maxmemory-policy', 'noeviction');
        $admin->config('SET', 'maxmemory', '1');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e);
            self::assertStringContainsString('OOM', $e->getMessage());
        }

        self::assertSame(['rename'], array_values(array_intersect($store->drain(), ['rename'])), 'not tried again');
        self::assertSame(0, $admin->exists($this->markKey($id)), 'the session stayed where it was');
        self::assertTrue($session->isReadOnly());

        $admin->config('SET', 'maxmemory', '0');
        $session->set('_security_main', 'token');
        $session->save();

        self::assertSame(['cart' => ['sku' => 2]], $this->sessionOnAdminWith($id)->all());
    }

    /**
     * An id on the admin server whose session holds the attributes.
     *
     * @param array<string, mixed> $attributes
     */
    private function sessionOnAdmin(array $attributes): string
    {
        self::assertNotNull($this->admin);
        $session = new RealtimeSession(new RealtimeSessionStorage(new RedisJsonSessionStore($this->admin, $this->prefix, 60), 'PHPSESSID', new RealtimeMetadataBag()));

        foreach ($attributes as $name => $value) {
            $session->set($name, $value);
        }

        $session->save();

        return $session->getId();
    }

    /**
     * The session of the id on the admin server, as the next request has it.
     */
    private function sessionOnAdminWith(string $id): RealtimeSession
    {
        self::assertNotNull($this->admin);
        $session = new RealtimeSession(new RealtimeSessionStorage(new RedisJsonSessionStore($this->admin, $this->prefix, 60), 'PHPSESSID', new RealtimeMetadataBag()));
        $session->setId($id);

        return $session;
    }

    /**
     * A client with a short read timeout that pauses the server just before
     * it sends $command, the first time; for FCALL, of a function whose name
     * ends in $suffix.
     */
    private function slowClient(string $command, string $suffix = ''): SpyRedis
    {
        $spy = Connection::connect(new SpyRedis());
        $spy->setOption(\Redis::OPT_READ_TIMEOUT, self::READ_TIMEOUT);
        $spy->before = function (string $sent, mixed ...$arguments) use ($command, $suffix): void {
            $first = $arguments[0] ?? null;

            if (null !== $this->pauser || $sent !== $command || ('' !== $suffix && (!\is_string($first) || !str_ends_with($first, $suffix)))) {
                return;
            }

            $this->pauser = Connection::connect();
            $this->pauser->rawCommand('CLIENT', 'PAUSE', (string) self::PAUSE_MS, 'ALL');
        };

        return $spy;
    }

    /**
     * A client of the admin server that makes the server full once the
     * first step of an id change ran: every write that adds data is refused
     * from its second step on.
     */
    private function fullAfterLeave(): SpyRedis
    {
        $admin = $this->admin;
        self::assertNotNull($admin);
        $this->remember('maxmemory');
        $this->remember('maxmemory-policy');
        $admin->config('SET', 'maxmemory-policy', 'noeviction');
        $spy = Connection::openAdmin(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments) use ($admin): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_arrive')) {
                $admin->config('SET', 'maxmemory', '1');
            }
        };

        return $spy;
    }

    /**
     * The first step of an id change, run on the admin server, with its mark
     * aged past a lock's lifetime: a change that stopped there.
     */
    private function strand(string $id, string $newId): void
    {
        self::assertNotNull($this->admin);
        $reply = $this->admin->rawCommand('FCALL', RedisJsonSessionStore::libraryName().'_leave', '3', $this->documentKey($id), $this->markKey($id), $this->documentKey($id).':moving', (string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), $newId, '0', '240000');
        self::assertIsArray($reply);
        self::assertSame('left', $reply[0] ?? null);
        self::assertSame(1, $this->admin->exists($this->documentKey($id).':moving'));
        self::assertTrue($this->admin->pexpire($this->markKey($id), (RedisJsonSessionStore::ENDED_SECONDS - 60) * 1000));
    }

    private function admin(): \Redis
    {
        return $this->admin = Connection::openAdmin();
    }

    /**
     * Makes a user on the admin server with the password USER_PASSWORD and
     * the rules given; returns its name.
     */
    private function user(string ...$rules): string
    {
        self::assertNotNull($this->admin);
        $name = 'rs-test-'.bin2hex(random_bytes(6));
        self::assertTrue($this->admin->rawCommand('ACL', 'SETUSER', $name, 'reset', 'on', '>'.self::USER_PASSWORD, ...$rules));
        $this->users[] = $name;

        return $name;
    }

    /**
     * The rules of the README's application user, for a store whose prefix
     * is $prefix in place of shop-session.
     *
     * @return list<string>
     */
    private static function readmeRules(string $prefix): array
    {
        $readme = (string) file_get_contents(\dirname(__DIR__, 2).'/docs/server.md');
        $found = preg_match('/^ACL SETUSER shop-sessions reset on >app-secret (.+)$/m', $readme, $match);
        self::assertSame(1, $found, 'the README names the user');
        self::assertArrayHasKey(1, $match);
        $rules = explode(' ', trim($match[1]));
        self::assertContains('~shop-session:*', $rules);
        self::assertContains('&'.RedisJsonSessionStore::CHANNEL_PREFIX.'shop-session:*', $rules);

        return array_map(static fn (string $rule): string => match ($rule) {
            '~shop-session:*' => '~'.$prefix.':*',
            '&'.RedisJsonSessionStore::CHANNEL_PREFIX.'shop-session:*' => '&'.RedisJsonSessionStore::CHANNEL_PREFIX.$prefix.':*',
            default => $rule,
        }, $rules);
    }

    /**
     * A store whose connections are signed in as the user, and the count of
     * the second connections its factory opened. The library is loaded with
     * the admin's rights first, as a deploy step does.
     *
     * @return array{RedisJsonSessionStore, object{count: int}}
     */
    private function storeOf(string $user): array
    {
        self::assertNotNull($this->admin);
        (new RedisJsonSessionStore($this->admin, $this->prefix, 60))->loadLibrary();
        $connect = static function () use ($user): \Redis {
            $redis = Connection::openAdmin();
            self::assertTrue($redis->auth([$user, self::USER_PASSWORD]));

            return $redis;
        };
        $opened = new class {
            public int $count = 0;
        };
        $store = new RedisJsonSessionStore($connect(), $this->prefix, 60, lockTtlMs: 3_000, subscriberFactory: static function () use ($connect, $opened): \Redis {
            ++$opened->count;

            return $connect();
        });

        return [$store, $opened];
    }

    /**
     * What the admin server's ACL log holds as refused for the user: the
     * command, key or channel of each entry.
     *
     * @return list<string>
     */
    private function refusals(string $user): array
    {
        self::assertNotNull($this->admin);
        // on a connection of its own, which a reply the client cannot read
        // leaves unusable
        $reader = Connection::openAdmin();

        try {
            $log = $reader->rawCommand('ACL', 'LOG');
        } catch (\RedisException $e) {
            // some phpredis builds for Windows fail on the timestamps of an
            // entry, integers past 32 bits
            self::markTestSkipped('This phpredis cannot read the ACL log: '.$e->getMessage());
        }

        self::assertIsArray($log);
        $objects = [];

        foreach ($log as $entry) {
            self::assertIsArray($entry);
            $fields = [];

            // [name, value, name, value, ...]
            foreach (array_chunk(array_values($entry), 2) as $pair) {
                if (\is_string($pair[0]) && \array_key_exists(1, $pair)) {
                    $fields[$pair[0]] = $pair[1];
                }
            }

            if ($user === ($fields['username'] ?? null)) {
                $objects[] = \is_string($fields['object'] ?? null) ? $fields['object'] : '';
            }
        }

        return $objects;
    }

    /**
     * Keeps a setting of the admin server to put back after the test.
     */
    private function remember(string $name): void
    {
        self::assertNotNull($this->admin);
        $value = $this->admin->config('GET', $name);
        self::assertIsArray($value);
        self::assertIsString($value[$name] ?? null);
        $this->settings[$name] = $value[$name];
    }

    private static function connectionsReceived(\Redis $redis): int
    {
        $stats = $redis->info('stats');
        $received = \is_array($stats) ? ($stats['total_connections_received'] ?? null) : null;
        self::assertIsNumeric($received);

        return (int) $received;
    }
}
