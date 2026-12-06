<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Search;

use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\IndexStatus;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\TestCase;

/**
 * The users docs/server.md describes, with the rules it gives them, on the
 * server of REDIS_ADMIN_DSN: the application's user searches and does
 * nothing else to the index, the loading user makes, inspects and drops it
 * and does not search it.
 */
final class IndexAclTest extends TestCase
{
    private const PASSWORD = 'index-secret';

    private \Redis $admin;

    private string $prefix;

    /**
     * The users made on the admin server, deleted after the test.
     *
     * @var list<string>
     */
    private array $users = [];

    protected function setUp(): void
    {
        $this->admin = Connection::openAdmin();
        IndexTestCase::requireSearch($this->admin);
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
        // the store's functions, loaded as a deploy loads them
        (new RedisJsonSessionStore($this->admin, $this->prefix, 60))->loadLibrary();
    }

    protected function tearDown(): void
    {
        if (!isset($this->admin)) {
            return;
        }

        if ([] !== $this->users) {
            // closes their connections too
            $this->admin->rawCommand('ACL', 'DELUSER', ...$this->users);
            $this->users = [];
        }

        IndexTestCase::dropIndexesOf($this->admin, $this->prefix);
        Connection::sweep($this->admin, $this->prefix.':*');
        $this->admin->close();
    }

