<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Bundle\Command\CreateIndexCommand;
use Artigo\Session\Bundle\Command\IndexStatusCommand;
use Artigo\Session\RealtimeSession;
use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\IndexNotReadyException;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Search\IndexTestCase;
use Artigo\Session\Tests\Store\SpyRedis;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The session index through the framework: the configuration, the service,
 * the commands and a search, as the README shows them.
 */
final class IndexAppTest extends AppTestCase
{
    /**
     * The README's configuration, as the index variant of the test
     * application runs it: Kernel::README_INDEX.
     */
    private const README_CONFIG = <<<'YAML'
        # config/packages/realtime_session.yaml
        realtime_session:
            dsn: '%env(SESSION_REDIS_DSN)%'
            index:
                fields:
                    user_id: { path: user_id }
                    last_used: { sortable: true }

        YAML;

    /**
     * The README's fields for its further queries.
     */
    private const README_FIELDS = <<<'YAML'
        realtime_session:
            index:
                fields:
                    user_id: { path: user_id }
                    name: { path: [profile, name], type: text }
                    amount: { path: [price, amount], type: numeric }
                    visits: { path: visits, type: numeric, sortable: true }
                    last_used: { sortable: true }

        YAML;

    /**
     * The README's fields for its further queries, as the test application
     * takes them.
     */
    private const MORE_FIELDS = [
        'user_id' => ['path' => 'user_id'],
        'name' => ['path' => ['profile', 'name'], 'type' => 'text'],
        'amount' => ['path' => ['price', 'amount'], 'type' => 'numeric'],
        'visits' => ['path' => 'visits', 'type' => 'numeric', 'sortable' => true],
        'last_used' => ['sortable' => true],
    ];

    private const USES = "use Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener;\nuse Symfony\\Component\\Security\\Http\\Event\\LoginSuccessEvent;\n\n";

    /**
     * Other users' sessions, enough that the server takes a second or so to
     * build the index, and alice's, more than three pages of the README's.
     */
    private const OTHER_SESSIONS = 20_000;

    private const ALICES_SESSIONS = 350;

    protected function setUp(): void
    {
        parent::setUp();

        IndexTestCase::requireSearch($this->redis);
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            IndexTestCase::dropIndexesOf($this->redis, $this->prefix);
        }

