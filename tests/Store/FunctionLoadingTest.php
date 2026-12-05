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
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The function library: named after the hash of its code, loaded when a
 * call finds it missing, never replaced, and left beside the libraries of
 * other code versions.
 *
 * These tests delete the store's library by its name, and libraries they
 * load themselves by theirs; never anything else on the server of
 * REDIS_DSN. Deleting every other library is tried on REDIS_ADMIN_DSN only.
 */
final class FunctionLoadingTest extends StoreTestCase
{
    private const FUNCTIONS = ['append', 'arrive', 'end', 'increment', 'leave', 'lock', 'moved', 'read', 'release', 'remove', 'restore', 'set', 'shut', 'snapshot', 'take', 'touch'];

    /**
     * The libraries a test loaded itself, deleted after it.
     *
     * @var list<array{\Redis, string}>
     */
    private array $loaded = [];

    protected function tearDown(): void
    {
        foreach ($this->loaded as [$redis, $library]) {
            try {
                $redis->rawCommand('FUNCTION', 'DELETE', $library);
            } catch (\Throwable) {
                // gone already
            }

            $redis->clearLastError();
        }

        $this->loaded = [];

        parent::tearDown();
    }

    public function testTheNameIsTheHashOfTheCodeBelowItsFirstLine(): void
    {
        $source = self::source();
        [$first, $body] = explode("\n", $source, 2);

        self::assertSame('#!lua name={library}', $first);
        self::assertSame('artigo_session_'.substr(sha1($body), 0, 12), RedisJsonSessionStore::libraryName());

        $compiled = RedisJsonSessionStore::compileLibrary($source);
        self::assertSame(RedisJsonSessionStore::libraryName(), $compiled['name']);
        self::assertSame('#!lua name='.$compiled['name'], strtok($compiled['code'], "\n"));
        self::assertStringNotContainsString('{library}', $compiled['code']);
        self::assertSame(1, preg_match_all('/^#!lua/m', $compiled['code']));
    }

    public function testAChangedSourceGivesAnotherNameAndLineEndingsDoNot(): void
    {
        $source = self::source();
        $name = RedisJsonSessionStore::compileLibrary($source)['name'];

        self::assertNotSame($name, RedisJsonSessionStore::compileLibrary($source."-- changed\n")['name']);
        self::assertNotSame($name, RedisJsonSessionStore::compileLibrary(str_replace('allow-oom', 'no-writes', $source))['name']);
        self::assertSame($name, RedisJsonSessionStore::compileLibrary(str_replace("\n", "\r\n", $source))['name']);
    }

    public function testASourceWithoutThePlaceholderLineIsRefused(): void
    {
        $this->expectException(StoreException::class);

        RedisJsonSessionStore::compileLibrary(str_replace('#!lua name={library}', '#!lua name=artigo_session_1', self::source()));
    }

