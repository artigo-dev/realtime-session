<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Store;

use Psr\Log\LoggerInterface;

/**
 * Waits for the release of a value lock.
 *
 * Taking and releasing are not here: they live in the store's server
 * functions, which check the locks a lock depends on in the same step, give
 * a lock back in the same step as a write, and publish on its channel.
 *
 * A waiter listens on that channel on a second connection, which the factory
 * it was given opens for one wait; the connection is closed when the wait
 * ends, so none carries an answer nobody read into another wait. The waiter
 * subscribes first and looks at the lock after, so a release before the
 * subscription is seen and one after it is heard. A message only wakes it:
 * it looks at the lock again and listens on while the lock is held. A wait
 * ends once the lock is gone, its lifetime has run out (plus
 * EXPIRY_MARGIN_MS, since a holder that died sends no message) or the
 * deadline has passed.
 *
 * When the second connection fails, from its opening to its last read, the
 * waiter polls the lock for the rest of the wait, and it polls every later
 * wait too, without asking the factory again. Without a factory, or with one
 * that gives a \RedisCluster, which keeps the read timeout it was opened
 * with, it polls from the start.
 *
 * Every deadline is a reading of hrtime(true), in nanoseconds. A log line
 * names the lock by the name it was given, never by its key, which carries
 * the session id.
 *
 * @internal
 */
final class ValueLock
{
    /**
     * How often a polling waiter looks at the lock.
     */
    private const POLL_INTERVAL_MS = 25;

    /**
     * Added to a lock's remaining lifetime when a wait is cut to it, so the
     * look after the wait finds the lock gone.
     */
    private const EXPIRY_MARGIN_MS = 25;

    /**
     * How many second connections one wait opens at most. A message before
     * a subscription's confirmation costs one, as does a lock taken again
     * just as it expired; past that, the wait polls.
     */
    private const MAX_OPENS = 3;

    /**
     * How close to its end a listening wait counts as run out when its
     * connection fails: a read that timed out and a connection that broke
     * fail alike, and the lock is looked at again either way. So little of
     * a wait as is left then is polled, not listened for.
     */
    private const END_SLACK_MS = 10;

    /**
     * Whether this waiter polls: its factory gave a \RedisCluster, or a
     * second connection failed.
     */
    private bool $polls = false;

    /**
     * The name of the lock the current wait is for, for log lines.
     */
    private string $name = '';

