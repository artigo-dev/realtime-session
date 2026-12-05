<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * One browser sends eight requests at the same moment, all with the same
 * session cookie. Each reads the session, works for 200 ms, puts an item of
 * its own into the basket and counts itself in "requests".
 *
 * PHP's files handler locks the whole session, so the requests answer one
 * after another. Symfony's RedisSessionHandler takes no lock: every request
 * reads the same session and writes all of it back, so the last write wins.
 * This package writes each value on its own, so the requests answer side by
 * side and every item is kept.
 *
 *   docker run -d --name example-redis -p 127.0.0.1:6390:6379 redis:8.12
 *   REDIS_DSN=redis://127.0.0.1:6390 php examples/parallel-requests.php
 *
 * REDIS_DSN names a Redis 8.10 or later server with RedisJSON. The example
 * writes keys under "example-session:" only and deletes them at the end; the
 * package's function library, which the store loads when it is missing,
 * stays on the server.
 */

use Artigo\Session\RealtimeSession;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

require __DIR__.'/../vendor/autoload.php';

$dsn = getenv('REDIS_DSN');

if (!is_string($dsn) || '' === $dsn) {
    fwrite(\STDERR, <<<'TEXT'
        Set REDIS_DSN to a Redis 8.10 or later server with RedisJSON, one of your own, say:

          docker run -d --name example-redis -p 127.0.0.1:6390:6379 redis:8.12
          REDIS_DSN=redis://127.0.0.1:6390 php examples/parallel-requests.php

        TEXT);

    exit(1);
}

$prefix = 'example-session';
$requestCount = 8;
$workMs = 200;
$variants = [
    'files' => 'PHP files handler (the session is locked)',
    'redis' => 'Symfony RedisSessionHandler (no lock, the session is written as a whole)',
    'realtime' => 'artigo/realtime-session (each value on its own)',
];

// redis://[[user:]password@]host[:port][/database]
$connect = static function () use ($dsn): Redis {
    $parts = parse_url($dsn);

    if (!is_array($parts) || 'redis' !== ($parts['scheme'] ?? null) || !isset($parts['host'])) {
        throw new InvalidArgumentException('REDIS_DSN must be redis://[[user:]password@]host[:port][/database].');
    }

    $redis = new Redis();
    $redis->connect($parts['host'], $parts['port'] ?? 6379, 2.0);

    if (isset($parts['pass'])) {
        $password = rawurldecode($parts['pass']);
        $redis->auth('' !== ($parts['user'] ?? '') ? [rawurldecode($parts['user']), $password] : $password);
    }

    if ('' !== $database = trim($parts['path'] ?? '', '/')) {
        $redis->select((int) $database);
    }

    return $redis;
};

// the session of one request, on the storage of the variant
$open = static function (string $variant, string $savePath) use ($connect, $prefix): Session {
    // a process without a browser: no cookie to send
    $options = ['use_cookies' => 0];

    return match ($variant) {
        'files' => new Session(new NativeSessionStorage($options, new NativeFileSessionHandler($savePath))),
        'redis' => new Session(new NativeSessionStorage($options, new RedisSessionHandler($connect(), ['prefix' => $prefix.':symfony:', 'ttl' => 600]))),
        'realtime' => (new RealtimeSessionFactory(new RequestStack(), new RealtimeSessionStorageFactory(
            // a store per session: one store is one holder of locks
            static fn (): RedisJsonSessionStore => new RedisJsonSessionStore($connect(), prefix: $prefix, lifetime: 600),
        )))->createSession(),
        default => throw new InvalidArgumentException(sprintf('No variant "%s".', $variant)),
    };
};

// ------------------------------------------------------- the child processes

// Each session is used in a process of its own that prints nothing before it
// is done: once PHP has printed, NativeSessionStorage leaves the PHP settings
// and the save handler as they are.

$mode = $argv[1] ?? '';

