<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Search;

use Artigo\Session\Bundle\Command\CreateIndexCommand;
use Artigo\Session\Bundle\Command\IndexStatusCommand;
use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\SpyRedis;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The index on a server out of memory: a build the server stops, and a
 * search. On the server of REDIS_ADMIN_DSN, whose memory limit and settings
 * the test changes for a while.
 */
final class IndexMemoryTest extends TestCase
{
    private const SESSIONS = 1_000;

    /**
     * The memory the server may use past what it holds as the index is made:
     * far less than the index of the sessions takes.
     */
    private const ROOM_BYTES = 20_000;

    private \Redis $admin;

    private string $prefix;

    protected function setUp(): void
    {
        $this->admin = Connection::openAdmin();
        IndexTestCase::requireSearch($this->admin);
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!isset($this->admin)) {
            return;
        }

        IndexTestCase::dropIndexesOf($this->admin, $this->prefix);
        Connection::sweep($this->admin, $this->prefix.':*');
        $this->admin->close();
    }

    /**
     * create fails and drops no other index; the index there was serves on.
     * Once the server has room again, create makes the index anew.
     */
    public function testABuildOutOfMemoryFailsAndKeepsTheIndexThere(): void
    {
        $store = new RedisJsonSessionStore($this->admin, $this->prefix, 60);
        $old = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        self::assertTrue($old->create());
        $this->writeSessions();
        self::assertSame(self::SESSIONS, $old->count('*'), 'a write is found at once');
        $spy = Connection::openAdmin(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id'), 'note' => IndexField::text('note')]);
        $create = new CommandTester(new CreateIndexCommand(static fn (): SessionIndex => $index));
        $status = new CommandTester(new IndexStatusCommand(static fn (): SessionIndex => $index));
        $settings = $this->admin->config('GET', 'maxmemory*');
        self::assertIsArray($settings);
        // the limit is set just before the index is made: what the server
        // holds moves by more than the room while create reads the indexes
        // there are, and a limit already passed refuses FT.CREATE itself
        $spy->before = function (string $command) use ($spy): void {
            if ('FT.CREATE' === $command) {
                $spy->before = null;
                $memory = $this->admin->info('memory');
                self::assertIsArray($memory);
                $used = $memory['used_memory'] ?? null;
                self::assertIsNumeric($used);
                $this->admin->config('SET', 'maxmemory', (string) ((int) $used + self::ROOM_BYTES));
            }
        };

        try {
            $this->admin->config('SET', 'maxmemory-policy', 'noeviction');

            self::assertSame(1, $create->execute([]));
            self::assertNull($spy->before, 'the limit was set');
            self::assertMatchesRegularExpression('/^The server stopped building the index after \d+ sessions \(OOM failure\): '.preg_quote($index->name(), '/').'\r?$/m', $create->getDisplay());
            self::assertStringContainsString('No other index was dropped.', $create->getDisplay());

            $state = $index->status();
            self::assertTrue($state->exists);
            self::assertFalse($state->building);
            self::assertSame('OOM failure', $state->buildFailure);
            self::assertFalse($state->isReady());
            self::assertLessThan(self::SESSIONS, $state->sessions);
            self::assertSame([$old->name()], $state->others);
            self::assertSame(IndexStatusCommand::STOPPED, $status->execute([]));
        } finally {
            foreach (['maxmemory', 'maxmemory-policy'] as $name) {
                $value = $settings[$name] ?? null;
                self::assertIsString($value);
                $this->admin->config('SET', $name, $value);
            }
        }

        self::assertSame(self::SESSIONS, $old->count('*'), 'the index there was serves on');

        self::assertSame(0, $create->execute([]));

        self::assertMatchesRegularExpression('/^Created: '.preg_quote($index->name(), '/').'\r?$/m', $create->getDisplay());
        self::assertMatchesRegularExpression('/^Ready: '.self::SESSIONS.' sessions\r?$/m', $create->getDisplay());
        self::assertMatchesRegularExpression('/^Dropped: '.preg_quote($old->name(), '/').'\r?$/m', $create->getDisplay());
        self::assertSame(self::SESSIONS, $index->count('@note:'.SessionIndex::text('words')));
        $spy->close();
    }

    /**
     * A search that makes the index on a server that runs out of memory while
     * it builds it throws, and answers no part of the sessions. The index
     * stays as the server left it, with part of the sessions: every later
     * search throws too, neither searching nor making it again, until
     * create() makes it anew once the server has room.
     */
    public function testASearchWhoseBuildRunsOutOfMemoryThrowsAndLeavesTheIndex(): void
    {
        $this->writeSessions();
        $spy = Connection::openAdmin(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id'), 'note' => IndexField::text('note')]);
        $settings = $this->settings('maxmemory*');
        // as in the build of create above
        $spy->before = function (string $command) use ($spy): void {
            if ('FT.CREATE' === $command) {
                $spy->before = null;
                $memory = $this->admin->info('memory');
                self::assertIsArray($memory);
                $used = $memory['used_memory'] ?? null;
                self::assertIsNumeric($used);
                $this->admin->config('SET', 'maxmemory', (string) ((int) $used + self::ROOM_BYTES));
            }
        };

        try {
            $this->admin->config('SET', 'maxmemory-policy', 'noeviction');

            $e = IndexTestCase::notReady(static fn (): int => $index->count('*'));
            self::assertNull($spy->before, 'the limit was set');
        } finally {
            foreach (['maxmemory', 'maxmemory-policy'] as $name) {
                self::assertIsString($settings[$name] ?? null);
                $this->admin->config('SET', $name, $settings[$name]);
            }
        }

        self::assertSame(\sprintf('The server stopped building the session index "%s" (OOM failure) after %d sessions, so every search throws until the command %s, or SessionIndex::create(), run as the user that loads the function library, makes it anew.', $index->name(), $e->sessions, SessionIndex::CREATE_COMMAND), $e->getMessage());
        self::assertSame([false, 'OOM failure'], [$e->building, $e->buildFailure]);
        self::assertLessThan(self::SESSIONS, $e->sessions);
        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO'], IndexTestCase::searchCommands($spy->commands), 'not searched');
        $spy->commands = [];

        // with room again, the build stays stopped
        foreach (['count' => static fn (): int => $index->count('*'), 'ids' => static fn (): array => $index->ids('*'), 'search' => static fn (): mixed => $index->search('*')] as $call => $search) {
            $later = IndexTestCase::notReady($search);
            self::assertSame([false, $e->sessions], [$later->building, $later->sessions], $call);
        }

        self::assertSame(['FT.INFO', 'FT.INFO', 'FT.INFO'], array_column($spy->commands, 0), 'neither searched nor made');
        self::assertSame('OOM failure', $index->status()->buildFailure);
        self::assertSame([$index->name()], IndexTestCase::indexesOf($this->admin, $this->prefix));

        self::assertTrue($index->create());
        while ($index->status()->building) {
            usleep(5_000);
        }

        self::assertSame(self::SESSIONS, $index->count('*'));
        $spy->close();
    }

    /**
     * A server past its memory limit answers a search with no hits under
     * search-on-oom "return", its default, and nothing says so; under "fail",
     * as the docs ask for, the search throws. A missing index it does not
     * make: the search throws that the server is full, either way, and names
     * no command, which would fail the same way.
     */
    public function testASearchOfAFullServerThrowsUnderTheFailSetting(): void
    {
        $store = new RedisJsonSessionStore($this->admin, $this->prefix, 60);
        $index = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        $index->create();

        for ($i = 0; $i < 3; ++$i) {
            $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        }

        $query = '@user_id:'.SessionIndex::tag('alice');
        self::assertSame(3, $index->count($query));
        $settings = [...$this->settings('maxmemory*'), ...$this->settings('search-on-oom')];
        self::assertArrayHasKey('search-on-oom', $settings);
        $memory = $this->admin->info('memory');
        self::assertIsArray($memory);
        $used = $memory['used_memory'] ?? null;
        self::assertIsNumeric($used);

        try {
            $this->admin->config('SET', 'maxmemory-policy', 'noeviction');
            // far below what the server holds: full, whatever moves meanwhile
            $this->admin->config('SET', 'maxmemory', (string) intdiv((int) $used, 2));
            $this->admin->config('SET', 'search-on-oom', 'return');

            self::assertSame(0, $index->count($query), 'no hits, and nothing says so');

            $this->admin->config('SET', 'search-on-oom', 'fail');

            foreach (['count' => static fn (): int => $index->count($query), 'ids' => static fn (): array => $index->ids($query), 'search' => static fn (): mixed => $index->search($query)] as $call => $search) {
                try {
                    $search();
                    self::fail($call.' went through');
                } catch (StoreException $e) {
                    self::assertStringContainsString('SEARCH_OOM', $e->getMessage(), $call);
                }
            }

            $missing = new SessionIndex($store, ['user_id' => IndexField::text('user_id')]);

            foreach (['fail', 'return'] as $setting) {
                $this->admin->config('SET', 'search-on-oom', $setting);

                try {
                    $missing->count('*');
                    self::fail('the search of a missing index answered');
                } catch (StoreException $e) {
                    self::assertStringContainsString('is missing, and Redis is out of memory, so it did not make it (OOM ', $e->getMessage(), $setting);
                    self::assertStringContainsString('once the server has room, the next search makes it', $e->getMessage(), $setting);
                    self::assertStringNotContainsString(SessionIndex::CREATE_COMMAND, $e->getMessage(), $setting);
                }
            }

            self::assertSame([$index->name()], IndexTestCase::indexesOf($this->admin, $this->prefix));
        } finally {
            foreach (['maxmemory', 'maxmemory-policy', 'search-on-oom'] as $name) {
                self::assertIsString($settings[$name] ?? null);
                $this->admin->config('SET', $name, $settings[$name]);
            }
        }

        self::assertSame(3, $index->count($query), 'with room, every session is found again');
    }

    /**
     * A server that fills between the search that finds the index missing
     * and its making refuses FT.CREATE: the search throws that the server is
     * full, with its words, and names no command.
     */
    public function testAMakingTheServerRefusesFailsTheSearch(): void
    {
        $store = new RedisJsonSessionStore($this->admin, $this->prefix, 60);
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $spy = Connection::openAdmin(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        $settings = $this->settings('maxmemory*');
        $spy->before = function (string $command) use ($spy): void {
            if ('FT.CREATE' === $command) {
                $spy->before = null;
                $memory = $this->admin->info('memory');
                self::assertIsArray($memory);
                $used = $memory['used_memory'] ?? null;
                self::assertIsNumeric($used);
                $this->admin->config('SET', 'maxmemory', (string) intdiv((int) $used, 2));
            }
        };

        try {
            $this->admin->config('SET', 'maxmemory-policy', 'noeviction');

            try {
                $index->count('*');
                self::fail('the index was made');
            } catch (StoreException $e) {
                self::assertSame(\sprintf('The session index "%s" is missing, and Redis is out of memory, so it did not make it (OOM command not allowed when used memory > \'maxmemory\'.): once the server has room, the next search makes it.', $index->name()), $e->getMessage());
                self::assertInstanceOf(\RedisException::class, $e->getPrevious(), 'the client threw');
            }

            self::assertNull($spy->before, 'the limit was set');
        } finally {
            foreach (['maxmemory', 'maxmemory-policy'] as $name) {
                self::assertIsString($settings[$name] ?? null);
                $this->admin->config('SET', $name, $settings[$name]);
            }
        }

        self::assertSame(['FT.INFO', 'FT.CREATE'], IndexTestCase::searchCommands($spy->commands));
        self::assertSame([], IndexTestCase::indexesOf($this->admin, $this->prefix));
        self::assertSame(1, $index->count('*'), 'with room, the next search makes it');
        $spy->close();
    }

    /**
     * The server's settings of the pattern, by name.
     *
     * @return array<mixed>
     */
    private function settings(string $pattern): array
    {
        $settings = $this->admin->config('GET', $pattern);
        self::assertIsArray($settings);

        return $settings;
    }

    /**
     * The sessions, written past the store in one go, in the layout it
     * documents.
     */
    private function writeSessions(): void
    {
        $pipeline = $this->admin->pipeline();

        for ($i = 0; $i < self::SESSIONS; ++$i) {
            $key = $this->prefix.':{'.bin2hex(random_bytes(16)).'}';
            $document = ['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => ['user_id' => 'user'.$i, 'note' => 'some words of session '.$i.' '.bin2hex(random_bytes(8))]];
            $pipeline->rawCommand('JSON.SET', $key, '$', json_encode($document, \JSON_THROW_ON_ERROR));
            $pipeline->expire($key, 60);
        }

        $replies = $pipeline->exec();
        self::assertIsArray($replies);
        self::assertNotContains(false, $replies, 'every session is written');
    }
}
