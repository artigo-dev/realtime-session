<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The console commands for the store's function library. The ones that act
 * on every library of a server run against REDIS_ADMIN_DSN, a server of
 * their own.
 */
final class CommandsTest extends AppTestCase
{
    public function testLoadLoadsTheLibraryOnTheConfiguredServer(): void
    {
        $tester = $this->command('realtime-session:functions:load');

        self::assertSame(0, $tester->execute([]));

        self::assertSame('Loaded: '.RedisJsonSessionStore::libraryName(), trim($tester->getDisplay()));
        self::assertTrue(self::hasLibrary($this->redis, RedisJsonSessionStore::libraryName()));
    }

    public function testLoadLoadsTheLibraryOnTheServerOfTheOption(): void
    {
        $admin = Connection::openAdmin();
        Connection::dropLibrary($admin);
        self::assertFalse(self::hasLibrary($admin, RedisJsonSessionStore::libraryName()));

        $tester = $this->command('realtime-session:functions:load');

        self::assertSame(0, $tester->execute(['--dsn' => (string) getenv('REDIS_ADMIN_DSN')]));
        self::assertTrue(self::hasLibrary($admin, RedisJsonSessionStore::libraryName()));
    }

    public function testPruneDeletesTheLibrariesOfOtherVersions(): void
    {
        $admin = Connection::openAdmin();
        $source = str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__, 2).'/src/Store/Resources/functions.lua'));
        $older = RedisJsonSessionStore::compileLibrary($source."-- an earlier version\n");
        $admin->rawCommand('FUNCTION', 'LOAD', 'REPLACE', $older['code']);
        self::assertTrue(self::hasLibrary($admin, $older['name']));
        // this version's library beside it, whatever an earlier test left on
        // the server
        $current = RedisJsonSessionStore::compileLibrary($source);
        self::assertSame(RedisJsonSessionStore::libraryName(), $current['name']);
        $admin->rawCommand('FUNCTION', 'LOAD', 'REPLACE', $current['code']);
        self::assertTrue(self::hasLibrary($admin, $current['name']));

        $tester = $this->command('realtime-session:functions:prune');

        self::assertSame(0, $tester->execute(['--dsn' => (string) getenv('REDIS_ADMIN_DSN')]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Deleted: '.$older['name'], $display);
        self::assertMatchesRegularExpression('/^\d+ deleted, '.preg_quote(RedisJsonSessionStore::libraryName(), '/').' kept\.\r?$/m', $display);
        self::assertFalse(self::hasLibrary($admin, $older['name']));
        self::assertTrue(self::hasLibrary($admin, RedisJsonSessionStore::libraryName()));
    }

    private function command(string $name): CommandTester
    {
        $application = new Application(new Kernel('prod', false));

        return new CommandTester($application->find($name));
    }

    private static function hasLibrary(\Redis $redis, string $name): bool
    {
        $libraries = $redis->rawCommand('FUNCTION', 'LIST', 'LIBRARYNAME', $name);

        foreach (\is_array($libraries) ? $libraries : [] as $library) {
            // a flat list of field names and values
            $fields = \is_array($library) ? array_values($library) : [];

            for ($i = 0; $i + 1 < \count($fields); $i += 2) {
                if ('library_name' === $fields[$i] && $name === $fields[$i + 1]) {
                    return true;
                }
            }
        }

        return false;
    }
}
