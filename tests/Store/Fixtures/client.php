<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Another request of the same browser, as a process of its own. It prints
 * one JSON line, and raises keys under <prefix>:<name>:{<id>} so the test can
 * see where it is:
 *
 *   php client.php hold <prefix> <id> <lockTtlMs> <path json> <holdMs> <value json>
 *       locks the path, raises "held", keeps the lock for holdMs, raises
 *       "releasing" and writes the value there (for the empty path, at
 *       basket.products), which gives the lock back and wakes its waiters
 *   php client.php hold-twice <prefix> <id> <lockTtlMs> <firstMs> <secondMs>
 *       the same on "v" with "first", then locks "v" again at once, raises
 *       "held-again", keeps it for secondMs and writes "second"
 *   php client.php get <prefix> <id> <lockTtlMs> <path json> <subscriber 0|1>
 *       raises "reading" and reads the path, waiting as a reader does
 *   php client.php write <prefix> <id> <lockTtlMs> <set|remove|take|increment|append>
 *       writes "v" without a lock, waiting as a writer does
 *   php client.php touch <prefix> <id> <lockTtlMs>
 *       raises "touching" and touches the id, as a request's start does
 *   php client.php increment <prefix> <id> <lockTtlMs> <times>
 *       increments "counter" that many times
 *   php client.php listen <prefix> <id> <lockTtlMs> <channel> <timeoutMs>
 *       subscribes to the channel and prints the first message; the test
 *       sees it subscribed through PUBSUB NUMSUB
 *   php client.php publish <prefix> <id> <lockTtlMs> <channel> <delayMs>
 *       after delayMs, publishes on the channel until someone received it,
 *       for at most five seconds
 *   php client.php psubscribe <prefix> <id> <lockTtlMs> <hello> <stop> <timeoutMs>
 *       listens on every channel; raises "listening" on a message on hello,
 *       stops on a message on stop and prints every other channel it heard
 *   php client.php burst <prefix> <id> <lockTtlMs> <channel> <lock key> <messages> <delayMs> <releaseMs>
 *       once someone listens on the channel and delayMs passed, publishes
 *       that many messages while the lock is held, then after releaseMs
 *       deletes the lock and publishes once more, as a release does
 *   php client.php kill <prefix> <id> <lockTtlMs> <channel> <client name> <delayMs>
 *       once someone listens on the channel and delayMs passed, closes
 *       every connection of that name from the server's side
 *   php client.php count <prefix> <id> <lockTtlMs> <tag field> <startAtMs> <times> <gapMs>
 *       from the moment startAtMs, in Unix milliseconds, counts every
 *       session that many times, gapMs apart, with an index of the tag
 *       field; prints each count, or "building" or "stopped" for an
 *       IndexNotReadyException
 *
 * With RS_FIXTURE_CLIENT=cluster in its environment it is a client of the
 * cluster of REDIS_CLUSTER_DSN, and a waiter of its own polls.
 */

use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\IndexNotReadyException;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
$mode = $arguments[1] ?? '';
$prefix = $arguments[2] ?? '';
$id = $arguments[3] ?? '';
$lockTtlMs = (int) ($arguments[4] ?? 3000);
$cluster = 'cluster' === getenv('RS_FIXTURE_CLIENT');
$redis = $cluster ? Connection::connectCluster() : Connection::connect();

$raise = static function (string $name) use ($redis, $prefix, $id): void {
    $redis->set($prefix.':'.$name.':{'.$id.'}', '1', ['EX' => 60]);
};

/**
 * @return list<string>
 */
$path = static function (string $json): array {
    $path = json_decode($json, true);

    return is_array($path) ? array_values(array_map(static fn (mixed $segment): string => is_string($segment) ? $segment : '', $path)) : [];
};

// whether someone listens on the channel within five seconds
$listener = static function (string $channel) use ($redis): bool {
    // the monotonic clock: a step of the wall clock cuts no wait short
    $deadline = hrtime(true) + 5 * 1_000_000_000;

    while (hrtime(true) < $deadline) {
        // [channel, number of subscribers]
        $reply = $redis->rawCommand('PUBSUB', 'NUMSUB', $channel);

        if (is_array($reply) && ($reply[1] ?? 0) > 0) {
            return true;
        }

        usleep(2_000);
    }

    return false;
};

$store = static fn (bool $subscriber = true): RedisJsonSessionStore => new RedisJsonSessionStore(
    $redis,
    $prefix,
    60,
    lockTtlMs: $lockTtlMs,
    lockWaitMs: 4 * $lockTtlMs,
    subscriberFactory: $subscriber && !$cluster ? static fn (): Redis => Connection::connect() : null,
);