    public function testTheDocumentedUsersEachDoTheirPart(): void
    {
        $sessions = $this->sessions(3);
        $loader = $this->indexAs($this->user(...self::loaderRules($this->prefix)));
        $application = $this->indexAs($this->user(...self::applicationRules($this->prefix)));

        self::assertTrue($loader->create());
        $status = $this->built($loader);
        self::assertTrue($status->isReady());
        self::assertSame(3, $status->sessions);

        self::assertSame(3, $application->count('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame($sessions, self::sorted($application->ids('*', 10)));
        self::assertSame(3, $application->search('*')->total);

        foreach (['create' => $application->create(...), 'status' => $application->status(...), 'drop' => $application->drop(...)] as $call => $refused) {
            self::assertRefused($refused, 'the application\'s user may not '.$call);
        }

        self::assertRefused(static fn (): int => $loader->count('*'), 'the loading user may not search');
        self::assertSame([$loader->name()], $loader->drop());
        self::assertSame([], IndexTestCase::indexesOf($this->admin, $this->prefix));
    }

    /**
     * The application's user is refused every command of the search module
     * but the search, sent as it is: none is refused by a check of the
     * package's own.
     */
    public function testTheApplicationsUserRunsNoOtherCommandOfTheIndex(): void
    {
        $this->sessions(1);
        $index = new SessionIndex(new RedisJsonSessionStore($this->admin, $this->prefix, 60), self::fields());
        $index->create();
        $name = $index->name();
        $redis = $this->connectAs($this->user(...self::applicationRules($this->prefix)));
        $commands = [
            'FT.CREATE' => [$this->prefix.':index:made', 'ON', 'JSON', 'PREFIX', '1', $this->prefix.':{', 'SCHEMA', '$.a', 'AS', 'a', 'TAG'],
            'FT.DROPINDEX' => [$name],
            'FT.INFO' => [$name],
            'FT._LIST' => [],
            'FT.ALTER' => [$name, 'SCHEMA', 'ADD', '$.b', 'AS', 'b', 'TAG'],
            'FT.AGGREGATE' => [$name, '*'],
        ];

        foreach ($commands as $command => $arguments) {
            self::assertStringStartsWith('NOPERM', self::refusal($redis, $command, ...$arguments), $command);
            self::assertStringContainsString("'".$command."'", self::refusal($redis, $command, ...$arguments), 'the command itself is refused');
        }

        self::assertSame([1], $redis->rawCommand('FT.SEARCH', $name, '*', 'LIMIT', '0', '0', 'DIALECT', '2'), 'the search is not');
        self::assertSame([$name], IndexTestCase::indexesOf($this->admin, $this->prefix));
    }

    /**
     * A loading user that may not run FT.INFO at all is refused, not taken
     * to see no index of other fields: status says so, and drop drops
     * nothing.
     */
    public function testALoadingUserWithoutTheInfoCommandIsRefused(): void
    {
        $this->sessions(1);
        $admin = new RedisJsonSessionStore($this->admin, $this->prefix, 60);
        $old = new SessionIndex($admin, ['user_id' => IndexField::text('user_id')]);
        $old->create();
        $rules = array_values(array_diff(self::loaderRules($this->prefix), ['+ft.info']));
        self::assertCount(\count(self::loaderRules($this->prefix)) - 1, $rules, 'the documented rules name +ft.info');
        $index = $this->indexAs($this->user(...$rules));

        self::assertRefused($index->status(...), 'status without +ft.info', 'FT.INFO');

        (new SessionIndex($admin, self::fields()))->create();

        self::assertRefused($index->drop(...), 'drop without +ft.info', 'FT.INFO');
        self::assertRefused($index->dropOthers(...), 'dropOthers without +ft.info', 'FT.INFO');
        self::assertSame(self::sorted([$old->name(), $index->name()]), self::sorted(IndexTestCase::indexesOf($this->admin, $this->prefix)), 'nothing is dropped');
    }

    /**
     * A refusal quotes the user's name, which may be the code the server
     * opens its reply with when there is no index: it is a refusal all the
     * same, where a missing index would be none.
     */
    public function testARefusalQuotingTheCodeOfAMissingIndexIsNoMissingIndex(): void
    {
        $this->sessions(1);
        $made = new SessionIndex(new RedisJsonSessionStore($this->admin, $this->prefix, 60), self::fields());
        $made->create();
        $loader = self::loaderRules($this->prefix);

        $index = $this->indexAs($this->userNamed('SEARCH_INDEX_NOT_FOUND', ...array_values(array_diff($loader, ['+ft.info']))));
        self::assertRefused($index->status(...), 'status without +ft.info', 'FT.INFO');

        $index = $this->indexAs($this->userNamed('SEARCH_INDEX_NOT_FOUND', ...array_values(array_diff($loader, ['+ft.dropindex']))));
        self::assertRefused($index->drop(...), 'drop without +ft.dropindex', 'FT.DROPINDEX');

        $without = array_values(array_diff(self::applicationRules($this->prefix), self::searchLine()));
        $index = $this->indexAs($this->userNamed('SEARCH_INDEX_NOT_FOUND', ...$without));
        self::assertRefused(static fn (): int => $index->count('*'), 'a search without +ft.search', 'FT.SEARCH');

        self::assertSame([$made->name()], IndexTestCase::indexesOf($this->admin, $this->prefix), 'nothing is dropped');
    }

    /**
     * The same for the code of an index that is already there, which create
     * would take for one made meanwhile.
     */
    public function testARefusalQuotingTheCodeOfAnIndexThereIsNoIndexThere(): void
    {
        $this->sessions(1);
        $rules = array_values(array_diff(self::loaderRules($this->prefix), ['+ft.create']));
        $index = $this->indexAs($this->userNamed('SEARCH_INDEX_EXISTS', ...$rules));

        self::assertRefused($index->create(...), 'create without +ft.create', 'FT.CREATE');
        self::assertSame([], IndexTestCase::indexesOf($this->admin, $this->prefix));
    }

    /**
     * The loading user drops an index of the same name made from other
     * fields, as realtime-session:index:create does.
     */
    public function testTheLoadingUserReplacesAnIndexOfOtherFields(): void
    {
        $this->sessions(1);
        $user = $this->user(...self::loaderRules($this->prefix));
        $old = $this->indexAs($user);
        $old->create();
        $new = $this->indexAs($user, ['user_id' => IndexField::tag('user_id', true)]);

        self::assertTrue($new->create());
        $this->built($new);

        self::assertSame([$old->name()], $new->dropOthers());
        self::assertSame([$new->name()], IndexTestCase::indexesOf($this->admin, $this->prefix));
    }

    /**
     * The application's user without the line for searching cannot search.
     */
    public function testTheApplicationsUserSearchesOnlyWithTheSearchLine(): void
    {
        $this->sessions(1);
        (new SessionIndex(new RedisJsonSessionStore($this->admin, $this->prefix, 60), self::fields()))->create();
        $without = array_values(array_diff(self::applicationRules($this->prefix), self::searchLine()));

        self::assertRefused(fn (): int => $this->indexAs($this->user(...$without))->count('*'), 'a search without +ft.search');
    }

    /**
     * Another application's user, with the documented rules for its own
     * prefix, cannot search this one's index.
     */
    public function testAnotherApplicationsUserCannotSearchTheIndex(): void
    {
        $this->sessions(1);
        (new SessionIndex(new RedisJsonSessionStore($this->admin, $this->prefix, 60), self::fields()))->create();
        $other = $this->user(...self::applicationRules($this->prefix.'-shop'));

        self::assertRefused(fn (): int => $this->indexAs($other)->count('*'), 'a search of another prefix\'s index');
    }

    /**
     * Without the read rule for the prefix, the loading user cannot show or
     * drop the index.
     */
    public function testTheLoadingUserNeedsTheReadRuleOfThePrefix(): void
    {
        $rules = array_values(array_filter(self::loaderRules($this->prefix), static fn (string $rule): bool => !str_starts_with($rule, '%R~')));
        $index = $this->indexAs($this->user(...$rules));

        self::assertTrue($index->create());
        self::assertRefused($index->status(...), 'status without the read rule');
        self::assertRefused($index->drop(...), 'drop without the read rule');
    }

    /**
     * The indexes of the configured name over another application's sessions
     * are not this one's: one over keys the loading user may not read, which
     * the server does not show it, and one over keys it may read. Neither is
     * counted or dropped.
     */
    public function testAnotherApplicationsIndexOfTheSameNameIsLeftAlone(): void
    {
        $this->sessions(1);
        $name = $this->prefix.':sessions';
        $unread = $this->prefix.'-blog';

        try {
            $others = [];

            foreach ([$unread, $this->prefix.':blog'] as $prefix) {
                $store = new RedisJsonSessionStore($this->admin, $prefix, 60);
                $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'bob');
                $other = new SessionIndex($store, self::fields(), $name);
                self::assertTrue($other->create());
                $others[] = $other->name();
            }

            $user = $this->user(...self::loaderRules($this->prefix));
            $old = $this->indexAs($user, ['user_id' => IndexField::text('user_id')], $name);
            self::assertTrue($old->create());
            $index = $this->indexAs($user, name: $name);

            self::assertSame([$old->name()], $index->status()->others);
            self::assertTrue($index->create());
            self::assertSame([$old->name()], $this->built($index)->others);
            self::assertSame([$old->name()], $index->dropOthers());
            self::assertSame([$index->name()], $index->drop());
            self::assertSame(self::sorted($others), self::sorted(IndexTestCase::indexesOf($this->admin, $this->prefix)));
        } finally {
            Connection::sweep($this->admin, $unread.':*');
        }
    }

    /**
     * @return array<string, IndexField>
     */
    private static function fields(): array
    {
        return ['user_id' => IndexField::tag('user_id')];
    }

    /**
     * The ids of $count sessions of alice, sorted.
     *
     * @return list<string>
     */
    private function sessions(int $count): array
    {
        $store = new RedisJsonSessionStore($this->admin, $this->prefix, 60);
        $ids = [];

        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $id = bin2hex(random_bytes(16));
            $store->set($id, ['_sf2_attributes', 'user_id'], 'alice');
        }

        return self::sorted($ids);
    }

