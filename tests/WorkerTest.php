<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Requests one after another in one process, as a worker runtime serves
 * them: the services stay, reset() runs between two requests, and nothing of
 * one request reaches the next.
 */
final class WorkerTest extends SessionTestCase
{
    private HttpKernel $kernel;

    private RealtimeSessionListener $listener;

    private RequestStack $requestStack;

    /**
     * What the controller of the next request does with the session.
     *
     * @var \Closure(RealtimeSession): mixed
     */
    private \Closure $controller;

    /**
     * What the controller answered in the last request.
     */
    private mixed $answer = null;

    /**
     * Whether the last request takes a lock after its response was sent.
     */
    private bool $lockInTerminate = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requestStack = new RequestStack();
        $container = new ServiceContainer();
        $this->listener = new RealtimeSessionListener($container);
        $container->set('request_stack', $this->requestStack);
        $container->set('session_factory', new RealtimeSessionFactory(
            $this->requestStack,
            new RealtimeSessionStorageFactory($this->store()),
            $this->listener->onSessionUsage(...),
        ));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($this->listener);
        $dispatcher->addListener(KernelEvents::TERMINATE, function (TerminateEvent $event): void {
            if ($this->lockInTerminate) {
                $session = $event->getRequest()->getSession();
                self::assertInstanceOf(RealtimeSession::class, $session);
                // work after the response, on a session saved already
                $session->getLocked('visits');
            }
        });

        $this->kernel = new HttpKernel($dispatcher, new ControllerResolver(), $this->requestStack, new ArgumentResolver());
        $this->controller = static fn (RealtimeSession $session): mixed => null;
    }

    public function testNothingOfOneRequestReachesTheNext(): void
    {
        // the first browser signs in, and the request locks a value after its response
        $first = $this->serve(new Request(), static function (RealtimeSession $session): string {
            $session->set('user', 'first-user');
            $session->increment('visits');

            return $session->getId();
        }, lockInTerminate: true);

        $firstId = $this->answer;
        self::assertIsString($firstId);
        self::assertSame(['PHPSESSID='.$firstId.'; path=/; httponly; samesite=lax'], $this->setCookies($first));
        self::assertFalse($this->exists($this->documentKey($firstId).':lock:["_sf2_attributes","visits"]'), 'reset() gave the lock back');
        self::assertNull($this->requestStack->getCurrentRequest());

        // another browser, without a cookie
        $second = $this->serve(new Request(), static fn (RealtimeSession $session): array => [$session->getId(), $session->all(), $session->getFlashBag()->peekAll()]);

        self::assertIsArray($this->answer);
        self::assertSame('', $this->answer[0], 'no id is carried over');
        self::assertSame([], $this->answer[1]);
        self::assertSame([], $this->answer[2]);
        self::assertSame([], $this->setCookies($second));

        // the first browser again: the value its last request locked is free
        $request = new Request();
        $request->cookies->set('PHPSESSID', $firstId);
        $startedAt = hrtime(true);
        $third = $this->serve($request, static fn (RealtimeSession $session): array => [
            $session->getId(),
            $session->get('user'),
            $session->update('visits', static fn (mixed $visits): int => (\is_int($visits) ? $visits : 0) + 1),
        ]);

        self::assertLessThan(1.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame([$firstId, 'first-user', 2], $this->answer);
        self::assertSame([], $this->setCookies($third));
    }

    public function testAnEndedIdOfOneRequestIsNotTheNextOnes(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $request = new Request();
        $request->cookies->set('PHPSESSID', $id);

        // a logout
        $logout = $this->serve($request, static function (RealtimeSession $session): void {
            $session->invalidate();
        });
        self::assertCount(1, $this->setCookies($logout));
        self::assertStringStartsWith('PHPSESSID=deleted;', $this->setCookies($logout)[0]);

        // the next request in the worker is a new browser that signs in
        $login = $this->serve(new Request(), static function (RealtimeSession $session): bool {
            $session->set('user', 'second-user');

            return $session->isEnded();
        });

        self::assertFalse($this->answer);
        self::assertCount(1, $this->setCookies($login));
        self::assertStringNotContainsString($id, $this->setCookies($login)[0]);
    }

    /**
     * The store saw the document in the first request; the second takes the
     * id up anew, as a process of its own would.
     */
    public function testWhatTheStoreLearntInOneRequestIsNotTheNextOnes(): void
    {
        $this->serve(new Request(), static function (RealtimeSession $session): string {
            $session->set('user', 'first-user');

            return $session->getId();
        });
        $id = $this->answer;
        self::assertIsString($id);
        // the document gone, as at its expiry
        $this->redis->del($this->documentKey($id));

        $request = new Request();
        $request->cookies->set('PHPSESSID', $id);
        $response = $this->serve($request, static function (RealtimeSession $session): array {
            $session->set('user', 'second-user');

            return [$session->isEnded(), $session->getId()];
        });

        self::assertIsArray($this->answer);
        self::assertFalse($this->answer[0], 'the id is not taken for ended');
        self::assertNotSame($id, $this->answer[1], 'the write went to a fresh id');
        self::assertCount(1, $this->setCookies($response));
        self::assertSame([], $this->keysOf($id));
    }

    /**
     * One request through the kernel, then the reset a worker runtime does.
     *
     * @param \Closure(RealtimeSession): mixed $controller
     */
    private function serve(Request $request, \Closure $controller, bool $lockInTerminate = false): Response
    {
        $this->controller = $controller;
        $this->lockInTerminate = $lockInTerminate;
        $request->attributes->set('_controller', function (Request $request): Response {
            $session = $request->getSession();
            self::assertInstanceOf(RealtimeSession::class, $session);
            $this->answer = ($this->controller)($session);

            return new Response('ok');
        });

        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        $this->listener->reset();

        return $response;
    }

    /**
     * @return list<string>
     */
    private function setCookies(Response $response): array
    {
        return array_map(strval(...), $response->headers->all('set-cookie'));
    }
}
