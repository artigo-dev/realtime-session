<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One booted kernel serving two users' requests in turn, as a worker does:
 * the kernel resets its services between two requests, and nothing of one
 * request reaches the next, neither the id, nor a lock, nor what the store
 * answered.
 */
final class WorkerTest extends AppTestCase
{
    private Kernel $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->worker = new Kernel('prod', false);
        $this->worker->boot();
    }

    protected function tearDown(): void
    {
        if (isset($this->worker)) {
            $this->worker->shutdown();
        }

        parent::tearDown();
    }

    public function testTwoUsersThroughOneKernelShareNothing(): void
    {
        $alice = $this->signIn('alice');

        // a lock taken after the response went out
        $taken = LockOnTerminateListener::$taken;
        $response = $this->send('GET', '/terminate-lock?note=from-alice', $alice);
        self::assertSame('noted', $response->getContent());
        self::assertSame($taken + 1, LockOnTerminateListener::$taken);
        $lock = $this->lockKey($alice, ['_sf2_attributes', 'cart']);
        self::assertSame(0, $this->redis->exists($lock), 'the end of the request gave the lock back');

        // a visitor without a cookie
        $response = $this->send('GET', '/session/id');
        self::assertSame(['id' => '', 'user' => null, 'note' => null], self::decode($response->getContent()));
        self::assertSame([], $response->headers->all('set-cookie'));

        $bob = $this->signIn('bob');
        self::assertNotSame($alice, $bob);

        $response = $this->send('GET', '/session/id', $bob);
        self::assertSame(['id' => $bob, 'user' => 'bob', 'note' => null], self::decode($response->getContent()));
        self::assertSame([], $response->headers->all('set-cookie'));

        $response = $this->send('GET', '/session/id', $alice);
        self::assertSame(['id' => $alice, 'user' => 'alice', 'note' => 'from-alice'], self::decode($response->getContent()));
        self::assertSame([], $response->headers->all('set-cookie'));

        // bob signs out; alice's next request is answered as before
        $response = $this->send('GET', '/logout', $bob);
        self::assertStringStartsWith(self::COOKIE.'=deleted;', $response->headers->all('set-cookie')[0] ?? '');
        $response = $this->send('GET', '/session/id', $alice);
        self::assertSame('alice', self::decode($response->getContent())['user'] ?? null);
        self::assertSame([], $response->headers->all('set-cookie'), 'no cookie cleared from the request before');

        $response = $this->send('GET', '/session/id', $bob);
        self::assertSame(['id' => $bob, 'user' => null, 'note' => null], self::decode($response->getContent()));
        self::assertSame([], $response->headers->all('set-cookie'));

        foreach ($this->keys() as $key) {
            self::assertStringNotContainsString(':lock:', $key);
        }
    }

    /**
     * Signs in by the login form; answers the session id.
     */
    private function signIn(string $user): string
    {
        $page = $this->send('GET', '/login');
        $id = self::cookie($page);
        self::assertNotNull($id);

        $response = $this->send('POST', '/login', $id, [
            '_username' => $user,
            '_password' => Kernel::USERS[$user],
            '_csrf_token' => self::formToken((string) $page->getContent()),
        ]);
        self::assertTrue($response->isRedirect('http://localhost/home'));
        $signedIn = self::cookie($response);
        self::assertNotNull($signedIn);

        return $signedIn;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function send(string $method, string $uri, ?string $id = null, array $parameters = []): Response
    {
        $request = Request::create($uri, $method, $parameters, null === $id ? [] : [self::COOKIE => $id]);
        $response = $this->worker->handle($request);
        $this->worker->terminate($request, $response);

        return $response;
    }

    private static function cookie(Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (self::COOKIE === $cookie->getName() && !$cookie->isCleared()) {
                return $cookie->getValue();
            }
        }

        return null;
    }
}