if (in_array($mode, ['seed', 'request', 'read'], true)) {
    $session = $open($argv[2] ?? '', $argv[3] ?? '');

    // the visit before: the session exists, its basket is empty
    if ('seed' === $mode) {
        $session->start();
        $session->set('basket', []);
        $session->set('requests', 0);
        $id = $session->getId();
        $session->save();

        echo $id;

        exit(0);
    }

    $session->setId($argv[4] ?? '');

    // the visit after: what the session holds now
    if ('read' === $mode) {
        $session->start();
        $stored = ['basket' => $session->get('basket'), 'requests' => $session->get('requests')];
        $session->save();

        echo json_encode($stored, \JSON_THROW_ON_ERROR);

        exit(0);
    }

    // one of the eight requests, ready before the shared start
    $startAt = (float) ($argv[5] ?? 0);
    $item = 'item '.($argv[6] ?? '');

    if (microtime(true) >= $startAt) {
        fwrite(\STDERR, "A request was ready only after the shared start; the timings would not compare.\n");

        exit(1);
    }

    while (microtime(true) < $startAt) {
        usleep(200);
    }

    $session->start();
    $basket = $session->get('basket');
    $counted = $session->get('requests');

    // whatever the request does meanwhile
    usleep($workMs * 1000);

    if ($session instanceof RealtimeSession) {
        // each value changed where it is stored, whatever this request read;
        // no lock is held over the work
        $session->append('basket', $item);
        $session->increment('requests');
    } else {
        // the values as this request read them, with its own change
        $session->set('basket', [...(is_array($basket) ? $basket : []), $item]);
        $session->set('requests', (is_int($counted) ? $counted : 0) + 1);
    }

    $session->save();

    // milliseconds after the shared start
    echo round((microtime(true) - $startAt) * 1000);

    exit(0);
}

// --------------------------------------------------------------- the parent

$redis = $connect();
$savePath = sys_get_temp_dir().'/example-session-'.bin2hex(random_bytes(6));
$items = array_map(static fn (int $number): string => 'item '.$number, range(1, $requestCount));

// runs this file $count times side by side, each process given its number
// after the arguments, and answers what each printed
$run = static function (int $count, string ...$arguments): array {
    $children = [];

    for ($number = 1; $number <= $count; ++$number) {
        $process = proc_open([\PHP_BINARY, __FILE__, ...array_values($arguments), (string) $number], [1 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('A PHP process could not be started.');
        }

        $children[] = [$process, $pipes[1]];
    }

    $printed = [];
    $failed = false;

    // every process has ended before anything is cleaned up
    foreach ($children as [$process, $output]) {
        $printed[] = (string) stream_get_contents($output);
        fclose($output);

        if (0 !== proc_close($process)) {
            $failed = true;
        }
    }

    if ($failed) {
        throw new RuntimeException('A child process failed; its error is above.');
    }

    return $printed;
};

// the keys of this example, none else
$sweep = static function () use ($redis, $prefix): void {
    $cursor = null;

    do {
        $keys = $redis->scan($cursor, $prefix.':*', 100);

        foreach (is_array($keys) ? $keys : [] as $key) {
            $redis->del($key);
        }
    } while ($cursor > 0);
};

printf("eight requests of one browser at once, %d ms of work each\n", $workMs);

try {
    $sweep();
    mkdir($savePath);

    foreach ($variants as $variant => $title) {
        $id = $run(1, 'seed', $variant, $savePath)[0];

        // the seed went to the storage named, not to PHP's default handler
        $seeded = match ($variant) {
            'files' => is_file($savePath.'/sess_'.$id),
            'redis' => 1 === $redis->exists($prefix.':symfony:'.$id),
            'realtime' => 1 === $redis->exists($prefix.':{'.$id.'}'),
        };

        if (!$seeded) {
            throw new RuntimeException(sprintf('The %s session was not stored where it should be.', $variant));
        }

        // time enough for every process to load its classes and connect
        $startAt = sprintf('%.6F', microtime(true) + 1.0);
        $answers = array_map(floatval(...), $run($requestCount, 'request', $variant, $savePath, $id, $startAt));
        sort($answers);

        $stored = json_decode($run(1, 'read', $variant, $savePath, $id)[0], true, 512, \JSON_THROW_ON_ERROR);
        $basket = is_array($stored) && is_array($stored['basket'] ?? null) ? $stored['basket'] : [];
        $counted = is_array($stored) && is_int($stored['requests'] ?? null) ? $stored['requests'] : 0;
        $kept = array_filter($items, static fn (string $item): bool => in_array($item, $basket, true));

        printf("\n%s\n", $title);

        foreach ($answers as $ms) {
            printf("  answered after %5.0f ms\n", $ms);
        }

        printf(
            "  basket holds %d of %d items, counted %d requests, last answer after %.0f ms\n",
            count($kept),
            $requestCount,
            $counted,
            max(0.0, ...$answers),
        );
    }
} finally {
    $sweep();

    foreach (is_dir($savePath) ? (scandir($savePath) ?: []) : [] as $name) {
        if (str_starts_with($name, 'sess_')) {
            unlink($savePath.'/'.$name);
        }
    }

    if (is_dir($savePath)) {
        rmdir($savePath);
    }
}
