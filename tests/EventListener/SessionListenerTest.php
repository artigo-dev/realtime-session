<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\EventListener;

use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Tests\FailingStore;
use Artigo\Session\Tests\ServiceContainer;
use Artigo\Session\Tests\SessionTestCase;
use Artigo\Session\Tests\TestLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionFactory;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\UnexpectedSessionUsageException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

// the listener's time() must be the fixed clock before the listener first runs
require_once __DIR__.'/Clock.php';

/**
 * Symfony's SessionListenerTest on RealtimeSessionListener: the cookie,
 * cache-control, stateless and usage cases. The cache-control, stateless and
 * usage cases keep their mocks of Symfony's Session; the cookie cases run on
 * RealtimeSessions in Redis, since the cookie is decided from what the store
 * answered.
 *
 * Changed:
 *  - testSessionCookieOptions: no option comes from PHP's session settings;
 *    they are set to other values to show it. A missing option takes
 *    Symfony's default, and "auto" for cookie_secure takes the request's
 *    scheme.
 *  - testSessionIsSavedWhenUnexpectedSessionExceptionThrown: the cookie is
 *    decided only for a RealtimeSession, so the mock of Symfony's Session is
 *    not asked for its id and name.
 *  - testSessionCookieSetWhenOtherNativeVariablesSet: a bag that is not this
 *    package's holds the value, in place of $_SESSION.
 *  - testUninitializedSessionUsingSessionFromRequest: a RealtimeSession that
 *    was never started, in place of a Session on PHP's native storage.
 *  - testGetSessionIsCalledOnce: a stub of HttpKernelInterface in place of
 *    KernelInterface, which needs symfony/dependency-injection.
 *
 * Left out: testPhpBridgeAlreadyStartedSession,
 * testSessionIdKeptByPhpFromAPreviousRequestIsIgnored, testReset and
 * testResetUnclosedSession, which start, read or reset PHP's own session;
 * this listener calls no PHP session function, and the testReset cases below
 * say what its reset() does.
 */
final class SessionListenerTest extends SessionTestCase
{
    protected function tearDown(): void
    {
        Clock::$now = null;

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $sessionOptions
     * @param array<string, mixed> $expectedSessionOptions
     */
    #[DataProvider('provideSessionOptions')]
    public function testSessionCookieOptions(array $sessionOptions, array $expectedSessionOptions, bool $https = false): void
    {
        $phpSettings = [
            'session.cookie_path' => '/php/',
            'session.cookie_domain' => 'php.example',
            'session.cookie_secure' => $https ? '0' : '1',
            'session.cookie_httponly' => '0',
            'session.cookie_samesite' => 'None',
        ];
        $previous = [];

        foreach ($phpSettings as $name => $value) {
            $previous[$name] = \ini_get($name);
            self::assertNotFalse(ini_set($name, $value));
        }

        try {
            $listener = $this->listener($sessionOptions);
            $kernel = $this->createStub(HttpKernelInterface::class);

            $request = $https ? Request::create('https://example.com/') : new Request();
            $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $request->getSession()->set('hello', 'world');

            $response = new Response();
            $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

            $cookies = $response->headers->getCookies();

            if ($sessionOptions['use_cookies'] ?? true) {
                self::assertCount(1, $cookies);
                self::assertSame('PHPSESSID', $cookies[0]->getName());
                self::assertSame($request->getSession()->getId(), $cookies[0]->getValue());
                self::assertSame($expectedSessionOptions['cookie_path'], $cookies[0]->getPath());
                self::assertSame($expectedSessionOptions['cookie_domain'], $cookies[0]->getDomain());
                self::assertSame($expectedSessionOptions['cookie_secure'], $cookies[0]->isSecure());
                self::assertSame($expectedSessionOptions['cookie_httponly'], $cookies[0]->isHttpOnly());
                self::assertSame($expectedSessionOptions['cookie_samesite'], $cookies[0]->getSameSite());
            } else {
                self::assertCount(0, $cookies);
            }
        } finally {
            foreach ($previous as $name => $value) {
                if (false !== $value) {
                    ini_set($name, $value);
                }
            }
        }
    }

    /**
     * @return \Generator<string, array{sessionOptions: array<string, mixed>, expectedSessionOptions: array<string, mixed>, https?: bool}>
     */
    public static function provideSessionOptions(): \Generator
    {
        yield 'samesite_default' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => '', 'cookie_secure' => true, 'cookie_httponly' => true],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => '', 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
        ];

