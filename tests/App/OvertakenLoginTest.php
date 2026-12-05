<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Tests\Store\SpyRedis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A form login whose id change another request of the same browser undoes,
 * through the firewall: the login is held up between the change's two steps
 * for longer than the lock lifetime, while a request on the old cookie runs
 * in a process of its own and finds the change too old.
 */
final class OvertakenLoginTest extends AppTestCase
{
    private const RETRIED = 'The session id could not be changed in time; it is changed once more, to another id.';

    private const DROPPED = 'The session id could not be changed, so what this request writes to the session from now on is not stored, but flash messages on the session it arrived with.';

    /**
     * How many second steps of an id change the login sent.
     */
    private int $arrivals = 0;

    /**
     * The document key of each new id the login tried.
     *
     * @var list<string>
     */
    private array $newKeys = [];

    /**
     * What each request on the old cookie answered.
     *
     * @var list<array<string, mixed>>
     */
    private array $seen = [];

    public function testALoginOvertakenOnceIsChangedOnceMoreAndOnlyTheNewIdIsSignedIn(): void
    {
        [$browser, $old, $page] = $this->loginPage();
        $this->overtake($browser, $old, 1);

        $this->submit($browser, $page);

        self::assertTrue($browser->getResponse()->isRedirect('http://localhost/home'), (string) $browser->getResponse()->getContent());
        self::assertSame(2, $this->arrivals, 'the change was tried once more');
        self::assertSame([['id' => $old, 'user' => null, 'note' => null]], $this->answers());
        self::assertCount(1, self::sessionCookies($browser));
        $new = $this->sessionId($browser);
        self::assertNotNull($new);
        self::assertNotSame($old, $new);
        self::assertSame($this->documentKey($new), $this->newKeys[1] ?? null);

        $attributes = $this->attributes($new);
        self::assertSame('sku-1', $attributes['cart'] ?? null, 'the earlier values moved with the session');
        self::assertIsString($attributes['_security_main'] ?? null);
        self::assertStringContainsString('alice', $attributes['_security_main']);
        self::assertNull($this->document($old));
        self::assertSame($new, $this->mark($old));
        $this->assertUndone($this->newKeys[0]);

        $logger = $this->logger($browser);
        self::assertSame([self::RETRIED], array_values(array_intersect($logger->messages('info'), [self::RETRIED])));
        self::assertNotContains(self::DROPPED, $logger->messages('warning'));

        self::sendId($browser, $new);
        $browser->request('GET', '/home');
        self::assertSame('user: alice', $browser->getResponse()->getContent());
        self::sendId($browser, $old);
        $browser->request('GET', '/home');
        self::assertSame('user: anonymous', $browser->getResponse()->getContent(), 'the old cookie is not signed in');
    }

    public function testALoginOvertakenTwiceFailsAndTheOldCookieIsNotSignedIn(): void
    {
        [$browser, $old, $page] = $this->loginPage();
        $this->overtake($browser, $old, 2);

        $this->submit($browser, $page);

        self::assertSame(500, $browser->getResponse()->getStatusCode());
        self::assertSame([], self::sessionCookies($browser), 'no cookie is sent');
        self::assertSame(2, $this->arrivals, 'the change was tried once more, and no more');
        self::assertSame(array_fill(0, 2, ['id' => $old, 'user' => null, 'note' => null]), $this->answers());

        $attributes = $this->attributes($old);
        self::assertArrayNotHasKey('_security_main', $attributes, 'the old id is not signed in');
        self::assertSame('sku-1', $attributes['cart'] ?? null, 'the earlier values are still there');
        self::assertIsString($attributes['_csrf/authenticate'] ?? null, 'the CSRF tokens were not cleared');
        self::assertNull($this->mark($old));
        self::assertCount(2, $this->newKeys);

        foreach ($this->newKeys as $key) {
            $this->assertUndone($key);
        }

        foreach ($this->keys() as $key) {
            self::assertStringNotContainsString(':moving', $key);
        }

        $warnings = $this->logger($browser)->messages('warning');
        self::assertSame([self::DROPPED], array_values(array_intersect($warnings, [self::DROPPED])), 'logged once');

        self::sendId($browser, $old);
        $browser->request('GET', '/home');
        self::assertSame('user: anonymous', $browser->getResponse()->getContent());
        self::assertSame([], self::sessionCookies($browser));

        // the next request of the same kernel writes again
        $browser->request('GET', '/session/write?name=note&value=after');
        self::assertSame('written', $browser->getResponse()->getContent());
        self::assertSame('after', $this->attributes($old)['note'] ?? null);
    }

    /**
     * Opens the login page on a cookie whose session already holds a value,
     * in a browser that keeps its kernel between requests.
     *
     * @return array{KernelBrowser, string, string} the browser, the id and the page
     */
    private function loginPage(): array
    {
        self::warm('held');
        $browser = $this->browser('held');
        $browser->disableReboot();
        $browser->request('GET', '/session/write?name=cart&value=sku-1');
        self::assertSame('written', $browser->getResponse()->getContent());
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        $browser->request('GET', '/login');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertSame($id, $this->sessionId($browser));

        return [$browser, $id, (string) $browser->getResponse()->getContent()];
    }

    /**
     * Holds the login up at each of the first $times second steps of an id
     * change, past the lock lifetime, while a request on the old cookie
     * runs.
     */
    private function overtake(KernelBrowser $browser, string $old, int $times): void
    {
        $spy = $browser->getContainer()->get('app.spy_redis');
        self::assertInstanceOf(SpyRedis::class, $spy);

        $spy->before = function (string $command, mixed ...$arguments) use ($old, $times): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' !== $command || !\is_string($function) || !str_ends_with($function, '_arrive')) {
                return;
            }

            // the new id's document key, the step's first key
            $this->newKeys[] = \is_string($arguments[2] ?? null) ? $arguments[2] : '';

            if (++$this->arrivals > $times) {
                return;
            }

            usleep((Kernel::HELD_LOCK_MS + 100) * 1_000);
            $this->seen[] = $this->request('held', 'GET', '/session/id', $old)->result();
        };
    }

    private function submit(KernelBrowser $browser, string $page): void
    {
        $browser->request('POST', '/login', [
            '_username' => 'alice',
            '_password' => Kernel::USERS['alice'],
            '_csrf_token' => self::formToken($page),
        ]);
    }

    /**
     * What the requests on the old cookie answered, each as the JSON of
     * /session/id.
     *
     * @return list<array<array-key, mixed>>
     */
    private function answers(): array
    {
        $answers = [];

        foreach ($this->seen as $result) {
            self::assertSame(200, $result['status'] ?? null, (string) json_encode($result));
            $answers[] = self::decode($result['body'] ?? null);
        }

        return $answers;
    }

    /**
     * A new id the change never reached: shut, without a document.
     */
    private function assertUndone(string $key): void
    {
        self::assertStringStartsWith($this->prefix.':{', $key);
        self::assertSame(0, $this->redis->exists($key), 'the new id holds no document');
        self::assertSame('0', $this->redis->get($key.':ended'), 'the new id is shut');
    }

    private function logger(KernelBrowser $browser): MemoryLogger
    {
        $logger = $browser->getContainer()->get('logger');
        self::assertInstanceOf(MemoryLogger::class, $logger);

        return $logger;
    }
}