    /**
     * Makes a user on the admin server with the rules given; returns its name.
     */
    private function user(string ...$rules): string
    {
        return $this->userNamed('rs-test-'.bin2hex(random_bytes(6)), ...$rules);
    }

    /**
     * The same for a user of that name; one made before takes the rules
     * given in place of its own.
     */
    private function userNamed(string $name, string ...$rules): string
    {
        self::assertTrue($this->admin->rawCommand('ACL', 'SETUSER', $name, 'reset', 'on', '>'.self::PASSWORD, ...$rules));

        if (!\in_array($name, $this->users, true)) {
            $this->users[] = $name;
        }

        return $name;
    }

    /**
     * The index of the test's prefix, through a connection signed in as the
     * user.
     *
     * @param array<string, IndexField>|null $fields
     */
    private function indexAs(string $user, ?array $fields = null, ?string $name = null): SessionIndex
    {
        return new SessionIndex(new RedisJsonSessionStore($this->connectAs($user), $this->prefix, 60), $fields ?? self::fields(), $name);
    }

    /**
     * A connection to the admin server signed in as the user.
     */
    private function connectAs(string $user): \Redis
    {
        $redis = Connection::openAdmin();
        self::assertTrue($redis->auth([$user, self::PASSWORD]));

        return $redis;
    }