    /**
     * @param (\Closure(float): (\Redis|\RedisCluster))|null $subscriberFactory opens a new second connection on every call, given the seconds
     *                                                                          the wait has left, which its connect and reads should not outlast
     */
    public function __construct(
        private readonly \Redis|\RedisCluster $redis,
        private readonly ?\Closure $subscriberFactory = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Waits until the lock is gone, its lifetime has run out or $deadline
     * has passed. The main connection failing ends the wait: the caller's
     * next call meets the same failure. $name names the lock in log lines,
     * its path say.
     */
    public function wait(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $channel, int $deadline, string $name = ''): void
    {
        $this->name = $name;

        if (null !== $this->subscriberFactory && !$this->polls && $this->listen($key, $channel, $deadline)) {
            return;
        }

        $this->poll($key, $deadline);
    }

    /**
     * Listens on second connections until the wait is over; false when the
     * rest of it is polled.
     */
    private function listen(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $channel, int $deadline): bool
    {
        for ($opened = 0; $opened < self::MAX_OPENS; ++$opened) {
            if (hrtime(true) >= $deadline) {
                return true;
            }

            $subscriber = $this->open($deadline);

            if (null === $subscriber) {
                return false;
            }

            try {
                $over = $this->listenOn($subscriber, $key, $channel, $deadline);
            } finally {
                // subscribed, or holding an answer nobody read; phpredis
                // connects again to close a connection that is closed already
                try {
                    if ($subscriber->isConnected()) {
                        $subscriber->close();
                    }
                } catch (\Throwable) {
                    // lost meanwhile
                }
            }

            if (null !== $over) {
                return $over;
            }
        }

        return false;
    }

    /**
     * A second connection from the factory; null when there is none to
     * listen on.
     */
    private function open(int $deadline): ?\Redis
    {
        if (null === $factory = $this->subscriberFactory) {
            return null;
        }

        try {
            $subscriber = $factory(self::seconds(($deadline - hrtime(true)) / 1_000_000));
        } catch (\Throwable $e) {
            $this->failed('No subscriber connection could be opened: {message}', '', $e);

            return null;
        }

        // phpredis's cluster client keeps the read timeout it was opened
        // with, so one SUBSCRIBE would listen for all of it
        if ($subscriber instanceof \RedisCluster) {
            $this->polls = true;

            return null;
        }

        return $subscriber;
    }

    /**
     * Subscribes, looks at the lock, and listens while it is held. True when
     * the wait is over, false when the rest of it is polled, null when
     * another connection is to look again.
     */
    private function listenOn(\Redis $subscriber, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $channel, int $deadline): ?bool
    {
        // when the listening ends, a reading of hrtime(true)
        $until = null;
        $ended = false;

        try {
            // a lost connection is not opened again in the middle of a wait
            $subscriber->setOption(\Redis::OPT_MAX_RETRIES, 0);
            $subscriber->setOption(\Redis::OPT_READ_TIMEOUT, self::seconds(($deadline - hrtime(true)) / 1_000_000));
            // returns with the confirmation, and the connection stays
            // subscribed; an error reply, for a user without the channel say,
            // is no list
            $reply = $subscriber->rawCommand('SUBSCRIBE', $channel);

            if (!\is_array($reply) || 'subscribe' !== ($reply[0] ?? null) || $channel !== ($reply[1] ?? null)) {
                return $this->failed('The subscription to "{channel}" was not confirmed.', $channel);
            }

            // looked at once subscribed: a release before was published
            // to no one, and one after is heard
            $leftMs = $this->leftMs($key, $deadline);

            if (null === $leftMs) {
                return true;
            }

            $until = hrtime(true) + $leftMs * 1_000_000;
            $subscriber->setOption(\Redis::OPT_READ_TIMEOUT, self::seconds($leftMs));
            // the channel again, the only way phpredis listens: it reads the
            // second confirmation and calls back on each message. ext-redis
            // ignores an exception thrown in the callback, so it throws none
            $listened = $subscriber->subscribe([$channel], function (\Redis $connection) use ($key, $deadline, &$until, &$ended): void {
                // whoever published, only the lock tells a release
                $leftMs = $this->leftMs($key, $deadline);

                if (null !== $leftMs) {
                    $until = hrtime(true) + $leftMs * 1_000_000;
                    $connection->setOption(\Redis::OPT_READ_TIMEOUT, self::seconds($leftMs));

                    return;
                }

                $ended = true;
                // ends the listening with an exception
                $connection->close();
            });
        } catch (\Throwable $e) {
            if ($ended) {
                return true;
            }

            // read to the end of the listening: the lock may have been taken
            // again as it expired, else the wait is over. A read timeout
            // may fire a little early, and the moment it leaves is polled
            // rather than given a connection of its own
            if (null !== $until && hrtime(true) >= $until - self::END_SLACK_MS * 1_000_000) {
                $leftMs = $this->leftMs($key, $deadline);

                return match (true) {
                    null === $leftMs => true,
                    $leftMs <= self::END_SLACK_MS => false,
                    default => null,
                };
            }

            return $this->failed('Stopped listening on "{channel}": {message}', $channel, $e);
        }

        // false: a message came before the second confirmation, which stays
        // unread; true: phpredis took the connection for one listening
        // already and heard nothing
        return false === $listened ? null : $this->failed('The connection for "{channel}" did not listen.', $channel);
    }

    /**
     * What is left of the wait in milliseconds: up to $deadline, and no
     * longer than shortly after the lock expires. Null when it is over: the
     * lock is gone, the main connection failed, or no time is left.
     */
    private function leftMs(#[\SensitiveParameter] string $key, int $deadline): ?float
    {
        $remaining = $this->remaining($key);

        if (null === $remaining) {
            return null;
        }

        $leftMs = ($deadline - hrtime(true)) / 1_000_000;

        // a holder that died sends no message
        if ($remaining > 0) {
            $leftMs = min($leftMs, $remaining + self::EXPIRY_MARGIN_MS);
        }

        return $leftMs > 0 ? $leftMs : null;
    }

    /**
     * How long the lock has left in milliseconds, 0 when it has no expiry;
     * null when it is gone or Redis cannot say.
     */
    private function remaining(#[\SensitiveParameter] string $key): ?int
    {
        try {
            $ttl = $this->raw($key, 'PTTL', $key);
        } catch (\Throwable $e) {
            ConnectionGuard::closeIfUnanswered($this->redis, $e);
            $this->logger?->debug('The lock on {lock} could not be looked at: {message}', ['lock' => $this->name, 'message' => $e->getMessage()]);

            return null;
        }

        if (!\is_int($ttl) || -2 === $ttl) {
            return null;
        }

        // a lock in its last millisecond answers 0, one without an expiry -1
        return -1 === $ttl ? 0 : max(1, $ttl);
    }

    /**
     * Gives up listening for this waiter: this wait and every later one poll.
     */
    private function failed(string $message, string $channel, ?\Throwable $failure = null): false
    {
        $this->polls = true;
        $this->logger?->debug($message, ['lock' => $this->name, 'channel' => $channel, 'message' => $failure?->getMessage() ?? '']);

        return false;
    }

    /**
     * Looks at the lock every POLL_INTERVAL_MS until it is gone, Redis
     * cannot be asked, or $deadline passes.
     */
    private function poll(#[\SensitiveParameter] string $key, int $deadline): void
    {
        while (($left = $deadline - hrtime(true)) > 0) {
            usleep((int) min(self::POLL_INTERVAL_MS * 1_000, $left / 1_000));

            try {
                $exists = $this->raw($key, 'EXISTS', $key);
            } catch (\Throwable $e) {
                ConnectionGuard::closeIfUnanswered($this->redis, $e);
                $this->logger?->debug('The lock on {lock} could not be looked at: {message}', ['lock' => $this->name, 'message' => $e->getMessage()]);

                return;
            }

            if (!\is_int($exists) || $exists < 1) {
                return;
            }
        }
    }

    /**
     * Seconds for a timeout of phpredis, at least a millisecond: 0 would
     * mean the default of the stream.
     */
    private static function seconds(float $milliseconds): float
    {
        return max(0.001, $milliseconds / 1_000);
    }

    private function raw(#[\SensitiveParameter] string $key, string $command, #[\SensitiveParameter] string ...$arguments): mixed
    {
        if ($this->redis instanceof \RedisCluster) {
            return $this->redis->rawCommand($key, $command, ...$arguments);
        }

        return $this->redis->rawCommand($command, ...$arguments);
    }
}