    public function testAMissingFunctionLoadsTheLibrary(): void
    {
        $id = self::id();
        Connection::dropLibrary($this->redis);
        self::assertSame([], $this->libraries($this->redis, RedisJsonSessionStore::libraryName()));
        $store = $this->store();

        self::assertTrue($store->set($id, ['a'], 1));

        self::assertSame(
            [RedisJsonSessionStore::libraryName() => array_map(static fn (string $function): string => RedisJsonSessionStore::libraryName().'_'.$function, self::FUNCTIONS)],
            $this->libraries($this->redis, RedisJsonSessionStore::libraryName()),
        );
        self::assertSame(1, $store->get($id, ['a']));
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore, string): mixed, mixed}>
     */
    public static function calls(): iterable
    {
        yield 'touch' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->touch($id)->state, SessionState::Live];
        yield 'get' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->get($id, ['a']), 1];
        yield 'has' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->has($id, ['a']), true];
        yield 'getMany' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->getMany($id, [['a'], ['b']]), [1, null]];
        yield 'all' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->all($id), ['a' => 1]];
        yield 'set' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->set($id, ['b'], 2), true];
        yield 'remove' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->remove($id, ['a']), true];
        yield 'take' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->take($id, ['a']), 1];
        yield 'increment' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->increment($id, ['a']), 2];
        yield 'append' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->append($id, ['l'], 'x'), true];
        yield 'lock' => [static function (RedisJsonSessionStore $store, string $id): mixed {
            $store->lock($id, ['a', 'b']);

            return true;
        }, true];
        yield 'rename' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->rename($id, self::id()), true];
        yield 'copy' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->copy($id, self::id()), true];
        yield 'end' => [static function (RedisJsonSessionStore $store, string $id): mixed {
            $store->end($id);

            return $store->touch($id)->state;
        }, SessionState::Ended];
    }

    /**
     * @param \Closure(RedisJsonSessionStore, string): mixed $call
     */
    #[DataProvider('calls')]
    public function testALibraryLostWhileTheStoreRunsIsLoadedAgain(\Closure $call, mixed $expected): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        Connection::dropLibrary($this->redis);

        self::assertSame($expected, $call($store, $id));
        self::assertArrayHasKey(RedisJsonSessionStore::libraryName(), $this->libraries($this->redis, RedisJsonSessionStore::libraryName()));
    }

    public function testALibraryLostBeforeAReleaseIsLoadedAgain(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->lock($id, ['a']);

        Connection::dropLibrary($this->redis);
        $store->release($id, ['a']);

        self::assertFalse($this->exists($this->lockKey($id, ['a'])));
    }

    public function testALibraryAnotherProcessLoadedMeanwhileIsNoFailure(): void
    {
        $id = self::id();
        Connection::dropLibrary($this->redis);
        $other = Connection::connect();
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments) use ($other): void {
            if ('FUNCTION' === $command && 'LOAD' === ($arguments[0] ?? null)) {
                $other->rawCommand('FUNCTION', 'LOAD', RedisJsonSessionStore::compileLibrary(self::source())['code']);
            }
        };

        self::assertTrue($this->store(redis: $spy)->set($id, ['a'], 1));

        self::assertSame(['FCALL', 'FUNCTION', 'FCALL'], array_column($spy->commands, 0), 'its own load answered "already exists"');
        self::assertSame(1, $this->store()->get($id, ['a']));
    }

    public function testALibraryOfTheSameNameIsNeverReplaced(): void
    {
        $name = RedisJsonSessionStore::libraryName();
        Connection::dropLibrary($this->redis);
        $this->load($this->redis, '#!lua name='.$name."\nredis.register_function('".$name."_touch', function() return {'empty'} end)");
        $spy = Connection::connect(new SpyRedis());
        $failure = null;

        try {
            $this->store(redis: $spy)->set(self::id(), ['a'], 1);
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure);
        self::assertStringContainsString('did not run', $failure->getMessage());
        self::assertSame(['FCALL', 'FUNCTION', 'FCALL'], array_column($spy->commands, 0), 'loaded once, then given up');
        self::assertSame([$name => [$name.'_touch']], $this->libraries($this->redis, $name));
    }

    /**
     * A process of an earlier code version keeps calling its own library
     * while one of this version runs beside it.
     */
    public function testAnOlderLibraryUnderAnotherHashIsLeftAloneAndStillAnswersItsCallers(): void
    {
        $older = RedisJsonSessionStore::compileLibrary(self::source()."-- an earlier version\n");
        self::assertNotSame(RedisJsonSessionStore::libraryName(), $older['name']);
        $this->load($this->redis, $older['code']);
        Connection::dropLibrary($this->redis);
        $id = self::id();
        $store = $this->store();

        self::assertTrue($store->set($id, ['a'], 1));

        self::assertArrayHasKey(RedisJsonSessionStore::libraryName(), $this->libraries($this->redis, RedisJsonSessionStore::libraryName()));
        self::assertSame(
            array_map(static fn (string $function): string => $older['name'].'_'.$function, self::FUNCTIONS),
            $this->libraries($this->redis, $older['name'])[$older['name']] ?? null,
            'the older library is still there, whole',
        );
        $reply = $this->redis->rawCommand('FCALL', $older['name'].'_touch', '3', $this->documentKey($id), $this->markKey($id), $this->documentKey($id).':moving', '60000', '$["_meta"]');
        self::assertIsArray($reply);
        self::assertSame('live', $reply[0] ?? null, 'its own caller is answered');
    }

    public function testFunctionNamesAreSharedByAllLibrariesSoTheyCarryTheHashToo(): void
    {
        $this->store()->touch(self::id());
        $later = 'rs_test_'.bin2hex(random_bytes(4));

        $this->redis->clearLastError();
        $loaded = $this->redis->rawCommand('FUNCTION', 'LOAD', '#!lua name='.$later."\nredis.register_function('".RedisJsonSessionStore::libraryName()."_touch', function() return 1 end)");

        if (false !== $loaded) {
            $this->loaded[] = [$this->redis, $later];
        }

        self::assertFalse($loaded);
        self::assertStringContainsString('already exists', (string) $this->redis->getLastError());
    }

    public function testAFailingFunctionIsNoReasonToLoad(): void
    {
        $id = self::id();
        $this->store()->touch($id);
        $this->redis->set($this->documentKey($id), 'no JSON document');
        $spy = Connection::connect(new SpyRedis());
        $failure = null;

        try {
            $this->store(redis: $spy)->set($id, ['a'], 1);
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure);
        self::assertSame(['FCALL'], array_column($spy->commands, 0));
    }

    /**
     * The library reads the server's version as it loads. The floor is
     * raised past this server's version here, as an older server would see
     * it: the load fails, and the store says why.
     */
    public function testAServerOlderThanTheFloorRefusesTheLibraryAndTheStoreSaysWhy(): void
    {
        self::assertSame(1, substr_count(self::source(), 'redis.REDIS_VERSION_NUM < 0x080a00'), 'the floor is Redis 8.10');

        $raised = static fn (string $code): string => str_replace('redis.REDIS_VERSION_NUM < 0x080a00', 'redis.REDIS_VERSION_NUM < 0xffffff', $code);
        $spy = Connection::connect(new SpyRedis());
        $spy->rewrite = static function (string $command, array $arguments) use ($raised): array {
            $arguments = array_values($arguments);

            return 'FUNCTION' === $command && 'LOAD' === ($arguments[0] ?? null) && \is_string($arguments[1] ?? null)
                ? ['LOAD', $raised($arguments[1])]
                : $arguments;
        };
        Connection::dropLibrary($this->redis);
        $failure = null;

        try {
            $this->store(redis: $spy)->touch(self::id());
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure);
        self::assertStringContainsString('needs Redis 8.10 or later', $failure->getMessage());
        self::assertSame([], $this->libraries($this->redis, RedisJsonSessionStore::libraryName()), 'nothing was loaded');
    }

    /**
     * A server without RedisJSON loads the library, which cannot tell at
     * load time, and fails the first call that runs a JSON command. The
     * library is loaded here with those commands renamed, so that the
     * server knows none of them, as such a server does: the store says what
     * is missing.
     */
    public function testAServerWithoutRedisJsonFailsTheFirstJsonCommandAndTheStoreSaysWhy(): void
    {
        self::assertGreaterThan(10, substr_count(self::source(), "call('JSON."));

        $spy = Connection::connect(new SpyRedis());
        $spy->rewrite = static function (string $command, array $arguments): array {
            $arguments = array_values($arguments);

            return 'FUNCTION' === $command && 'LOAD' === ($arguments[0] ?? null) && \is_string($arguments[1] ?? null)
                ? ['LOAD', str_replace("call('JSON.", "call('NOJSON.", $arguments[1])]
                : $arguments;
        };
        Connection::dropLibrary($this->redis);
        // the store's library, with the commands renamed, goes after the test
        $this->loaded[] = [$this->redis, RedisJsonSessionStore::libraryName()];
        $failure = null;

        try {
            $this->store(redis: $spy)->set(self::id(), ['a'], 1);
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure);
        self::assertStringContainsString('the server does not know a command it calls; the store needs Redis 8.10 or later with RedisJSON', $failure->getMessage());
        self::assertStringContainsString('Unknown Redis command', $failure->getMessage(), 'the server\'s own words follow');
    }

    public function testLoadLibraryLoadsWhereItIsMissingAndIsNoFailureWhereItIsNot(): void
    {
        Connection::dropLibrary($this->redis);
        $store = $this->store();

        $store->loadLibrary();
        self::assertArrayHasKey(RedisJsonSessionStore::libraryName(), $this->libraries($this->redis, RedisJsonSessionStore::libraryName()));

        $store->loadLibrary();
        self::assertArrayHasKey(RedisJsonSessionStore::libraryName(), $this->libraries($this->redis, RedisJsonSessionStore::libraryName()));
    }

    /**
     * On a server of its own: the call acts on every library of the package
     * there, whoever loaded it.
     */
    public function testDeleteOtherLibrariesDeletesThePackagesOtherVersionsOnly(): void
    {
        $admin = Connection::openAdmin();
        // other versions that runs of other code loaded here are deleted too
        $present = $this->otherVersions($admin);
        $older = RedisJsonSessionStore::compileLibrary(self::source()."-- an earlier version\n");
        $oldest = RedisJsonSessionStore::compileLibrary(self::source()."-- an even earlier version\n");
        $foreign = 'rs_test_'.bin2hex(random_bytes(4));
        $numbered = 'artigo_session_1_test_'.bin2hex(random_bytes(4));
        $this->load($admin, $older['code']);
        $this->load($admin, $oldest['code']);
        $this->load($admin, '#!lua name='.$foreign."\nredis.register_function('".$foreign."_f', function() return 1 end)");
        $this->load($admin, '#!lua name='.$numbered."\nredis.register_function('".$numbered."_f', function() return 1 end)");
        $store = new RedisJsonSessionStore($admin, $this->prefix);
        $store->touch(self::id());
        $this->loaded[] = [$admin, RedisJsonSessionStore::libraryName()];

        $deleted = $store->deleteOtherLibraries();

        $expected = array_values(array_unique([...$present, $older['name'], $oldest['name']]));
        sort($expected);
        self::assertSame($expected, $deleted);
        self::assertSame([], $this->libraries($admin, $older['name']));
        self::assertSame([], $this->libraries($admin, $oldest['name']));
        self::assertArrayHasKey(RedisJsonSessionStore::libraryName(), $this->libraries($admin, RedisJsonSessionStore::libraryName()));
        self::assertArrayHasKey($foreign, $this->libraries($admin, $foreign), 'another library stays');
        self::assertArrayHasKey($numbered, $this->libraries($admin, $numbered), 'a name outside the scheme stays');
        self::assertSame([], $store->deleteOtherLibraries(), 'nothing left to delete');
    }

    private static function source(): string
    {
        $code = file_get_contents(\dirname(__DIR__, 2).'/src/Store/Resources/functions.lua');
        self::assertIsString($code);

        // the hash is taken of the code, not the line endings of a checkout
        return str_replace("\r\n", "\n", $code);
    }

    /**
     * Loads a library of the test's own; deleted after the test.
     */
    private function load(\Redis $redis, string $code): void
    {
        $library = substr((string) strtok($code, "\n"), \strlen('#!lua name='));
        $this->loaded[] = [$redis, $library];
        $redis->clearLastError();

        self::assertSame($library, $redis->rawCommand('FUNCTION', 'LOAD', $code), (string) $redis->getLastError());
    }

    /**
     * The names of the package's versions on the server other than the
     * current one, as its scheme names them.
     *
     * @return list<string>
     */
    private function otherVersions(\Redis $redis): array
    {
        $reply = $redis->rawCommand('FUNCTION', 'LIST', 'LIBRARYNAME', RedisJsonSessionStore::LIBRARY_PREFIX.'*');
        self::assertIsArray($reply);
        $names = [];

        foreach ($reply as $entry) {
            $name = self::pairs($entry)['library_name'] ?? null;
            self::assertIsString($name);

            if (RedisJsonSessionStore::libraryName() !== $name && 1 === preg_match('/^'.RedisJsonSessionStore::LIBRARY_PREFIX.'[0-9a-f]{12}\z/', $name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The functions of the library named exactly $library, by library, as
     * the server lists them; [] when it has none of that name.
     *
     * @return array<string, list<string>>
     */
    private function libraries(\Redis $redis, string $library): array
    {
        $reply = $redis->rawCommand('FUNCTION', 'LIST', 'LIBRARYNAME', $library);
        self::assertIsArray($reply);
        $libraries = [];

        foreach ($reply as $entry) {
            $fields = self::pairs($entry);

            if ($library !== ($fields['library_name'] ?? null)) {
                continue;
            }

            $functions = [];

            foreach (\is_array($fields['functions'] ?? null) ? $fields['functions'] : [] as $function) {
                $name = self::pairs($function)['name'] ?? null;
                self::assertIsString($name);
                $functions[] = $name;
            }

            sort($functions);
            $libraries[$library] = $functions;
        }

        return $libraries;
    }

    /**
     * A RESP2 map, a flat list of names and values, as an array.
     *
     * @return array<string, mixed>
     */
    private static function pairs(mixed $flat): array
    {
        self::assertIsArray($flat);
        $flat = array_values($flat);
        $pairs = [];

        for ($i = 0; $i + 1 < \count($flat); $i += 2) {
            $name = $flat[$i];
            self::assertIsString($name);
            $pairs[$name] = $flat[$i + 1];
        }

        return $pairs;
    }
}
