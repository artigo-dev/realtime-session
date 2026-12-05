<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\Tests\App\Money;

/**
 * Requests of one browser at the same time: this process and processes of
 * their own (Fixtures/request.php), each on a store of its own.
 */
final class ConcurrencyTest extends SessionTestCase
{
    public function testWritingDifferentAttributesLosesNothing(): void
    {
        $id = $this->liveId();
        $first = $this->request('write', $id, 'a', '50');
        $second = $this->request('write', $id, 'b', '50');
        $this->go($id);

        for ($i = 0; $i < 50; ++$i) {
            $session = $this->session($id);
            $session->set('c'.$i, $i);
            $session->save();
        }

        self::assertSame(['written' => 50], $first->result());
        self::assertSame(['written' => 50], $second->result());

        $expected = ['seed' => 'value'];

        foreach (['a', 'b', 'c'] as $name) {
            for ($i = 0; $i < 50; ++$i) {
                $expected[$name.$i] = $i;
            }
        }

        $stored = $this->storedAttributes($id) ?? [];
        ksort($expected);
        ksort($stored);
        self::assertSame($expected, $stored);
    }

    public function testUpdateLosesNoIncrement(): void
    {
        $id = $this->liveId(['counter' => 0]);
        $first = $this->request('update', $id, '60');
        $second = $this->request('update', $id, '60');
        $this->go($id);

        for ($i = 0; $i < 60; ++$i) {
            $session = $this->session($id);
            $session->update('counter', static function (mixed $counter): int {
                usleep(500);

                return (\is_int($counter) ? $counter : 0) + 1;
            });
            $session->save();
        }

        self::assertSame(['updated' => 60], $first->result());
        self::assertSame(['updated' => 60], $second->result());
        self::assertSame(180, $this->storedAttributes($id)['counter'] ?? null);
    }

    /**
     * Two requests at once, each changing its own field of one map four
     * levels down, again and again: every change of both is kept, and the
     * map's other field too.
     */
    public function testChangingDifferentFieldsOfADeepMapLosesNothing(): void
    {
        $id = $this->liveId(['checkout' => ['shipping' => ['address' => ['city' => 'Vienna']]]]);
        $first = $this->request('deep', $id, 'a', '100');
        $second = $this->request('deep', $id, 'b', '100');
        $this->go($id);

        self::assertSame(['updated' => 100], $first->result());
        self::assertSame(['updated' => 100], $second->result());
        self::assertSame(['a' => 100, 'b' => 100, 'city' => 'Vienna'], $this->address($id));
    }

    /**
     * Two requests at once, each adding to the same field four levels down
     * with update() many times: they take turns, and no addition is lost.
     */
    public function testUpdatingTheSameDeepFieldLosesNoIncrement(): void
    {
        $id = $this->liveId(['checkout' => ['shipping' => ['address' => ['city' => 'Vienna']]]]);
        $first = $this->request('deep', $id, 'visits', '100');
        $second = $this->request('deep', $id, 'visits', '100');
        $this->go($id);

        self::assertSame(['updated' => 100], $first->result());
        self::assertSame(['updated' => 100], $second->result());
        self::assertSame(['city' => 'Vienna', 'visits' => 200], $this->address($id));
    }

    /**
     * Two requests at once, each changing its own field of one stored
     * object by path again and again, the amount with increment() and the
     * currency with update(): every change of both is kept, and the object
     * reads back rebuilt.
     */
    public function testChangingDifferentFieldsOfAStoredObjectLosesNothing(): void
    {
        $id = $this->liveId(['price' => new Money(1999, 'EUR')]);
        $amount = $this->request('price', $id, 'amount', '100');
        $currency = $this->request('price', $id, 'currency', '100');
        $this->go($id);

        self::assertSame(['changed' => 100], $amount->result());
        self::assertSame(['changed' => 100], $currency->result());

        $expected = 'EUR';

        for ($i = 0; $i < 100; ++$i) {
            $expected = str_increment($expected);
        }

        self::assertSame(['__class' => Money::class, 'amount' => 2099, 'currency' => $expected], $this->storedAttributes($id)['price'] ?? null);
        self::assertEquals(new Money(2099, $expected), $this->session($id)->get('price'));
    }

    public function testGetLockedHoldsUpUpdateUntilRelease(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $holder = $this->request('hold', $id, '400', 'release');
        $this->go($id);
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $session = $this->session($id);
        $seen = null;
        $session->update('counter', static function (mixed $counter) use (&$seen): int {
            $seen = $counter;

            return 2;
        });
        $doneAt = microtime(true);

        $result = $holder->result();
        self::assertSame(1, $result['value']);
        self::assertIsFloat($result['releasedAt']);
        self::assertIsFloat($result['endsAt']);
        self::assertGreaterThanOrEqual($result['releasedAt'], $doneAt, 'held up until release()');
        self::assertLessThan($result['endsAt'], $doneAt, 'not until the end of the holding request');
        self::assertSame(1, $seen);
        self::assertSame(2, $this->storedAttributes($id)['counter'] ?? null);
    }

    public function testGetLockedHoldsUpUpdateUntilSet(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $holder = $this->request('hold', $id, '400', 'set');
        $this->go($id);
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $session = $this->session($id);
        $seen = null;
        $session->update('counter', static function (mixed $counter) use (&$seen): string {
            $seen = $counter;

            return 'updated';
        });
        $doneAt = microtime(true);

        $result = $holder->result();
        self::assertIsFloat($result['releasedAt']);
        self::assertIsFloat($result['endsAt']);
        self::assertGreaterThanOrEqual($result['releasedAt'], $doneAt, 'held up until set()');
        self::assertLessThan($result['endsAt'], $doneAt, 'not until the end of the holding request');
        self::assertSame('held', $seen, 'the update reads what the holder wrote');
        self::assertSame('updated', $this->storedAttributes($id)['counter'] ?? null);
    }

    /**
     * The map at checkout.shipping.address as stored, its fields by name:
     * two requests add them in either order.
     *
     * @return array<array-key, mixed>|null
     */
    private function address(string $id): ?array
    {
        $checkout = $this->storedAttributes($id)['checkout'] ?? null;
        $shipping = \is_array($checkout) ? $checkout['shipping'] ?? null : null;
        $address = \is_array($shipping) ? $shipping['address'] ?? null : null;

        if (!\is_array($address)) {
            return null;
        }

        ksort($address);

        return $address;
    }

    /**
     * Lets the fixtures started for the id begin.
     */
    private function go(string $id): void
    {
        $this->redis->set($this->signalKey('go', $id), '1', ['EX' => 60]);
    }
}
