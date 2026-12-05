<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;

/**
 * What a release archive holds, and the servers the suite runs against:
 * named by the environment alone, never by a default of the package.
 */
final class PackageTest extends TestCase
{
    public function testTheReleaseArchiveLeavesTheDevelopmentFilesOut(): void
    {
        $attributes = (string) file_get_contents(\dirname(__DIR__).'/.gitattributes');

        foreach (['/.gitattributes', '/.github', '/.gitignore', '/.php-cs-fixer.dist.php', '/phpstan.dist.neon', '/phpunit.dist.xml'] as $path) {
            self::assertMatchesRegularExpression('~^'.preg_quote($path, '~').'\s+export-ignore$~m', $attributes, $path);
        }
    }

    public function testThePhpunitConfigurationNamesNoServer(): void
    {
        $configuration = (string) file_get_contents(\dirname(__DIR__).'/phpunit.dist.xml');

        self::assertStringNotContainsString('REDIS', $configuration);
        self::assertDoesNotMatchRegularExpression('~<(env|server|ini)\b~', $configuration);
        self::assertDoesNotMatchRegularExpression('~:\d{4,5}\b~', $configuration, 'no port');
    }

    public function testWithoutRedisDsnATestOfTheServerSkipsAndAFixtureFails(): void
    {
        $dsn = getenv('REDIS_DSN');
        putenv('REDIS_DSN');

        try {
            try {
                Connection::open();
                self::fail('a test ran without a server');
            } catch (SkippedTest $e) {
                self::assertSame('REDIS_DSN is not set: no server to run against.', $e->getMessage());
            }

            try {
                Connection::connect();
                self::fail('a fixture connected without a server');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('REDIS_DSN is not set.', $e->getMessage());
            }
        } finally {
            putenv(false === $dsn ? 'REDIS_DSN' : 'REDIS_DSN='.$dsn);
        }
    }
}
