<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Requests of the same browser as the test, made by a process of its own on
 * a store of its own. It prints one JSON line, and raises keys under
 * <prefix>:<name>:{<id>} so the test can see where it is. Each mode waits for
 * the test to raise "go" first, so that two processes run at the same time.
 *
 *   php request.php write <prefix> <id> <name> <count>
 *       count requests, each setting the attribute <name><i> to i
 *   php request.php update <prefix> <id> <times>
 *       that many requests, each adding 1 to "counter" with update(), slowly
 *   php request.php deep <prefix> <id> <field> <times>
 *       the same for the field <field> of the map at checkout.shipping.address
 *   php request.php hold <prefix> <id> <holdMs> <set|release>
 *       takes "counter" with getLocked(), raises "held", keeps it for holdMs,
 *       then sets it to "held" or releases it, and goes on for holdMs more
 *       before its end
 *   php request.php price <prefix> <id> <amount|currency> <times>
 *       that many requests, each changing one field of the Money at "price"
 *       by path: the amount by 1 with increment(), or the currency to the
 *       next string, "EUS" after "EUR", with update(), slowly
 */

use Artigo\Session\RealtimeSession;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
$mode = $arguments[1] ?? '';
$prefix = $arguments[2] ?? '';
$id = $arguments[3] ?? '';
$redis = Connection::connect();

$raise = static function (string $name) use ($redis, $prefix, $id): void {
    $redis->set($prefix.':'.$name.':{'.$id.'}', '1', ['EX' => 60]);
};

$store = new RedisJsonSessionStore(
    $redis,
    $prefix,
    60,
    lockTtlMs: 3_000,
    lockWaitMs: 6_000,
    subscriberFactory: static fn (): Redis => Connection::connect(),
);

// one request: a session on the id, saved at its end
$request = static function (callable $controller) use ($store, $id): mixed {
    $storage = new RealtimeSessionStorage($store);
    $storage->setId($id);
    $session = new RealtimeSession($storage);

    try {
        return $controller($session);
    } finally {
        $session->save();
    }
};

// the monotonic clock: a step of the wall clock cuts no wait short
$deadline = hrtime(true) + 15 * 1_000_000_000;

while (1 !== $redis->exists($prefix.':go:{'.$id.'}')) {
    if (hrtime(true) > $deadline) {
        echo json_encode(['error' => 'no go']), "\n";
        exit(1);
    }

    usleep(1_000);
}

$result = match ($mode) {
    'write' => (static function () use ($request, $arguments): array {
        $name = $arguments[4] ?? 'a';
        $count = (int) ($arguments[5] ?? 0);

        for ($i = 0; $i < $count; ++$i) {
            $request(static fn (RealtimeSession $session) => $session->set($name.$i, $i));
        }

        return ['written' => $count];
    })(),
    'update' => (static function () use ($request, $arguments): array {
        $times = (int) ($arguments[4] ?? 0);

        for ($i = 0; $i < $times; ++$i) {
            $request(static fn (RealtimeSession $session): mixed => $session->update('counter', static function (mixed $counter): int {
                // a slow read-change-write: without the lock another request would write in between
                usleep(500);

                return (is_int($counter) ? $counter : 0) + 1;
            }));
        }

        return ['updated' => $times];
    })(),
    'deep' => (static function () use ($request, $arguments): array {
        $path = ['checkout', 'shipping', 'address', $arguments[4] ?? 'a'];
        $times = (int) ($arguments[5] ?? 0);

        for ($i = 0; $i < $times; ++$i) {
            $request(static fn (RealtimeSession $session): mixed => $session->update($path, static function (mixed $counter): int {
                // a slow read-change-write: a write of the whole map would lose the other field's
                usleep(500);

                return (is_int($counter) ? $counter : 0) + 1;
            }));
        }

        return ['updated' => $times];
    })(),
    'hold' => (static function () use ($request, $raise, $arguments): array {
        $holdMs = (int) ($arguments[4] ?? 0);
        $how = $arguments[5] ?? 'release';

        $outcome = [];

        $request(static function (RealtimeSession $session) use ($raise, $holdMs, $how, &$outcome): void {
            $value = $session->getLocked('counter');
            $raise('held');
            usleep($holdMs * 1_000);
            $releasedAt = microtime(true);

            if ('set' === $how) {
                $session->set('counter', 'held');
            } else {
                $session->release('counter');
            }

            // the request goes on, so a waiter must not need its end
            usleep($holdMs * 1_000);

            $outcome = ['value' => $value, 'releasedAt' => $releasedAt, 'endsAt' => microtime(true)];
        });

        return $outcome;
    })(),
    'price' => (static function () use ($request, $arguments): array {
        $field = $arguments[4] ?? 'amount';
        $times = (int) ($arguments[5] ?? 0);

        for ($i = 0; $i < $times; ++$i) {
            $request(static fn (RealtimeSession $session): mixed => 'amount' === $field
                ? $session->increment(['price', 'amount'])
                : $session->update(['price', 'currency'], static function (mixed $currency): string {
                    // a slow read-change-write: a write of the whole object would lose the other field's
                    usleep(500);

                    return str_increment(is_string($currency) && '' !== $currency ? $currency : 'AAA');
                }));
        }

        return ['changed' => $times];
    })(),
    default => ['error' => 'unknown mode '.$mode],
};

echo json_encode($result), "\n";
