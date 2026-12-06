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
use Artigo\Session\Search\IndexNotReadyException;
use Artigo\Session\Search\IndexStatus;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\SpyRedis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The users docs/server.md describes, with the rules it gives them, on the
 * server of REDIS_ADMIN_DSN: the application's user searches and waits for
 * a build, and with the line for a server of this application alone makes
 * a missing index too; the loading user makes, inspects and drops the index
 * and does not search it.
 */
final class IndexAclTest extends TestCase
{
    private const PASSWORD = 'index-secret';

    /**
     * Sessions enough that a search right after the index is made finds part
     * of them.
     */
    private const SESSIONS = 3_000;

    /**
     * Sessions enough that the server takes a second or so to build the index.
     */
    private const BUILD_SESSIONS = 20_000;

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
     * The application's user runs the search and FT.INFO, and is refused
     * every other command of the search module, FT.CREATE among them, sent
     * as it is: none is refused by a check of the package's own. With the
     * line for a server of this application alone, it runs FT.CREATE too.
     */
    public function testTheApplicationsUserRunsNoOtherCommandOfTheIndex(): void
    {
        $this->sessions(1);
        $index = new SessionIndex(new RedisJsonSessionStore($this->admin, $this->prefix, 60), self::fields());
        $index->create();
        $name = $index->name();
        $made = $this->prefix.':index:made';
        $documented = $this->connectAs($this->user(...self::applicationRules($this->prefix)));
        $redis = $this->connectAs($this->user(...self::makingApplicationRules($this->prefix)));
        $making = [
            'FT.CREATE' => [$made, 'ON', 'JSON', 'PREFIX', '1', $this->prefix.':{', 'SCHEMA', '$.a', 'AS', 'a', 'TAG'],
        ];
        $others = [
            'FT.DROPINDEX' => [$name],
            'FT._LIST' => [],
            'FT.ALTER' => [$name, 'SCHEMA', 'ADD', '$.b', 'AS', 'b', 'TAG'],
            'FT.AGGREGATE' => [$name, '*'],
            'FT.ALIASADD' => [$this->prefix.':alias', $name],
            'FT.SYNUPDATE' => [$name, 'group', 'a'],
            'FT.DICTADD' => [$this->prefix.':dictionary', 'a'],
        ];

        foreach ([[$documented, [...$making, ...$others]], [$redis, $others]] as [$user, $commands]) {
            foreach ($commands as $command => $arguments) {
                self::assertStringStartsWith('NOPERM', self::refusal($user, $command, ...$arguments), $command);
                self::assertStringContainsString("'".$command."'", self::refusal($user, $command, ...$arguments), 'the command itself is refused');
            }
        }

        foreach ([$documented, $redis] as $user) {
            self::assertSame([1], $user->rawCommand('FT.SEARCH', $name, '*', 'LIMIT', '0', '0', 'DIALECT', '2'), 'the search is not');
            self::assertIsArray($user->rawCommand('FT.INFO', $name), 'nor FT.INFO');
        }

        self::assertSame([$name], IndexTestCase::indexesOf($this->admin, $this->prefix));
        self::assertTrue($redis->rawCommand('FT.CREATE', ...$making['FT.CREATE']));
        self::assertSame(self::sorted([$name, $made]), self::sorted(IndexTestCase::indexesOf($this->admin, $this->prefix)));
    }

    /**
     * With the line for a server of this application alone, the
     * application's user makes a missing index at its first search, waits
     * for its build and finds every session written before; showing and
     * dropping indexes stays the loading user's.
     */
    public function testWithTheMakingLineTheApplicationsUserMakesAMissingIndexAtItsFirstSearch(): void
    {
        $ids = IndexTestCase::plantSessions($this->admin, $this->prefix, self::SESSIONS);
        $application = $this->indexAs($this->user(...self::makingApplicationRules($this->prefix)), ['visits' => IndexField::numeric('visits', true)]);

        self::assertSame([$ids[self::SESSIONS - 1]], $application->ids('*', 1, self::SESSIONS - 1, 'visits'));

        self::assertSame(self::SESSIONS, $application->count('*'));
        self::assertSame([$application->name()], IndexTestCase::indexesOf($this->admin, $this->prefix));
        self::assertRefused($application->status(...), 'the application\'s user may not show the index', 'FT._LIST');
        self::assertRefused($application->drop(...), 'nor drop it', 'FT._LIST');
    }