        parent::tearDown();
    }

    public function testWithoutAnIndexThereIsNoIndexNorItsCommands(): void
    {
        $container = (new Kernel('test', true))->processedContainer();

        self::assertFalse($container->has('realtime_session.index'));
        self::assertFalse($container->has(SessionIndex::class));

        $application = new Application(new Kernel('prod', false));

        foreach (['create', 'drop', 'status'] as $command) {
            self::assertFalse($application->has('realtime-session:index:'.$command));
        }
    }

    public function testTheIndexIsAServiceOfTheConfiguredStore(): void
    {
        $container = (new Kernel('index', true))->processedContainer();

        self::assertSame('realtime_session.index', (string) $container->getAlias(SessionIndex::class));
        $definition = $container->getDefinition('realtime_session.index');
        $store = $definition->getArgument(0);
        self::assertInstanceOf(Reference::class, $store);
        self::assertSame('realtime_session.store', (string) $store);
        self::assertSame(['user_id' => ['tag', ['user_id', false]], 'last_used' => ['lastUsed', [true]]], self::fields($definition));
        self::assertNull($definition->getArgument(2));
        self::assertTrue($container->has('realtime_session.command.index_create'));
    }

    /**
     * Each field's type, path and sorting, and the index's name, as
     * configured.
     */
    public function testTheConfigurationReachesTheIndex(): void
    {
        $index = [
            'name' => 'shop:sessions',
            'fields' => [
                'name' => ['path' => ['profile', 'name'], 'type' => 'text', 'sortable' => true],
                'visits' => ['path' => 'visits', 'type' => 'numeric'],
                'created' => ['type' => 'numeric', 'sortable' => true],
            ],
        ];
        $container = (new Kernel('index', true, ['realtime_session' => ['index' => $index]]))->processedContainer();
        $definition = $container->getDefinition('realtime_session.index');

        self::assertSame('shop:sessions', $definition->getArgument(2));
        self::assertSame([
            'user_id' => ['tag', ['user_id', false]],
            'last_used' => ['lastUsed', [true]],
            'name' => ['text', [['profile', 'name'], true]],
            'visits' => ['numeric', ['visits', false]],
            'created' => ['created', [true]],
        ], self::fields($definition));
    }

    /**
     * The README's example from login to the end of alice's sessions: the
     * listener and the configuration are the test application's, letter for
     * letter, and each statement of the admin's code runs as written, its
     * answer the one its comment shows.
     */
    public function testTheReadmesExampleFindsAUsersSessionsAndEndsThem(): void
    {
        $blocks = self::readmeBlocks();
        self::assertSame(self::README_CONFIG, $blocks['yaml'][0] ?? null, 'the configuration the README shows');
        self::assertSame(['fields' => ['user_id' => ['path' => 'user_id'], 'last_used' => ['sortable' => true]]], Kernel::README_INDEX);
        $listener = strstr(str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/StoreUserId.php')), '#[AsEventListener');
        self::assertIsString($listener);
        self::assertSame(self::USES.$listener, $blocks['php'][0] ?? null, 'the listener the README shows');

        $browser = $this->browser('index');
        $first = $this->login($browser, 'alice');
        $browser->getCookieJar()->clear();
        $second = $this->login($browser, 'alice');
        $browser->getCookieJar()->clear();
        $bob = $this->login($browser, 'bob');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotNull($bob);
        $attributes = $this->document($first)['_sf2_attributes'] ?? null;
        self::assertIsArray($attributes);
        self::assertSame('alice', $attributes['user_id'] ?? null, 'written at login');

        $create = $this->command('realtime-session:index:create');
        self::assertSame(0, $create->execute([]));

        $container = static::getContainer();
        $index = $container->get(SessionIndex::class);
        $store = $container->get(SessionStoreInterface::class);
        self::assertInstanceOf(SessionIndex::class, $index);
        self::assertInstanceOf(SessionStoreInterface::class, $store);
        $userId = 'alice';
        $example = self::example($blocks['php'][1] ?? '');
        $answers = [];

        foreach ($example as $line) {
            // what it assigns stays for the next one
            $answers[] = eval(self::answering($line['statement']));
        }

        $commented = array_filter($example, static fn (array $line): bool => null !== $line['comment']);
        self::assertSame([1, 3, 5], array_keys($commented), 'the statements whose answer the README shows');

        foreach ($commented as $position => $line) {
            self::assertSame(eval('return '.$line['comment'].';'), $answers[$position], $line['statement']);
        }

        self::assertSame([2, 'alice', 0], [$answers[1], $answers[3], $answers[5]]);

        foreach ([$first, $second] as $ended) {
            self::sendId($browser, $ended);
            $browser->request('GET', '/private');
            self::assertSame(302, $browser->getResponse()->getStatusCode(), 'alice is signed out');
        }

        self::sendId($browser, $bob);
        $browser->request('GET', '/private');
        self::assertSame(200, $browser->getResponse()->getStatusCode(), 'bob is still signed in');
    }

    /**
     * The README's code for alice's sessions, as written, where she has more
     * of them than one page of ids holds, and no command made the index: its
     * first search makes it, every one of her sessions is ended, bob's stays.
     */
    public function testTheReadmesEndingEndsMoreSessionsThanAPage(): void
    {
        static::bootKernel(['environment' => 'index']);
        $container = static::getContainer();
        $index = $container->get(SessionIndex::class);
        $store = $container->get(SessionStoreInterface::class);
        self::assertInstanceOf(SessionIndex::class, $index);
        self::assertInstanceOf(RedisJsonSessionStore::class, $store);

        for ($i = 0; $i < 150; ++$i) {
            $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        }

        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'bob');
        self::assertSame([], IndexTestCase::indexesOf($this->redis, $this->prefix), 'no index yet');
        $userId = 'alice';
        $example = self::example(self::readmeBlocks()['php'][1] ?? '');
        self::assertStringContainsString('limit: 100', $example[4]['statement'] ?? '', 'a page holds fewer than alice has');
        $answers = [];

        foreach ($example as $line) {
            // what it assigns stays for the next one
            $answers[] = eval(self::answering($line['statement']));
        }

        self::assertSame([150, 0], [$answers[1], $answers[5]]);
        self::assertSame(1, $index->count('@user_id:'.SessionIndex::tag('bob')));
        self::assertTrue($index->status()->isReady());
    }

    /**
     * The README's ending while another request's build of the index runs,
     * over many more sessions than alice's: its first count waits for the
     * build, and the loop ends every one of her sessions; or that count
     * throws, and none is ended. It never stops with some of them left.
     */
    public function testTheReadmesEndingDuringABuildEndsEverySessionOrNone(): void
    {
        static::bootKernel(['environment' => 'index']);
        $container = static::getContainer();
        $index = $container->get(SessionIndex::class);
        $store = $container->get(SessionStoreInterface::class);
        self::assertInstanceOf(SessionIndex::class, $index);
        self::assertInstanceOf(RedisJsonSessionStore::class, $store);
        IndexTestCase::plantSessions($this->redis, $this->prefix, self::OTHER_SESSIONS);
        $keys = [];

        for ($i = 0; $i < self::ALICES_SESSIONS; ++$i) {
            $id = bin2hex(random_bytes(16));
            $store->set($id, ['_sf2_attributes', 'user_id'], 'alice');
            $keys[] = $this->prefix.':{'.$id.'}';
        }

        self::assertTrue($index->create(), 'another request makes the index');
        $userId = 'alice';
        $example = self::example(self::readmeBlocks()['php'][1] ?? '');
        $answers = [];

        try {
            foreach ($example as $line) {
                // what it assigns stays for the next one
                $answers[] = eval(self::answering($line['statement']));
            }

            self::assertSame([self::ALICES_SESSIONS, 0], [$answers[1], $answers[5]]);
            self::assertSame(0, $this->redis->exists(...$keys), 'every session of alice is ended');
        } catch (IndexNotReadyException $e) {
            self::assertTrue($e->building);
            self::assertCount(1, $answers, 'the first count threw');
            self::assertSame(self::ALICES_SESSIONS, $this->redis->exists(...$keys), 'none is ended');
        }
    }

    /**
     * The README's further queries, on an index of the fields it shows and
     * the sessions it names: each statement runs as written, its answer the
     * one its comment shows.
     */
    public function testTheReadmesFurtherQueriesFindWhatTheirCommentsShow(): void
    {
        $blocks = self::readmeBlocks();
        self::assertSame(self::README_FIELDS, $blocks['yaml'][1] ?? null, 'the fields the README shows');
        static::bootKernel(['environment' => 'index', 'overrides' => ['realtime_session' => ['index' => ['fields' => self::MORE_FIELDS]]]]);
        $container = static::getContainer();
        $index = $container->get(SessionIndex::class);
        $store = $container->get(SessionStoreInterface::class);
        self::assertInstanceOf(SessionIndex::class, $index);
        self::assertInstanceOf(SessionStoreInterface::class, $store);

        foreach ([['alice', 'Alice Smith', new Money(1999, 'EUR'), 12], ['bob', 'Bob Stone', new Money(500, 'EUR'), 7], ['carol', 'Carol Smith', null, 1]] as [$user, $name, $price, $visits]) {
            $session = new RealtimeSession(new RealtimeSessionStorage($store));
            $session->set('user_id', $user);
            $session->update(['profile', 'name'], static fn (): string => $name);
            $session->set('visits', $visits);

            if (null !== $price) {
                $session->set('price', $price);
            }

            $session->save();
        }

        self::assertTrue($index->create());

        while ($index->status()->building) {
            usleep(5_000);
        }

        $example = self::example($blocks['php'][2] ?? '');
        $answers = [];

        foreach ($example as $line) {
            // what it assigns stays for the next one
            $answers[] = eval(self::answering($line['statement']));
        }

        $commented = array_filter($example, static fn (array $line): bool => null !== $line['comment']);
        self::assertSame([0, 1, 2, 3, 5, 6, 7], array_keys($commented), 'the statements whose answer the README shows');

        foreach ($commented as $position => $line) {
            self::assertSame(eval('return '.$line['comment'].';'), $answers[$position], $line['statement']);
        }
    }

    /**
     * The README's listener writes the user at a login of the main firewall
     * only: the stateless one signs in on every request, and starts no
     * session.
     */
    public function testARequestToTheStatelessFirewallStartsNoSession(): void
    {
        $browser = $this->browser('index');

        for ($request = 0; $request < 3; ++$request) {
            $browser->request('GET', '/api/whoami', server: ['PHP_AUTH_USER' => 'alice', 'PHP_AUTH_PW' => Kernel::USERS['alice']]);
            self::assertSame(200, $browser->getResponse()->getStatusCode());
            self::assertSame('api user: alice', $browser->getResponse()->getContent());
        }

        self::assertNull($this->sessionId($browser));
        self::assertSame([], $this->keys());
    }

    public function testStatusSaysWhetherTheIndexIsThere(): void
    {
        $status = $this->command('realtime-session:index:status');
        $name = '/'.preg_quote($this->prefix.':index:', '/').'[0-9a-f]{12}/';

        self::assertSame(IndexStatusCommand::MISSING, $status->execute([]));
        self::assertMatchesRegularExpression('/^Missing: '.trim($name, '/').'\r?$/m', $status->getDisplay());

        $create = $this->command('realtime-session:index:create');
        self::assertSame(0, $create->execute([]));
        self::assertMatchesRegularExpression('/^Created: '.trim($name, '/').'\r?$/m', $create->getDisplay());
        self::assertMatchesRegularExpression('/^Ready: 0 sessions\r?$/m', $create->getDisplay());

        self::assertSame(0, $status->execute([]));
        self::assertMatchesRegularExpression('/^Ready: '.trim($name, '/').'\r?$/m', $status->getDisplay());
        self::assertMatchesRegularExpression('/^Sessions: 0\r?$/m', $status->getDisplay());

        self::assertSame(0, $create->execute([]));
        self::assertMatchesRegularExpression('/^Exists: '.trim($name, '/').'\r?$/m', $create->getDisplay());
    }

    /**
     * create waits while the server reads the sessions there are: here the
     * server says three times that it is still reading. It says how far it
     * has read with -v only.
     */
    public function testCreateWaitsUntilTheIndexIsBuilt(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        $reads = 0;
        $building = static function (array $flat) use (&$building): array {
            foreach ($flat as $i => $value) {
                if (\is_array($value)) {
                    $flat[$i] = $building($value);
                } elseif ('indexing' === $value) {
                    $flat[$i + 1] = 1;
                } elseif ('percent_indexed' === $value) {
                    $flat[$i + 1] = '0.5';
                }
            }

            return $flat;
        };
        $spy->answer = static function (string $command, mixed $reply) use (&$reads, $building): mixed {
            if ('FT.INFO' !== $command || !\is_array($reply)) {
                return $reply;
            }

            return ++$reads <= 3 ? $building($reply) : $reply;
        };
        $create = new CommandTester(new CreateIndexCommand(static fn (): SessionIndex => $index));

        try {
            self::assertSame(0, $create->execute([]));
            self::assertGreaterThanOrEqual(4, $reads, 'asked again until it was built');
            self::assertStringNotContainsString('Indexed', $create->getDisplay());
            self::assertMatchesRegularExpression('/^Ready: 0 sessions\r?$/m', $create->getDisplay());

            // the index is there now; the server says again that it reads
            $reads = 0;
            self::assertSame(0, $create->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        } finally {
            $spy->answer = null;
        }

        self::assertGreaterThanOrEqual(4, $reads, 'asked again until it was built');
        self::assertMatchesRegularExpression('/^Indexed: 50%\r?$/m', $create->getDisplay());
        self::assertMatchesRegularExpression('/^Ready: 0 sessions\r?$/m', $create->getDisplay());
    }

    /**
     * status says how far the server has read while it builds the index:
     * here it says it has read half of the sessions.
     */
    public function testStatusSaysHowFarTheBuildHasRead(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        $index->create();
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
            ? self::info($reply, ['indexing' => 1, 'percent_indexed' => '0.5'])
            : $reply;
        $status = new CommandTester(new IndexStatusCommand(static fn (): SessionIndex => $index));

        try {
            self::assertSame(0, $status->execute([]));
            $building = $index->status();
            self::assertTrue($building->building);
            self::assertFalse($building->isReady(), 'an index still reading is not ready');
        } finally {
            $spy->answer = null;
        }

        self::assertMatchesRegularExpression('/^Building, 50% read: '.preg_quote($index->name(), '/').'\r?$/m', $status->getDisplay());
    }

    /**
     * A build the server stopped: create fails and drops no other index,
     * status says so, and create, run again, makes the index again. Here
     * the server says it ran out of memory, and that it reads on.
     */
    public function testABuildTheServerStoppedFailsAndDropsNoOtherIndex(): void
    {
        $old = new SessionIndex(new RedisJsonSessionStore($this->redis, $this->prefix, 60), ['user_id' => IndexField::text('user_id')]);
        $old->create();
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        // the reads of the index's own state that say it stopped: more than
        // the test makes, and few enough that a command that waits on a
        // stopped build ends
        $stops = 20;
        $spy->answer = static function (string $command, mixed $reply) use (&$stops, $index): mixed {
            if ('FT.INFO' !== $command || !\is_array($reply) || $index->name() !== ($reply[1] ?? null) || $stops < 1) {
                return $reply;
            }

            --$stops;

            return self::info($reply, ['indexing' => 1, 'percent_indexed' => '0.25', 'background indexing status' => 'OOM failure']);
        };
        $create = new CommandTester(new CreateIndexCommand(static fn (): SessionIndex => $index));
        $status = new CommandTester(new IndexStatusCommand(static fn (): SessionIndex => $index));

        try {
            self::assertSame(1, $create->execute([]));
            self::assertMatchesRegularExpression('/^Created: '.preg_quote($index->name(), '/').'\r?$/m', $create->getDisplay());
            self::assertStringContainsString('The server stopped building the index after 0 sessions (OOM failure): '.$index->name(), $create->getDisplay());
            self::assertStringContainsString('No other index was dropped.', $create->getDisplay());
            self::assertStringNotContainsString('Ready', $create->getDisplay());
            self::assertSame(self::sorted([$index->name(), $old->name()]), self::sorted(IndexTestCase::indexesOf($this->redis, $this->prefix)));

            $state = $index->status();
            self::assertSame('OOM failure', $state->buildFailure);
            self::assertFalse($state->building);
            self::assertFalse($state->isReady());

            self::assertSame(IndexStatusCommand::STOPPED, $status->execute([]));
            self::assertMatchesRegularExpression('/^Stopped: '.preg_quote($index->name(), '/').'\r?$/m', $status->getDisplay());
            self::assertStringContainsString('the server stopped building it after 0 sessions (OOM failure); realtime-session:index:create makes it again', $status->getDisplay());

            self::assertSame(0, $create->execute(['--dry-run' => true]));
            self::assertMatchesRegularExpression('/^Would drop and create again: '.preg_quote($index->name(), '/').', as the server stopped building it \(OOM failure\)\r?$/m', $create->getDisplay());

            // the server has room again: create makes the index anew
            $stops = 1;
            self::assertSame(0, $create->execute([]));
        } finally {
            $spy->answer = null;
        }

        self::assertMatchesRegularExpression('/^Created: '.preg_quote($index->name(), '/').'\r?$/m', $create->getDisplay());
        self::assertStringContainsString('Dropped: '.$old->name(), $create->getDisplay());
        self::assertTrue($index->status()->isReady());
        self::assertSame([$index->name()], IndexTestCase::indexesOf($this->redis, $this->prefix));
    }

    /**
     * An index dropped while it is built, by another deploy say: create
     * fails and drops no other index.
     */
    public function testAnIndexDroppedWhileItIsBuiltFailsCreate(): void
    {
        $old = new SessionIndex(new RedisJsonSessionStore($this->redis, $this->prefix, 60), ['user_id' => IndexField::text('user_id')]);
        $old->create();
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        $made = false;
        $spy->before = function (string $command, mixed ...$arguments) use (&$made, $spy, $index): void {
            if ('FT.CREATE' === $command) {
                $made = true;
            } elseif ($made && 'FT.INFO' === $command && [$index->name()] === $arguments) {
                $spy->before = null;
                $this->redis->rawCommand('FT.DROPINDEX', $index->name());
            }
        };
        $create = new CommandTester(new CreateIndexCommand(static fn (): SessionIndex => $index));

        self::assertSame(1, $create->execute([]));

        self::assertNull($spy->before, 'the index was dropped while it was built');
        self::assertStringContainsString('Dropped while it was being built: '.$index->name(), $create->getDisplay());
        self::assertSame([$old->name()], IndexTestCase::indexesOf($this->redis, $this->prefix));
    }

    /**
     * An index of the name made otherwise while it is built, by another
     * deploy say: create fails, says how it differs, and drops no other
     * index; run again, it makes the index again.
     */
    public function testAnIndexMadeOtherwiseWhileItIsBuiltFailsCreate(): void
    {
        $old = new SessionIndex(new RedisJsonSessionStore($this->redis, $this->prefix, 60), ['user_id' => IndexField::text('user_id')]);
        $old->create();
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex(new RedisJsonSessionStore($spy, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        $made = false;
        $spy->before = function (string $command, mixed ...$arguments) use (&$made, $spy, $index): void {
            if ('FT.CREATE' === $command) {
                $made = true;
            } elseif ($made && 'FT.INFO' === $command && [$index->name()] === $arguments) {
                $spy->before = null;
                $this->redis->rawCommand('FT.DROPINDEX', $index->name());
                self::assertTrue($this->redis->rawCommand('FT.CREATE', $index->name(), 'ON', 'HASH', 'PREFIX', '1', $this->prefix.':hand:', 'SCHEMA', 'user_id', 'TAG'));
            }
        };
        $create = new CommandTester(new CreateIndexCommand(static fn (): SessionIndex => $index));

        self::assertSame(1, $create->execute([]));

        self::assertNull($spy->before, 'the index was made otherwise while it was built');
        self::assertStringContainsString('The index there is not the configured one: '.$index->name().', as it indexes other keys than JSON documents', $create->getDisplay());
        self::assertStringContainsString('No other index was dropped.', $create->getDisplay());
        self::assertStringNotContainsString('Ready', $create->getDisplay());
        self::assertSame(self::sorted([$index->name(), $old->name()]), self::sorted(IndexTestCase::indexesOf($this->redis, $this->prefix)));

        self::assertSame(0, $create->execute([]));
        self::assertStringContainsString('Dropped: '.$old->name(), $create->getDisplay());
        self::assertTrue($index->status()->isReady());
    }

    /**
     * status of a ready index lists the indexes of the same name made from
     * other fields, which create drops.
     */
    public function testStatusOfAReadyIndexListsTheIndexesOfOtherFields(): void
    {
        self::assertSame(0, $this->command('realtime-session:index:create')->execute([]));
        $old = new SessionIndex(new RedisJsonSessionStore($this->redis, $this->prefix, 60), ['other' => IndexField::tag('other')]);
        $old->create();
        $status = $this->command('realtime-session:index:status');

        self::assertSame(0, $status->execute([]));

        self::assertMatchesRegularExpression('/^Ready: /m', $status->getDisplay());
        self::assertMatchesRegularExpression('/^Made from other fields, dropped by realtime-session:index:create: '.preg_quote($old->name(), '/').'\r?$/m', $status->getDisplay());
    }

    /**
     * Sessions the index leaves out, for a value of another type than its
     * field: create and status count them.
     */
    public function testCreateAndStatusCountTheSessionsLeftOut(): void
    {
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60);
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 42);
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $leftOut = '/^Left out \d+ times: a session whose value has another type than its field \(.+\)\r?$/m';

        $create = $this->command('realtime-session:index:create');
        self::assertSame(0, $create->execute([]));
        self::assertMatchesRegularExpression('/^Ready: 1 sessions\r?$/m', $create->getDisplay());
        self::assertMatchesRegularExpression($leftOut, $create->getDisplay());

        $status = $this->command('realtime-session:index:status');
        self::assertSame(0, $status->execute([]));
        self::assertMatchesRegularExpression('/^Sessions: 1\r?$/m', $status->getDisplay());
        self::assertMatchesRegularExpression($leftOut, $status->getDisplay());
    }

    public function testADryRunSaysWhatItWouldDoAndDoesNothing(): void
    {
        $create = $this->command('realtime-session:index:create');

        self::assertSame(0, $create->execute(['--dry-run' => true]));

        self::assertMatchesRegularExpression('/^Would create: '.preg_quote($this->prefix.':index:', '/').'[0-9a-f]{12}\r?$/m', $create->getDisplay());
        self::assertSame([], IndexTestCase::indexesOf($this->redis, $this->prefix));
    }

    /**
     * Other fields make another index: status says the one there differs,
     * and create makes the new one and drops the old once it is built.
     */
    public function testOtherFieldsMakeTheIndexDifferUntilCreateReplacesIt(): void
    {
        self::assertSame(0, $this->command('realtime-session:index:create')->execute([]));
        [$old] = IndexTestCase::indexesOf($this->redis, $this->prefix);
        $overrides = ['realtime_session' => ['index' => ['fields' => ['created' => []]]]];
        $status = $this->command('realtime-session:index:status', $overrides);

        self::assertSame(IndexStatusCommand::DIFFERS, $status->execute([]));
        self::assertStringContainsString('Made from other fields: '.$old, $status->getDisplay());

        $create = $this->command('realtime-session:index:create', $overrides);
        self::assertSame(0, $create->execute(['--dry-run' => true]));
        self::assertStringContainsString('Would drop once it is built: '.$old, $create->getDisplay());
        self::assertSame([$old], IndexTestCase::indexesOf($this->redis, $this->prefix));

        self::assertSame(0, $create->execute([]));

        self::assertStringContainsString('Dropped: '.$old, $create->getDisplay());
        [$new] = IndexTestCase::indexesOf($this->redis, $this->prefix);
        self::assertNotSame($old, $new);
        self::assertSame(0, $status->execute([]));
        // the old fields' index is gone, and the one there is of other fields
        self::assertSame(IndexStatusCommand::DIFFERS, $this->command('realtime-session:index:status')->execute([]));
    }

    /**
     * An index of the configured name made otherwise: status says how it
     * differs, and create makes it again.
     */
    public function testAnIndexOfTheNameMadeOtherwiseDiffersUntilCreateMakesItAgain(): void
    {
        $status = $this->command('realtime-session:index:status');
        self::assertSame(IndexStatusCommand::MISSING, $status->execute([]));
        $found = preg_match('/^Missing: (\S+)\r?$/m', $status->getDisplay(), $missing);
        self::assertSame(1, $found);
        $made = $this->redis->rawCommand('FT.CREATE', $missing[1], 'ON', 'HASH', 'PREFIX', '1', $this->prefix.':hand:', 'SCHEMA', 'user_id', 'TAG');
        self::assertTrue($made);

        self::assertSame(IndexStatusCommand::DIFFERS, $status->execute([]));
        self::assertMatchesRegularExpression('/^Differs: '.preg_quote($missing[1], '/').'\r?$/m', $status->getDisplay());
        self::assertMatchesRegularExpression('/^  it indexes other keys than JSON documents\r?$/m', $status->getDisplay());

        $create = $this->command('realtime-session:index:create');
        self::assertSame(0, $create->execute(['--dry-run' => true]));
        self::assertMatchesRegularExpression('/^Would drop and create again: '.preg_quote($missing[1], '/').', as it indexes other keys than JSON documents; /m', $create->getDisplay());
        self::assertSame([$missing[1]], IndexTestCase::indexesOf($this->redis, $this->prefix));

        self::assertSame(0, $create->execute([]));
        self::assertMatchesRegularExpression('/^Created: '.preg_quote($missing[1], '/').'\r?$/m', $create->getDisplay());
        self::assertSame(0, $status->execute([]));
    }

    public function testDropDropsTheIndexAndKeepsTheSessions(): void
    {
        $browser = $this->browser('index');
        $id = $this->login($browser, 'alice');
        self::assertNotNull($id);
        self::assertSame(0, $this->command('realtime-session:index:create')->execute([]));
        [$name] = IndexTestCase::indexesOf($this->redis, $this->prefix);
        $drop = $this->command('realtime-session:index:drop');

        self::assertSame(0, $drop->execute([]));

        self::assertSame('Dropped: '.$name, trim($drop->getDisplay()));
        self::assertSame([], IndexTestCase::indexesOf($this->redis, $this->prefix));
        $browser->request('GET', '/private');
        self::assertSame(200, $browser->getResponse()->getStatusCode(), 'the session stays');

        self::assertSame(0, $drop->execute([]));
        self::assertSame('Missing: '.$name, trim($drop->getDisplay()));
    }

    /**
     * --dsn names the connection the commands act through, in place of the
     * configured one.
     */
    public function testTheDsnOptionNamesTheConnection(): void
    {
        foreach (['create', 'status', 'drop'] as $command) {
            try {
                $this->command('realtime-session:index:'.$command)->execute(['--dsn' => 'redis://127.0.0.1:9?timeout=0.2']);
                self::fail('the command went through the configured connection');
            } catch (StoreException $e) {
                self::assertStringContainsString('could not be reached', $e->getMessage());
            }
        }

        self::assertSame(0, $this->command('realtime-session:index:create')->execute(['--dsn' => Connection::dsn()]));
        self::assertCount(1, IndexTestCase::indexesOf($this->redis, $this->prefix));
        // an empty one names none: the configured connection
        self::assertSame(0, $this->command('realtime-session:index:status')->execute(['--dsn' => '']));
    }

    /**
     * FT.INFO's reply with the values of these names, wherever it holds them,
     * in place of the server's.
     *
     * @param array<mixed>         $reply
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    private static function info(array $reply, array $values): array
    {
        $found = [];
        $set = static function (array $flat) use (&$set, &$found, $values): array {
            foreach ($flat as $i => $value) {
                if (\is_array($value)) {
                    $flat[$i] = $set($value);
                } elseif (\is_string($value) && \is_int($i) && \array_key_exists($value, $values)) {
                    $flat[$i + 1] = $values[$value];
                    $found[$value] = true;
                }
            }

            return $flat;
        };
        $reply = $set($reply);
        self::assertEqualsCanonicalizing(array_keys($values), array_keys($found), 'the reply holds every value');

        return $reply;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @param array<string, array<mixed>> $overrides
     */
    private function command(string $name, array $overrides = []): CommandTester
    {
        $application = new Application(new Kernel('index', false, $overrides));

        return new CommandTester($application->find($name));
    }

    /**
     * Each field of the index's definition: the IndexField factory that makes
     * it and the arguments it takes.
     *
     * @return array<string, array{string, array<mixed>}>
     */
    private static function fields(Definition $index): array
    {
        $fields = $index->getArgument(1);
        self::assertIsArray($fields);
        $made = [];

        foreach ($fields as $name => $field) {
            self::assertInstanceOf(Definition::class, $field);
            $factory = $field->getFactory();
            self::assertIsArray($factory);
            self::assertSame(IndexField::class, $factory[0]);
            self::assertIsString($factory[1]);
            $made[(string) $name] = [$factory[1], $field->getArguments()];
        }

        return $made;
    }

    /**
     * The YAML and PHP blocks of the README's section, each kind in order.
     *
     * @return array{yaml: list<string>, php: list<string>}
     */
    private static function readmeBlocks(): array
    {
        $readme = str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__, 2).'/README.md'));
        $found = preg_match('/^### Finding sessions\n(.*?)(?=^#{2,} |\z)/ms', $readme, $section);
        self::assertSame(1, $found, 'the README has the section');
        preg_match_all('/^```(yaml|php)\n(.*?)^```$/ms', $section[1], $blocks, \PREG_SET_ORDER);
        $yaml = [];
        $php = [];

        foreach ($blocks as $block) {
            if ('yaml' === $block[1]) {
                $yaml[] = $block[2];
            } else {
                $php[] = $block[2];
            }
        }

        return ['yaml' => $yaml, 'php' => $php];
    }

    /**
     * Each statement of a block, one per line or, a loop, to its closing
     * brace, with the comment that ends it.
     *
     * @return list<array{statement: string, comment: string|null}>
     */
    private static function example(string $code): array
    {
        $lines = [];
        $statement = '';

        foreach (explode("\n", $code) as $line) {
            $line = trim($line);

            if ('' === $line) {
                continue;
            }

            $statement = '' === $statement ? $line : $statement."\n".$line;

            // a loop's body runs on to the brace that closes it
            if (substr_count($statement, '{') !== substr_count($statement, '}')) {
                continue;
            }

            if (1 !== preg_match('/^(.+[;}])(?:[ ]+\/\/ ([^\n]+))?$/s', $statement, $parts)) {
                self::fail('One statement a line: '.$statement);
            }

            $lines[] = ['statement' => $parts[1], 'comment' => $parts[2] ?? null];
            $statement = '';
        }

        self::assertSame('', $statement, 'every brace is closed');
        self::assertNotSame([], $lines, 'the README has the code');

        return $lines;
    }

    /**
     * A statement of the README as code that answers what it does: an
     * expression its value, a loop null.
     */
    private static function answering(string $statement): string
    {
        return 'use Artigo\Session\Search\SessionIndex; '.(str_starts_with($statement, 'while ') ? $statement.' return null;' : 'return '.substr($statement, 0, -1).';');
    }
}
