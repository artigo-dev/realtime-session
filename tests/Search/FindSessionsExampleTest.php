<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Search;

use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\TestCase;

/**
 * examples/find-sessions.php, run as a reader runs it, against REDIS_DSN.
 */
final class FindSessionsExampleTest extends TestCase
{
    private const PREFIX = 'example-session';

    /**
     * What the example prints, line by line.
     */
    private const OUTPUT = <<<'TEXT'
        the index has read 5 sessions
        alice: 2 sessions
        bob or carol: bob, carol
        admins: alice at work
        "smith" in the name: alice at home, alice at work, carol
        5 visits or more: alice at work, bob
        a price of 10.00 or more: alice at work
        used in the last hour: 5 sessions
        "smith" but not alice, or bob: bob, carol
        by visits, most first, two a page:
          alice at work (12), bob (7)
          alice at home (3), carol (1)
          a guest (0)
          5 sessions in all
        the price of alice at work: EUR 19.99
        after bob's price went up, a price of 10.00 or more: alice at work, bob
        a hostile user id through tag(): 0 sessions
        the same, written into the query by hand: 2 sessions
        ended alice's 2 sessions; alice now: 0 sessions
        the index and the sessions are gone

        TEXT;

    public function testTheExamplePrintsWhatEachQueryFinds(): void
    {
        $redis = Connection::open();
        IndexTestCase::requireSearch($redis);

        [$exit, $output, $errors] = self::runExample(['REDIS_DSN' => Connection::dsn()]);

        self::assertSame('', $errors);
        self::assertSame(0, $exit);
        self::assertSame(explode("\n", self::OUTPUT), explode("\n", str_replace("\r\n", "\n", $output)));
        self::assertSame([], IndexTestCase::indexesOf($redis, self::PREFIX), 'the index is dropped');
        self::assertSame([], $redis->keys(self::PREFIX.':*'), 'the keys are deleted');
    }

    /**
     * Without a server named, with a server that does not answer, or with a
     * database other than 0, the example says what it needs in plain words
     * and does nothing.
     */
    public function testTheExampleSaysWhatItNeeds(): void
    {
        [$exit, $output, $errors] = self::runExample(['REDIS_DSN' => '']);

        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertStringContainsString('Set REDIS_DSN to redis://', $errors);

        // a port nothing listens on
        [$exit, $output, $errors] = self::runExample(['REDIS_DSN' => 'redis://app:not-shown@127.0.0.1:1']);

        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertMatchesRegularExpression('/^The server of REDIS_DSN cannot be used: [^\n]+\n\z/', $errors, 'one line, no trace');
        self::assertStringNotContainsString('not-shown', $errors);

        $redis = Connection::open();
        IndexTestCase::requireSearch($redis);
        $parts = parse_url(Connection::dsn());
        self::assertIsArray($parts);
        $elsewhere = 'redis://'.(isset($parts['pass']) ? ($parts['user'] ?? '').':'.$parts['pass'].'@' : '').($parts['host'] ?? '').':'.($parts['port'] ?? 6379).'/1';

        [$exit, $output, $errors] = self::runExample(['REDIS_DSN' => $elsewhere]);

        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertStringContainsString('REDIS_DSN must name database 0', $errors);
        self::assertSame([], $redis->keys(self::PREFIX.':*'));
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{int, string, string}
     */
    private static function runExample(array $environment): array
    {
        $process = proc_open(
            [\PHP_BINARY, \dirname(__DIR__, 2).'/examples/find-sessions.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [...getenv(), ...$environment],
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