    /**
     * With the documented line, a search of a missing index names the command
     * that makes it and makes none; once the loading user has made it, the
     * same user searches it.
     */
    public function testWithTheDocumentedLineASearchOfAMissingIndexNamesTheCommand(): void
    {
        $this->sessions(1);
        $index = $this->indexAs($this->user(...self::applicationRules($this->prefix)));
        $searches = [
            'count' => static fn (): int => $index->count('*'),
            'search' => static fn (): mixed => $index->search('*'),
            'ids' => static fn (): array => $index->ids('*'),
        ];

        foreach ($searches as $what => $search) {
            try {
                $search();
                self::fail($what.' went through');
            } catch (StoreException $e) {
                self::assertSame(\sprintf('The session index "%s" is missing, and this Redis user may not make it: run the command %s, or SessionIndex::create(), as the user that loads the function library.', $index->name(), SessionIndex::CREATE_COMMAND), $e->getMessage(), $what);
            }
        }

        self::assertSame([], IndexTestCase::indexesOf($this->admin, $this->prefix), 'no index was made');

        $loader = $this->indexAs($this->user(...self::loaderRules($this->prefix)));
        self::assertTrue($loader->create());
        $this->built($loader);

        self::assertSame(1, $index->count('*'));
    }

    /**
     * Without +ft.info, the application's user whose searches make the index
     * makes it and searches at once: FT.INFO is asked once, and refused, and
     * the search answers from the sessions the server has read so far.
     */
    public function testWithoutTheInfoCommandASearchMakesTheIndexAndDoesNotWait(): void
    {
        IndexTestCase::plantSessions($this->admin, $this->prefix, self::SESSIONS);
        $spy = Connection::openAdmin(new SpyRedis());
        self::assertTrue($spy->auth([$this->user(...self::withoutInfo($this->prefix)), self::PASSWORD]));
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['visits' => IndexField::numeric('visits', true)]);
        $started = hrtime(true);

        $found = $index->count('*');

        self::assertLessThanOrEqual(self::SESSIONS, $found);
        self::assertLessThan(IndexTestCase::buildWaitMs() / 2, (hrtime(true) - $started) / 1_000_000, 'without waiting');
        self::assertSame(['FT.INFO', 'FT.SEARCH', 'FT.CREATE', 'FT.SEARCH'], array_column($spy->commands, 0), 'asked once');
        self::assertSame([$index->name()], IndexTestCase::indexesOf($this->admin, $this->prefix));
        $spy->close();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function applicationUsers(): iterable
    {
        yield 'the documented line' => ['documented'];
        yield 'with the making line' => ['making'];
        yield 'without +ft.info' => ['without info'];
    }