$result = match ($mode) {
    'hold' => (static function () use ($store, $raise, $path, $id, $arguments): array {
        $session = $store();
        $locked = $path($arguments[5] ?? '[]');
        $session->lock($id, $locked);
        $raise('held');
        usleep(1000 * (int) ($arguments[6] ?? 0));
        $raise('releasing');
        $value = json_decode($arguments[7] ?? 'null', true);

        if ([] === $locked) {
            $written = $session->set($id, ['basket', 'products'], $value);
            $session->release($id, []);
        } else {
            $written = $session->set($id, $locked, $value);
        }

        return ['written' => $written];
    })(),
    'hold-twice' => (static function () use ($store, $raise, $id, $arguments): array {
        $session = $store();
        $session->lock($id, ['v']);
        $raise('held');
        usleep(1000 * (int) ($arguments[5] ?? 0));
        $session->set($id, ['v'], 'first');
        $session->lock($id, ['v']);
        $raise('held-again');
        usleep(1000 * (int) ($arguments[6] ?? 0));

        return ['written' => $session->set($id, ['v'], 'second')];
    })(),
    'get' => (static function () use ($store, $raise, $path, $id, $arguments): array {
        $session = $store('1' === ($arguments[6] ?? '1'));
        $raise('reading');
        $startedAt = hrtime(true);
        $value = $session->get($id, $path($arguments[5] ?? '[]'));

        return ['value' => $value, 'ms' => (hrtime(true) - $startedAt) / 1e6];
    })(),
    'write' => (static function () use ($store, $id, $arguments): array {
        $session = $store();

        return ['result' => match ($arguments[5] ?? 'set') {
            'remove' => $session->remove($id, ['v']),
            'take' => $session->take($id, ['v']),
            'increment' => $session->increment($id, ['v']),
            'append' => $session->append($id, ['v'], 'late'),
            default => $session->set($id, ['v'], 'late'),
        }];
    })(),
    'touch' => (static function () use ($store, $raise, $id): array {
        $session = $store();
        $raise('touching');
        $startedAt = hrtime(true);
        $state = $session->touch($id)->state;

        return ['state' => $state->name, 'ms' => (hrtime(true) - $startedAt) / 1e6];
    })(),
    'increment' => (static function () use ($store, $id, $arguments): array {
        $session = $store();

        for ($i = 0, $times = (int) ($arguments[5] ?? 0); $i < $times; ++$i) {
            $session->increment($id, ['counter']);
        }

        return ['done' => true];
    })(),
    'listen' => (static function () use ($arguments): array {
        $subscriber = Connection::connect();
        $subscriber->setOption(Redis::OPT_READ_TIMEOUT, ((int) ($arguments[6] ?? 5000)) / 1000);
        $message = null;

        try {
            $subscriber->subscribe([$arguments[5] ?? ''], static function (Redis $connection, string $channel, string $received) use (&$message): void {
                $message = $received;
                $connection->unsubscribe([$channel]);
            });
        } catch (Throwable) {
            // no message within the timeout
        }

        return ['message' => $message];
    })(),
    'publish' => (static function () use ($redis, $arguments): array {
        usleep(1000 * (int) ($arguments[6] ?? 0));
        // the monotonic clock: a step of the wall clock cuts no wait short
        $deadline = hrtime(true) + 5 * 1_000_000_000;
        $received = 0;

        while (hrtime(true) < $deadline) {
            $received = $redis->publish($arguments[5] ?? '', '1');

            if (is_int($received) && $received > 0) {
                break;
            }

            usleep(5_000);
        }

        return ['received' => $received];
    })(),
    'psubscribe' => (static function () use ($raise, $arguments): array {
        $subscriber = Connection::connect();
        $subscriber->setOption(Redis::OPT_READ_TIMEOUT, ((int) ($arguments[7] ?? 10000)) / 1000);
        $heard = [];

        try {
            $subscriber->psubscribe(['*'], static function (Redis $connection, string $pattern, string $channel) use (&$heard, $raise, $arguments): void {
                if ($channel === ($arguments[5] ?? '')) {
                    $raise('listening');
                } elseif ($channel === ($arguments[6] ?? '')) {
                    $connection->punsubscribe([$pattern]);
                } else {
                    $heard[$channel] = true;
                }
            });
        } catch (Throwable) {
            // no stop within the timeout
        }

        return ['heard' => array_keys($heard)];
    })(),
    'burst' => (static function () use ($redis, $listener, $arguments): array {
        $channel = $arguments[5] ?? '';
        $listening = $listener($channel);
        usleep(1000 * (int) ($arguments[8] ?? 0));
        $heard = 0;

        for ($i = 0, $messages = (int) ($arguments[7] ?? 0); $i < $messages; ++$i) {
            $received = $redis->publish($channel, 'woken');
            $heard += is_int($received) ? $received : 0;
        }

        usleep(1000 * (int) ($arguments[9] ?? 0));
        $released = $redis->del($arguments[6] ?? '');
        $redis->publish($channel, 'released');

        return ['listening' => $listening, 'heard' => $heard, 'released' => $released];
    })(),
    'kill' => (static function () use ($redis, $listener, $arguments): array {
        $listening = $listener($arguments[5] ?? '');
        usleep(1000 * (int) ($arguments[7] ?? 0));
        $list = $redis->rawCommand('CLIENT', 'LIST');
        $killed = 0;

        foreach (explode("\n", is_string($list) ? $list : '') as $line) {
            // id=5 addr=... name=... ...
            if (str_contains($line.' ', ' name='.($arguments[6] ?? '').' ') && 1 === preg_match('/^id=(\d+) /', $line, $match)) {
                $killed += 1 === $redis->rawCommand('CLIENT', 'KILL', 'ID', $match[1]) ? 1 : 0;
            }
        }

        return ['listening' => $listening, 'killed' => $killed];
    })(),
    'count' => (static function () use ($store, $arguments): array {
        $field = $arguments[5] ?? 'user_id';
        $index = new SessionIndex($store(false), [$field => IndexField::tag($field)]);
        $wait = (int) ($arguments[6] ?? 0) - (int) floor(microtime(true) * 1000);
        usleep(1000 * max(0, $wait));
        $answers = [];

        for ($i = 0, $times = (int) ($arguments[7] ?? 1); $i < $times; ++$i) {
            try {
                $answers[] = $index->count('*');
            } catch (IndexNotReadyException $e) {
                $answers[] = $e->building ? 'building' : 'stopped';
            }

            usleep(1000 * (int) ($arguments[8] ?? 0));
        }

        return ['answers' => $answers];
    })(),
    default => ['error' => 'unknown mode'],
};

echo json_encode($result, \JSON_THROW_ON_ERROR), "\n";
