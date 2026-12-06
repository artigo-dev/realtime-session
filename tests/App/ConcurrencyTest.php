<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

/**
 * The session's own methods, through the application, with requests of one
 * browser served at the same time in processes of their own.
 */
final class ConcurrencyTest extends AppTestCase
{
    public function testTwentyRequestsUpdatingOneValueLoseNothing(): void
    {
        $id = $this->liveSession();
        self::warm('prod');
        $processes = [];

        for ($i = 0; $i < 20; ++$i) {
            $processes[] = $this->request('prod', 'POST', '/counter/increment', $id, $this->go('counter'));
        }

        $this->redis->set($this->go('counter'), '1');
        $answers = [];

        foreach ($processes as $process) {
            $result = $process->result(60.0);
            self::assertSame(200, $result['status'], (string) json_encode($result['errors'] ?? null));
            self::assertSame([], $result['cookies']);
            $answers[] = \is_string($result['body']) ? $result['body'] : '';
        }

        sort($answers, \SORT_NATURAL);
        self::assertSame(array_map(static fn (int $i): string => 'counter: '.$i, range(1, 20)), $answers, 'each request saw the value of the one before');
        self::assertSame(20, $this->attributes($id)['counter'] ?? null);

        $browser = $this->browser();
        self::sendId($browser, $id);
        $browser->request('GET', '/counter');
        self::assertSame('counter: 20', $browser->getResponse()->getContent());
    }

    public function testAValueHeldByGetLockedHoldsUpAnUpdateUntilItIsWritten(): void
    {
        $id = $this->liveSession();
        self::warm('prod');
        $lock = $this->lockKey($id, ['_sf2_attributes', 'item']);

        $holder = $this->request('prod', 'GET', '/locked/hold?ms=1500', $id);
        // the monotonic clock: a step of the wall clock cuts no wait short
        $deadline = hrtime(true) + 30 * 1_000_000_000;

        while (1 !== $this->redis->exists($lock)) {
            self::assertLessThan($deadline, hrtime(true), 'the holder took the lock');
            usleep(1_000);
        }

        $updater = $this->request('prod', 'GET', '/locked/update', $id);
        $held = $holder->result(60.0);
        $updated = $updater->result(60.0);

        self::assertSame(200, $held['status'], (string) json_encode($held['errors'] ?? null));
        self::assertSame(200, $updated['status'], (string) json_encode($updated['errors'] ?? null));
        $writingAt = self::decode($held['body'])['writingAt'] ?? null;
        $update = self::decode($updated['body']);
        self::assertIsFloat($writingAt);
        self::assertSame('held;updated;', $update['value'], 'the update read what the holder wrote');
        self::assertGreaterThan($writingAt, $update['at'], 'the update ended after the holder began to write');
        self::assertSame('held;updated;', $this->attributes($id)['item'] ?? null);
        self::assertSame(0, $this->redis->exists($lock));
    }

    /**
     * A session with one value, so the store has a document for its id.
     */
    private function liveSession(): string
    {
        $browser = $this->browser();
        $browser->request('GET', '/session/write?name=seen&value=yes');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::ensureKernelShutdown();

        return $id;
    }
}