        yield 'cookie_path_default' => [
            'sessionOptions' => ['cookie_domain' => '', 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => ['cookie_path' => '/', 'cookie_domain' => '', 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
        ];

        yield 'cookie_secure_default' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => '', 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => '', 'cookie_secure' => false, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
        ];

        yield 'cookie_secure_auto_on_http' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_httponly' => true, 'cookie_secure' => 'auto', 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => null, 'cookie_secure' => false, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
        ];

        yield 'cookie_secure_auto_on_https' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_httponly' => true, 'cookie_secure' => 'auto', 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => null, 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'https' => true,
        ];

        yield 'cookie_httponly_default' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => '', 'cookie_secure' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => '', 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
        ];

        yield 'cookie_domain' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => 'test.symfony', 'cookie_httponly' => true, 'cookie_secure' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => 'test.symfony', 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
        ];

        yield 'samesite_by_configuration' => [
            'sessionOptions' => ['cookie_path' => '/test/', 'cookie_httponly' => true, 'cookie_secure' => true, 'cookie_samesite' => Cookie::SAMESITE_STRICT],
            'expectedSessionOptions' => ['cookie_path' => '/test/', 'cookie_domain' => null, 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_STRICT],
        ];

        yield 'samesite_empty' => [
            'sessionOptions' => ['cookie_samesite' => ''],
            'expectedSessionOptions' => ['cookie_path' => '/', 'cookie_domain' => null, 'cookie_secure' => false, 'cookie_httponly' => true, 'cookie_samesite' => null],
        ];

        yield 'use_cookies_false' => [
            'sessionOptions' => ['use_cookies' => false, 'cookie_domain' => '', 'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX],
            'expectedSessionOptions' => [],
        ];
    }

    public function testSessionCookieWrittenNoCookieGiven(): void
    {
        $request = new Request();
        $listener = $this->listener();

        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $session = $request->getSession();
        $session->set('hello', 'world');

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        $sessionCookie = $cookies[0];

        self::assertSame('PHPSESSID', $sessionCookie->getName());
        self::assertNotEmpty($sessionCookie->getValue());
        self::assertFalse($sessionCookie->isCleared());
    }

    public function testSessionCookieNotWrittenCookieGiven(): void
    {
        $sessionId = $this->liveId();

        $request = new Request();
        $request->cookies->set('PHPSESSID', $sessionId);

        $listener = $this->listener();

        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $session = $request->getSession();
        self::assertSame($sessionId, $session->getId());
        $session->set('hello', 'world');

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame($sessionId, $session->getId());

        $cookies = $response->headers->getCookies();
        self::assertCount(0, $cookies);
    }

    public function testNewSessionIdIsNotOverwritten(): void
    {
        $newSessionId = $this->liveId();

        $request = new Request();
        $request->cookies->set('PHPSESSID', self::unusedId());

        $store = $this->store();
        $listener = $this->listener([], new class($newSessionId, new RealtimeSessionStorageFactory($store)) implements SessionStorageFactoryInterface {
            public function __construct(
                private readonly string $sessionId,
                private readonly RealtimeSessionStorageFactory $factory,
            ) {
            }

            public function createStorage(?Request $request): RealtimeSessionStorage
            {
                $storage = $this->factory->createStorage($request);
                $storage->setId($this->sessionId);

                return $storage;
            }
        });

        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $session = $request->getSession();
        self::assertSame($newSessionId, $session->getId());
        $session->set('hello', 'world');

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame($newSessionId, $session->getId());

        $cookies = $response->headers->getCookies();

        self::assertCount(1, $cookies);
        $sessionCookie = $cookies[0];

        self::assertSame('PHPSESSID', $sessionCookie->getName());
        self::assertSame($newSessionId, $sessionCookie->getValue());
    }

    public function testSessionCookieClearedWhenInvalidated(): void
    {
        $sessionId = $this->liveId();
        $request = new Request();
        $request->cookies->set('PHPSESSID', $sessionId);
        $listener = $this->listener();
        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $session = $request->getSession();
        $session->start();
        $sessionId = $session->getId();
        self::assertNotEmpty($sessionId);
        $session->set('hello', 'world');

        $session->invalidate();

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        $sessionCookie = $cookies[0];

        self::assertSame('PHPSESSID', $sessionCookie->getName());
        self::assertTrue($sessionCookie->isCleared());
    }

    public function testSessionCookieNotClearedWhenOtherVariablesSet(): void
    {
        $sessionId = $this->liveId();
        $request = new Request();
        $request->cookies->set('PHPSESSID', $sessionId);
        $listener = $this->listener();
        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $session = $request->getSession();
        $session->start();
        $sessionId = $session->getId();
        self::assertNotEmpty($sessionId);

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $cookies = $response->headers->getCookies();
        self::assertCount(0, $cookies);
    }

    public function testSessionCookieSetWhenOtherNativeVariablesSet(): void
    {
        $request = new Request();
        $container = new ServiceContainer();
        $listener = new RealtimeSessionListener($container);
        $factory = new RealtimeSessionFactory(new RequestStack(), new RealtimeSessionStorageFactory($this->store()));
        $container->set('session_factory', new class($factory) implements SessionFactoryInterface {
            public function __construct(
                private readonly RealtimeSessionFactory $factory,
            ) {
            }

            public function createSession(): SessionInterface
            {
                $session = $this->factory->createSession();
                $bag = new AttributeBag('_app_native');
                $bag->setName('app');
                $session->registerBag($bag);

                return $session;
            }
        });
        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $session = $request->getSession();
        $session->start();
        $sessionId = $session->getId();
        self::assertNotEmpty($sessionId);
        $bag = $session->getBag('app');
        self::assertInstanceOf(AttributeBag::class, $bag);
        $bag->set('hello', 'world');

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        $sessionCookie = $cookies[0];

        self::assertSame('PHPSESSID', $sessionCookie->getName());
        self::assertSame($sessionId, $sessionCookie->getValue());
        self::assertFalse($sessionCookie->isCleared());
    }

    public function testOnlyTriggeredOnMainRequest(): void
    {
        $listener = new RealtimeSessionListener();

        $event = $this->createMock(RequestEvent::class);
        $event->expects(self::once())->method('isMainRequest')->willReturn(false);
        $event->expects(self::never())->method('getRequest');

        // sub request
        $listener->onKernelRequest($event);
    }

    public function testSessionIsSet(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::exactly(1))->method('getName')->willReturn('PHPSESSID');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);
        $container->set('request_stack', new RequestStack());

        $request = new Request();
        $listener = new RealtimeSessionListener($container);

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelRequest($event);

        self::assertTrue($request->hasSession());
        self::assertSame($session, $request->getSession());
    }

    public function testSessionUsesFactory(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::exactly(1))->method('getName')->willReturn('PHPSESSID');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $request = new Request();
        $listener = new RealtimeSessionListener($container);

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelRequest($event);

        self::assertTrue($request->hasSession());
        self::assertSame($session, $request->getSession());
    }

    public function testUsesFactoryWhenNeeded(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getName')->willReturn('foo');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $request = new Request();
        $listener = new RealtimeSessionListener($container);

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($event);

        $request->getSession();

        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
        $listener->onKernelResponse($event);
    }

    public function testDontUsesFactoryWhenSessionIsNotUsed(): void
    {
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::never())->method('createSession');

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $request = new Request();
        $listener = new RealtimeSessionListener($container);

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($event);

        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
        $listener->onKernelResponse($event);
    }

    public function testResponseIsPrivateIfSessionStarted(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);
        $session->expects(self::once())->method('getName')->willReturn('foo');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $listener = new RealtimeSessionListener($container);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $request->getSession();

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertTrue($response->headers->has('Expires'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame('0', $response->headers->getCacheControlDirective('max-age'));
        self::assertLessThanOrEqual(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), new \DateTimeImmutable((string) $response->headers->get('Expires')));
        self::assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testResponseIsStillPublicIfSessionStartedAndHeaderPresent(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);

        $container = new ServiceContainer();

        $listener = new RealtimeSessionListener($container);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->setSession($session);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $response = new Response();
        $response->setSharedMaxAge(60);
        $response->cacheControl('CDN')->setMaxAge(3600);
        $response->headers->set(RealtimeSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->has('Expires'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame('60', $response->headers->getCacheControlDirective('s-maxage'));
        self::assertSame('max-age=3600', $response->headers->get('CDN-Cache-Control'));
        self::assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testSessionSaveAndResponseHasSessionCookie(): void
    {
        $session = $this->session();
        $session->set('hello', 'world');

        $container = new ServiceContainer();

        $listener = new RealtimeSessionListener($container);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->setSession($session);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertFalse($session->isStarted(), 'saved');
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame('PHPSESSID', $cookies[0]->getName());
        self::assertSame($session->getId(), $cookies[0]->getValue());
    }

    public function testUninitializedSessionUsingSessionFromRequest(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $response = new Response();
        $response->setSharedMaxAge(60);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        $request = new Request();
        $request->setSession($this->session());

        $listener = new RealtimeSessionListener(new ServiceContainer());
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertFalse($response->headers->has('Expires'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame('60', $response->headers->getCacheControlDirective('s-maxage'));
        self::assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testUninitializedSessionWithoutInitializedSession(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $response = new Response();
        $response->setSharedMaxAge(60);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        $container = new ServiceContainer();

        $listener = new RealtimeSessionListener($container);
        $listener->onKernelResponse(new ResponseEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertFalse($response->headers->has('Expires'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame('60', $response->headers->getCacheControlDirective('s-maxage'));
    }

    public function testResponseHeadersMaxAgeAndExpiresNotBeOverriddenIfSessionStarted(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);
        $session->expects(self::once())->method('getName')->willReturn('foo');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $listener = new RealtimeSessionListener($container);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $request->getSession();

        $response = new Response();
        $response->setPrivate();
        $response->setMaxAge(600);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertTrue($response->headers->has('expires'));
        self::assertEqualsWithDelta(time() + 600, $response->getExpires()?->getTimestamp(), 1);
        self::assertFalse($response->headers->has('max-age'));
        self::assertSame('600', $response->headers->getCacheControlDirective('max-age'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testResponseHeadersMaxAgeAndExpiresDefaultValuesIfSessionStarted(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);

        $container = new ServiceContainer();

        $listener = new RealtimeSessionListener($container);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->setSession($session);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertTrue($response->headers->has('expires'));
        self::assertEqualsWithDelta(time(), $response->getExpires()?->getTimestamp(), 1);
        self::assertFalse($response->headers->has('max-age'));
        self::assertSame('0', $response->headers->getCacheControlDirective('max-age'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testResponseExpiresIsComputedFromNowIfSessionStarted(): void
    {
        Clock::$now = 1234567890;

        $session = $this->createStub(Session::class);
        $session->method('getUsageIndex')->willReturn(1);

        $listener = new RealtimeSessionListener(new ServiceContainer());
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->setSession($session);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $response = new Response();
        $response->setPrivate();
        $response->setMaxAge(600);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame('Fri, 13 Feb 2009 23:41:30 GMT', $response->headers->get('Expires'));
    }

    public function testResponseHeadersExpiresDuringTheRepeatedHourOfADaylightSavingTimeChange(): void
    {
        $defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        // 2026-11-01 01:38:00 PST, the second 01:38:00 of that day
        Clock::$now = 1793525880;

        try {
            $session = $this->createMock(Session::class);
            $session->expects(self::once())->method('getUsageIndex')->willReturn(1);

            $listener = new RealtimeSessionListener(new ServiceContainer());
            $kernel = $this->createStub(HttpKernelInterface::class);

            $request = new Request();
            $request->setSession($session);
            $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

            $response = new Response();
            $response->setMaxAge(600);
            $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

            self::assertSame('Sun, 01 Nov 2026 09:48:00 GMT', $response->headers->get('expires'));
        } finally {
            date_default_timezone_set($defaultTimezone);
        }
    }

    public function testPrivateResponseMaxAgeIsRespectedIfSessionStarted(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);

        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);
        $request = new Request([], [], [], [], [], ['SERVER_PROTOCOL' => 'HTTP/1.0']);
        $request->setSession($session);

        $response = new Response();
        $response->headers->set('Cache-Control', 'no-cache');
        $response->prepare($request);

        $listener = new RealtimeSessionListener(new ServiceContainer());
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame(0, $response->getMaxAge());
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertLessThanOrEqual(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), new \DateTimeImmutable((string) $response->headers->get('Expires')));
        self::assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testTargetedCacheControlIsPrivateIfSessionStarted(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);

        $listener = new RealtimeSessionListener(new ServiceContainer());
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->setSession($session);

        $response = new Response();
        $response->setPublic()->setMaxAge(300);
        $response->cacheControl('CDN')->setMaxAge(3600)->setStaleIfError(86400);
        $response->headers->set('Cloudflare-CDN-Cache-Control', 'max-age=7200');

        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame('max-age=0, must-revalidate, private', $response->headers->get('Cache-Control'));
        self::assertSame('max-age=0, must-revalidate, private', $response->headers->get('CDN-Cache-Control'));
        self::assertSame(['max-age=0, must-revalidate, private'], $response->headers->allPreserveCase()['Cloudflare-CDN-Cache-Control'] ?? null);
    }

    public function testSurrogateMainRequestIsPublic(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::exactly(1))->method('getName')->willReturn('PHPSESSID');
        $session->expects(self::exactly(2))->method('getUsageIndex')->willReturn(0, 1);
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $listener = new RealtimeSessionListener($container);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $response = new Response();
        $response->setCache(['public' => true, 'max_age' => 30]);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertTrue($request->hasSession());

        $subRequest = clone $request;
        self::assertSame($request->getSession(), $subRequest->getSession());
        $listener->onKernelRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::MAIN_REQUEST));
        $listener->onKernelResponse(new ResponseEvent($kernel, $subRequest, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertFalse($response->headers->has('Expires'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame('30', $response->headers->getCacheControlDirective('max-age'));

        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertSame('0', $response->headers->getCacheControlDirective('max-age'));

        self::assertTrue($response->headers->has('Expires'));
        self::assertLessThanOrEqual(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), new \DateTimeImmutable((string) $response->headers->get('Expires')));
    }

    public function testGetSessionIsCalledOnce(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::exactly(1))->method('getName')->willReturn('PHPSESSID');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $requestStack = new RequestStack();
        $requestStack->push($mainRequest = new Request([], [], [], [], [], ['HTTPS' => 'on']));

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);
        $container->set('request_stack', $requestStack);

        $event = new RequestEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST);

        $listener = new RealtimeSessionListener($container);
        $listener->onKernelRequest($event);

        $subRequest = $mainRequest->duplicate();
        // at this point both main and subrequest have a closure to build the session

        $mainRequest->getSession();

        // the sub request's closure hands out the same session
        $subRequest->getSession();
    }

    public function testGetSessionSetsSessionOnMainRequest(): void
    {
        $mainRequest = new Request();
        $listener = $this->listener();

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $mainRequest, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($event);

        self::assertFalse($mainRequest->hasSession(true));

        $subRequest = $mainRequest->duplicate();

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $subRequest, HttpKernelInterface::SUB_REQUEST);
        $listener->onKernelRequest($event);

        $session = $subRequest->getSession();

        self::assertTrue($mainRequest->hasSession(true));
        self::assertSame($session, $mainRequest->getSession());
    }

    public function testSessionUsageExceptionIfStatelessAndSessionUsed(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);
        $session->expects(self::once())->method('getName')->willReturn('foo');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $listener = new RealtimeSessionListener($container, true);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->attributes->set('_stateless', true);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->getSession();

        $this->expectException(UnexpectedSessionUsageException::class);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
    }

    public function testSessionUsageLogIfStatelessAndSessionUsed(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('getName')->willReturn('foo');
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(1))->method('warning');

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);
        $container->set('logger', $logger);

        $listener = new RealtimeSessionListener($container, false);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->attributes->set('_stateless', true);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->getSession();

        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
    }

    public function testSessionIsSavedWhenUnexpectedSessionExceptionThrown(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('isStarted')->willReturn(true);
        $session->expects(self::once())->method('getUsageIndex')->willReturn(1);
        $session->expects(self::exactly(1))->method('save');
        $sessionFactory = $this->createMock(SessionFactory::class);
        $sessionFactory->expects(self::once())->method('createSession')->willReturn($session);

        $container = new ServiceContainer();
        $container->set('session_factory', $sessionFactory);

        $listener = new RealtimeSessionListener($container, true);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = new Request();
        $request->attributes->set('_stateless', true);

        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->getSession();

        $response = new Response();
        $this->expectException(UnexpectedSessionUsageException::class);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
    }

    public function testSessionUsageCallbackWhenDebugAndStateless(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('isStarted')->willReturn(true);
        $session->expects(self::exactly(1))->method('save');

        $requestStack = new RequestStack();

        $request = new Request();
        $request->attributes->set('_stateless', true);

        $requestStack->push(new Request());
        $requestStack->push($request);
        $requestStack->push($subRequest = new Request());
        $subRequest->setSession($session);

        $collected = 0;

        $container = new ServiceContainer();
        $container->set('request_stack', $requestStack);
        $container->set('session_collector', static function () use (&$collected): void {
            ++$collected;
        });

        try {
            (new RealtimeSessionListener($container, true))->onSessionUsage();
            self::fail('The use was not refused.');
        } catch (UnexpectedSessionUsageException) {
            self::assertSame(1, $collected);
        }
    }

    public function testSessionUsageCallbackWhenNoDebug(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('isStarted')->willReturn(true);
        $session->expects(self::exactly(0))->method('save');

        $request = new Request();
        $request->attributes->set('_stateless', true);
        $request->setSession($session);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $container = new ServiceContainer();
        $container->set('request_stack', $requestStack);
        $container->set('session_collector', static function (): void {
            self::fail('The use was collected without debug.');
        });

        (new RealtimeSessionListener($container))->onSessionUsage();
    }

    public function testSessionUsageCallbackWhenNoStateless(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('isStarted')->willReturn(true);
        $session->expects(self::never())->method('save');

        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $requestStack->push($request = new Request());
        $request->setSession($session);

        $container = new ServiceContainer();
        $container->set('request_stack', $requestStack);

        (new RealtimeSessionListener($container, true))->onSessionUsage();
    }

    public function testTheEventsAndPrioritiesAreSymfonys(): void
    {
        self::assertSame([
            KernelEvents::REQUEST => ['onKernelRequest', 128],
            KernelEvents::RESPONSE => ['onKernelResponse', -1000],
            KernelEvents::TERMINATE => ['onKernelTerminate', -2048],
        ], RealtimeSessionListener::getSubscribedEvents());
        self::assertSame(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, RealtimeSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);
    }

    public function testTheResponseOfASubRequestIsLeftAlone(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::never())->method('save');
        $session->expects(self::never())->method('getUsageIndex');
        $session->method('isStarted')->willReturn(true);

        $request = new Request();
        $request->setSession($session);
        $response = (new Response())->setPublic()->setMaxAge(60);

        $listener = new RealtimeSessionListener(new ServiceContainer());
        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST, $response));

        self::assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    /**
     * The store of the first session fails at the reset, its connection lost
     * say: the reset throws nothing, the failure is logged once, and the
     * session after it is reset and gives its lock back all the same.
     */
    public function testResetResetsEverySessionAndThrowsNothingWhenAStoreFails(): void
    {
        $logger = new TestLogger();
        [$listener, $firstSession, $secondSession, $lock] = $this->twoSessionsTheFirstOnAFailingStore($logger);

        try {
            $listener->reset();
        } catch (\Throwable $e) {
            self::fail('the reset threw: '.$e->getMessage());
        }

        self::assertSame('', $firstSession->getId());
        self::assertSame('', $secondSession->getId());
        self::assertFalse($this->exists($lock), 'the session after the failing one gave its lock back');
        self::assertSame(['The session store could not give back its locks at the reset; they expire by themselves: The connection was lost.'], $logger->messages('warning'));

        // the next reset has nothing left to reset
        $listener->reset();
        self::assertCount(1, $logger->messages('warning'));
    }

    /**
     * The logger fails as well while the storage tells the failure of its
     * store: the storage forgets the request all the same, and the reset
     * goes on with the next session and throws nothing.
     */
    public function testResetGoesOnWhenTheLoggerOfAFailingStoreFailsToo(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('The log cannot be written.');
            }
        };
        [$listener, $firstSession, $secondSession, $lock] = $this->twoSessionsTheFirstOnAFailingStore($logger);

        try {
            $listener->reset();
        } catch (\Throwable $e) {
            self::fail('the reset threw: '.$e->getMessage());
        }

        self::assertSame('', $firstSession->getId());
        self::assertSame('', $secondSession->getId());
        self::assertFalse($this->exists($lock), 'the session after the failing one gave its lock back');
    }

    public function testWithoutASessionFactoryNoSessionIsMade(): void
    {
        $listener = new RealtimeSessionListener(new ServiceContainer());
        $request = new Request();
        $listener->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->expectException(\LogicException::class);
        $request->getSession();
    }

    public function testACookieThatHoldsNoIdCountsAsNone(): void
    {
        foreach (['', 'short', str_repeat('a', 31).'-', str_repeat('a', 33), self::unusedId()."\n"] as $value) {
            $request = new Request();
            $request->cookies->set('PHPSESSID', $value);
            $listener = $this->listener();
            $kernel = $this->createStub(HttpKernelInterface::class);
            $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

            self::assertSame('', $request->getSession()->getId(), $value);
            self::assertSame([], $this->keysOf($value));
        }

        // a cookie sent as an array
        $request = new Request([], [], [], ['PHPSESSID' => ['a' => 'b']]);
        $listener = $this->listener();
        $listener->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertSame('', $request->getSession()->getId());
    }

    public function testAnUnknownSameSiteIsRefused(): void
    {
        $listener = $this->listener(['cookie_samesite' => 'sometimes']);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = new Request();
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->getSession()->set('hello', 'world');

        $this->expectException(\InvalidArgumentException::class);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
    }

    public function testTheCookieLifetimeComesFromTheOptionsOrTheIdChange(): void
    {
        Clock::$now = 1_800_000_000;
        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener = $this->listener(['cookie_lifetime' => 3600]);
        $request = new Request();
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->getSession()->set('hello', 'world');
        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame(1_800_003_600, $response->headers->getCookies()[0]->getExpiresTime());

        $request = new Request();
        $request->cookies->set('PHPSESSID', $this->liveId());
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->getSession()->migrate(true, 60);
        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame(1_800_000_060, $response->headers->getCookies()[0]->getExpiresTime());
    }

    public function testResetGivesBackTheLocksAndForgetsTheIds(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $listener = $this->listener();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = new Request();
        $request->cookies->set('PHPSESSID', $id);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $session = $request->getSession();
        self::assertInstanceOf(RealtimeSession::class, $session);
        $session->getLocked('counter');
        self::assertTrue($this->exists($this->documentKey($id).':lock:["_sf2_attributes","counter"]'));

        $listener->reset();

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","counter"]'));
        self::assertSame('', $session->getId());
        self::assertNull($session->getStorage()->getSavedStatus());
    }

    /**
     * A lock taken after the save, by a listener of kernel.terminate say, is
     * given back when the request terminates, in a process that is never
     * reset; the session is left as it is.
     */
    public function testTerminateGivesBackTheLocksTakenAfterTheSave(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $listener = $this->listener();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = new Request();
        $request->cookies->set('PHPSESSID', $id);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $session = $request->getSession();
        self::assertInstanceOf(RealtimeSession::class, $session);
        $session->set('counter', 2);
        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $session->getLocked('counter');
        $lock = $this->documentKey($id).':lock:["_sf2_attributes","counter"]';
        self::assertTrue($this->exists($lock));

        $listener->onKernelTerminate(new TerminateEvent($kernel, $request, $response));

        self::assertFalse($this->exists($lock));
        self::assertSame($id, $session->getId());
        self::assertSame(2, $this->storedAttributes($id)['counter'] ?? null);
    }

    public function testTerminateRunsAfterTheOtherListeners(): void
    {
        $terminate = RealtimeSessionListener::getSubscribedEvents()[KernelEvents::TERMINATE] ?? null;

        self::assertSame(['onKernelTerminate', -2048], $terminate);
    }

    /**
     * A listener that handed out two sessions: the first on a store that
     * fails every call but touch(), the second on a working one, holding a
     * lock.
     *
     * @return array{RealtimeSessionListener, RealtimeSession, RealtimeSession, string} the listener, the sessions and the
     *                                                                                  key of the second one's lock
     */
    private function twoSessionsTheFirstOnAFailingStore(LoggerInterface $logger): array
    {
        $stores = [new FailingStore($this->store()), $this->store()];
        $factory = new RealtimeSessionStorageFactory(static function () use (&$stores): SessionStoreInterface {
            $store = array_shift($stores);
            self::assertNotNull($store);

            return $store;
        }, logger: $logger);
        $listener = $this->listener([], $factory);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $first = new Request();
        $first->cookies->set('PHPSESSID', $this->liveId());
        $listener->onKernelRequest(new RequestEvent($kernel, $first, HttpKernelInterface::MAIN_REQUEST));
        $firstSession = $first->getSession();
        $id = $this->liveId(['counter' => 1]);
        $second = new Request();
        $second->cookies->set('PHPSESSID', $id);
        $listener->onKernelRequest(new RequestEvent($kernel, $second, HttpKernelInterface::MAIN_REQUEST));
        $secondSession = $second->getSession();
        self::assertInstanceOf(RealtimeSession::class, $firstSession);
        self::assertInstanceOf(RealtimeSession::class, $secondSession);
        $secondSession->getLocked('counter');
        $lock = $this->documentKey($id).':lock:["_sf2_attributes","counter"]';
        self::assertTrue($this->exists($lock));

        return [$listener, $firstSession, $secondSession, $lock];
    }
}