    /**
     * While the build a deploy started runs, the application's user of the
     * documented line, and of the making line, waits until the server has
     * read every key, and counts every session; on a server with many other
     * keys in database 0 the build takes longer than the wait, and the
     * search throws instead. Without +ft.info the user is not told, and
     * counts at once from the sessions read so far: a count too low.
     */
    #[DataProvider('applicationUsers')]
    public function testASearchDuringTheBuildADeployStarted(string $user): void
    {
        IndexTestCase::plantSessions($this->admin, $this->prefix, self::BUILD_SESSIONS);
        $spy = Connection::openAdmin(new SpyRedis());
        $rules = match ($user) {
            'documented' => self::applicationRules($this->prefix),
            'making' => self::makingApplicationRules($this->prefix),
            default => self::withoutInfo($this->prefix),
        };
        self::assertTrue($spy->auth([$this->user(...$rules), self::PASSWORD]));
        $application = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), self::fields());
        self::assertTrue($this->indexAs($this->user(...self::loaderRules($this->prefix)))->create());
        $started = hrtime(true);

        if ('without info' === $user) {
            self::assertLessThan(self::BUILD_SESSIONS, $application->count('*'), 'part of the sessions');
            self::assertLessThan(IndexTestCase::buildWaitMs() / 2, (hrtime(true) - $started) / 1_000_000, 'without waiting');
            self::assertSame(['FT.INFO', 'FT.SEARCH'], array_column($spy->commands, 0));
            $spy->close();

            return;
        }

        try {
            self::assertSame(self::BUILD_SESSIONS, $application->count('*'));
        } catch (IndexNotReadyException $e) {
            self::assertTrue($e->building);
            self::assertGreaterThanOrEqual(IndexTestCase::buildWaitMs(), (hrtime(true) - $started) / 1_000_000);
        }

        self::assertGreaterThan(1, \count(array_keys(array_column($spy->commands, 0), 'FT.INFO')), 'it waited for the build');
        self::assertNotContains('FT.CREATE', array_column($spy->commands, 0));
        $spy->close();
    }

    /**
     * What docs/server.md says the making line lets the application's user
     * do: make an index over keys it may not read, which the server fills
     * all the same, and one under the name another application's search
     * reads, made before that application made its own: that search throws,
     * refused or naming the command, until that application's create() makes
     * it again. It drops no index by a command, and searches or shows none
     * over keys it may not read.
     */
    public function testWhatTheMakingCommandLetsTheApplicationsUserDo(): void
    {
        $blogPrefix = $this->prefix.'-blog';

        try {
            $blogStore = new RedisJsonSessionStore($this->admin, $blogPrefix, 60);

            for ($i = 0; $i < 3; ++$i) {
                $blogStore->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'bob');
            }

            $redis = $this->connectAs($this->user(...self::makingApplicationRules($this->prefix)));
            $foreign = $blogPrefix.':index:foreign';

            self::assertTrue($redis->rawCommand('FT.CREATE', $foreign, 'ON', 'JSON', 'PREFIX', '1', $blogPrefix.':{', 'SCHEMA', '$._sf2_attributes.user_id', 'AS', 'user_id', 'TAG'));

            self::assertSame(3, $this->builtSessions($foreign), 'the server fills it');
            self::assertStringContainsString('permissions to query the index', self::refusal($redis, 'FT.SEARCH', $foreign, '*'));
            self::assertStringContainsString('permissions to query the index', self::refusal($redis, 'FT.INFO', $foreign));
            self::assertStringContainsString("'FT.DROPINDEX' command", self::refusal($redis, 'FT.DROPINDEX', $foreign));

            $blog = new SessionIndex(new RedisJsonSessionStore($this->connectAs($this->user(...self::applicationRules($blogPrefix))), $blogPrefix, 60), self::fields());
            $query = '@user_id:'.SessionIndex::tag('bob');

            // the blog's index name, over keys the blog's user may not read
            self::assertTrue($redis->rawCommand('FT.CREATE', $blog->name(), 'ON', 'JSON', 'PREFIX', '1', $this->prefix.':{', 'SCHEMA', '$._sf2_attributes.user_id', 'AS', 'user_id', 'TAG'));
            self::assertRefused(static fn (): int => $blog->count($query), 'the blog\'s search throws');
            IndexTestCase::dropIndexesOf($this->admin, $blogPrefix);

            // over its sessions, leaving every one out
            self::assertTrue($redis->rawCommand('FT.CREATE', $blog->name(), 'ON', 'JSON', 'PREFIX', '1', $blogPrefix.':{', 'FILTER', '@user_id=="nobody"', 'SCHEMA', '$._sf2_attributes.user_id', 'AS', 'user_id', 'TAG'));

            self::assertSame(0, $this->builtSessions($blog->name()));

            try {
                $blog->count($query);
                self::fail('the blog\'s search read it');
            } catch (StoreException $e) {
                self::assertNotInstanceOf(IndexNotReadyException::class, $e);
                self::assertStringStartsWith(\sprintf('The session index "%s" was made otherwise: it leaves out keys by a filter; ', $blog->name()), $e->getMessage());
                self::assertStringContainsString(SessionIndex::CREATE_COMMAND, $e->getMessage());
            }

            $deploy = new SessionIndex($blogStore, self::fields());
            self::assertContains('it leaves out keys by a filter', $deploy->status()->differences);
            self::assertTrue($deploy->create());
            $this->built($deploy);
            self::assertSame(3, $blog->count($query), 'until the blog\'s create() makes it again');
        } finally {
            IndexTestCase::dropIndexesOf($this->admin, $blogPrefix);
            Connection::sweep($this->admin, $blogPrefix.':*');
        }
    }

    /**
     * Why the making line is for a server of this application alone: through
     * an index made TEMPORARY, the user deletes JSON documents and hashes its
     * key rule does not cover, which it may neither read nor delete itself,
     * once the index expires. A string stays. Every key reached is of the
     * test's own prefix.
     */
    public function testTheMakingLineLetsTheUserDeleteKeysItsKeyRuleDoesNotCover(): void
    {
        $blogPrefix = $this->prefix.'-blog';
        $documents = [$blogPrefix.':{a}', $blogPrefix.':{b}'];
        $hashes = [$blogPrefix.':hash:a', $blogPrefix.':hash:b'];
        $string = $blogPrefix.':string';

        try {
            foreach ($documents as $key) {
                self::assertTrue($this->admin->rawCommand('JSON.SET', $key, '$', '{"a":"v"}'));
            }

            foreach ($hashes as $key) {
                self::assertSame(1, $this->admin->hSet($key, 'a', 'v'));
            }

            self::assertTrue($this->admin->set($string, 'v'));
            $redis = $this->connectAs($this->user(...self::makingApplicationRules($this->prefix)));

            foreach ([...$documents, ...$hashes] as $key) {
                self::assertStringStartsWith('NOPERM', self::refusal($redis, 'DEL', $key), 'the user may not delete '.$key);
            }

            self::assertStringStartsWith('NOPERM', self::refusal($redis, 'JSON.GET', $documents[0]), 'nor read it');

            // gone after two seconds unsearched, over the test's own keys only
            self::assertTrue($redis->rawCommand('FT.CREATE', $blogPrefix.':index:documents', 'ON', 'JSON', 'PREFIX', '1', $blogPrefix.':{', 'TEMPORARY', '2', 'SCHEMA', '$.a', 'AS', 'a', 'TAG'));
            self::assertTrue($redis->rawCommand('FT.CREATE', $blogPrefix.':index:hashes', 'ON', 'HASH', 'PREFIX', '1', $blogPrefix.':hash:', 'TEMPORARY', '2', 'SCHEMA', 'a', 'TAG'));
            $deadline = hrtime(true) + 20_000_000_000;

            while (0 < $this->admin->exists(...$documents, ...$hashes)) {
                self::assertLessThan($deadline, hrtime(true), 'the server deletes them in time');
                usleep(50_000);
            }

            self::assertSame('v', $this->admin->get($string));
        } finally {
            IndexTestCase::dropIndexesOf($this->admin, $blogPrefix);
            Connection::sweep($this->admin, $blogPrefix.':*');
        }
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

        // nor does a search of the documented line take it for one made meanwhile
        $index = $this->indexAs($this->userNamed('SEARCH_INDEX_EXISTS', ...self::applicationRules($this->prefix)));

        try {
            $index->count('*');
            self::fail('the search went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('this Redis user may not make it', $e->getMessage());
        }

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
     * Waits, on the admin's word, until the index of that name has read the
     * keys it covers; answers how many it holds.
     */
    private function builtSessions(string $name): int
    {
        $deadline = hrtime(true) + 20_000_000_000;
        $literal = $this->admin->getOption(\Redis::OPT_REPLY_LITERAL);
        $this->admin->setOption(\Redis::OPT_REPLY_LITERAL, true);

        try {
            do {
                self::assertLessThan($deadline, hrtime(true), 'the index is built in time');
                usleep(5_000);
                $info = $this->admin->rawCommand('FT.INFO', $name);
                self::assertIsArray($info);
                $values = [];

                for ($i = 0; $i + 1 < \count($info); $i += 2) {
                    if (\is_string($info[$i])) {
                        $values[$info[$i]] = $info[$i + 1];
                    }
                }
            } while (0 !== ($values['indexing'] ?? null));
        } finally {
            $this->admin->setOption(\Redis::OPT_REPLY_LITERAL, $literal);
        }

        self::assertIsInt($values['num_docs'] ?? null);

        return $values['num_docs'];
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
     * The rules of the application's user whose searches make the index, on
     * a server of this application alone: the documented ones and the line
     * docs/server.md adds for that.
     *
     * @return list<string>
     */
    private static function makingApplicationRules(string $prefix): array
    {
        return [...self::applicationRules($prefix), ...self::makingLine()];
    }

    /**
     * The rules docs/server.md adds to the application's user that searches:
     * the search and FT.INFO, and not the command that makes an index.
     *
     * @return list<string>
     */
    private static function searchLine(): array
    {
        $line = self::addedLines()[0];
        self::assertNotContains('+ft.create', $line, 'the documented line makes no index');

        return $line;
    }

    /**
     * The rules docs/server.md adds for the searches to make the index.
     *
     * @return list<string>
     */
    private static function makingLine(): array
    {
        $line = self::addedLines()[1];
        self::assertSame(['+ft.create'], $line);

        return $line;
    }

    /**
     * The lines docs/server.md adds to the application's user, in order: the
     * one for searching, then the one for a search to make the index.
     *
     * @return array{list<string>, list<string>}
     */
    private static function addedLines(): array
    {
        preg_match_all('/^ACL SETUSER shop-sessions ((?!reset )[^\n]+)$/m', self::serverDoc(), $matches);
        self::assertCount(2, $matches[1], 'docs/server.md adds two lines to the application\'s user');

        return [explode(' ', trim($matches[1][0])), explode(' ', trim($matches[1][1]))];
    }

    /**
     * The rules of the application's user whose searches make the index but
     * +ft.info.
     *
     * @return list<string>
     */
    private static function withoutInfo(string $prefix): array
    {
        $rules = array_values(array_diff(self::makingApplicationRules($prefix), ['+ft.info']));
        self::assertCount(\count(self::makingApplicationRules($prefix)) - 1, $rules, 'the documented line names +ft.info');

        return $rules;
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