    /**
     * The server's words for refusing a command it was sent as it is.
     */
    private static function refusal(\Redis $redis, string $command, string ...$arguments): string
    {
        $redis->clearLastError();

        try {
            $reply = $redis->rawCommand($command, ...$arguments);
        } catch (\RedisException $e) {
            return $e->getMessage();
        }

        self::assertFalse($reply, $command.' went through');

        return (string) $redis->getLastError();
    }

    private function built(SessionIndex $index): IndexStatus
    {
        $deadline = hrtime(true) + 20_000_000_000;

        while (($status = $index->status())->building) {
            self::assertLessThan($deadline, hrtime(true), 'the index is built in time');
            usleep(5_000);
        }

        return $status;
    }

    /**
     * @param string|null $command the command the server refused, when it names it
     */
    private static function assertRefused(\Closure $call, string $what, ?string $command = null): void
    {
        try {
            $call();
            self::fail($what.' went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('NOPERM', $e->getMessage(), $what);

            if (null !== $command) {
                self::assertStringContainsString("'".$command."' command", $e->getMessage(), $what);
            }
        }
    }

    /**
     * The rules docs/server.md gives the application's user that searches,
     * for a store whose prefix is $prefix in place of shop-session.
     *
     * @return list<string>
     */
    private static function applicationRules(string $prefix): array
    {
        $found = preg_match('/^ACL SETUSER shop-sessions reset on >app-secret (.+)$/m', self::serverDoc(), $match);
        self::assertSame(1, $found, 'docs/server.md names the application\'s user');
        $rules = [...explode(' ', trim($match[1])), ...self::searchLine()];

        return array_map(static fn (string $rule): string => match ($rule) {
            '~shop-session:*' => '~'.$prefix.':*',
            '&'.RedisJsonSessionStore::CHANNEL_PREFIX.'shop-session:*' => '&'.RedisJsonSessionStore::CHANNEL_PREFIX.$prefix.':*',
            default => $rule,
        }, $rules);
    }

    /**
     * The rules docs/server.md adds to the application's user that searches.
     *
     * @return list<string>
     */
    private static function searchLine(): array
    {
        $found = preg_match('/^ACL SETUSER shop-sessions ((?!reset )[^\n]+)$/m', self::serverDoc(), $match);
        self::assertSame(1, $found, 'docs/server.md adds the search to the application\'s user');

        return explode(' ', trim($match[1]));
    }

    /**
     * The rules docs/server.md gives the user that loads the library and
     * makes the index, for a store whose prefix is $prefix in place of
     * shop-session.
     *
     * @return list<string>
     */
    private static function loaderRules(string $prefix): array
    {
        $doc = self::serverDoc();
        $found = preg_match('/^ACL SETUSER session-functions reset on >functions-secret (.+)$/m', $doc, $base);
        self::assertSame(1, $found, 'docs/server.md names the loading user');
        $found = preg_match('/^ACL SETUSER session-functions ((?!reset )[^\n]+)$/m', $doc, $index);
        self::assertSame(1, $found, 'docs/server.md adds the index to the loading user');
        $rules = [...explode(' ', trim($base[1])), ...explode(' ', trim($index[1]))];
        self::assertContains('%R~shop-session:*', $rules);

        return array_map(static fn (string $rule): string => '%R~shop-session:*' === $rule ? '%R~'.$prefix.':*' : $rule, $rules);
    }

    private static function serverDoc(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__, 2).'/docs/server.md'));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
