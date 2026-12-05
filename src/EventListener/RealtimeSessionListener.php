<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\EventListener;

use Artigo\Session\RealtimeSession;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\UnexpectedSessionUsageException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sets the session onto the main request and saves it on the response, in
 * place of Symfony's session listener, without any PHP session function.
 *
 * The cookie is decided from what the store answered when the session was
 * saved: for an ended id nothing is sent or cleared, since the browser may
 * already hold the cookie of the id that replaced it; an empty session has
 * the request's cookie cleared, unless another request ended that id, for
 * the same reason; a live one under another id than the request's cookie
 * has its cookie sent. A request whose id change failed sends and clears
 * nothing. The cookie's options come from the configuration given here.
 *
 * As Symfony's listener does, a response is made private when the session was
 * used, unless the response carries the NO_AUTO_CACHE_CONTROL_HEADER, and a
 * use on a request declared stateless is an error in debug and a warning
 * otherwise.
 *
 * When the request terminates, after the other listeners of kernel.terminate,
 * every lock the sessions it handed out still hold is given back.
 *
 * The container is looked up for "session_factory", and optionally "logger",
 * "request_stack" and "session_collector", as Symfony's listener does.
 */
final class RealtimeSessionListener implements EventSubscriberInterface, ResetInterface
{
    public const NO_AUTO_CACHE_CONTROL_HEADER = AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER;

    /**
     * The sessions handed out since the last reset(), so that reset() gives
     * back their locks.
     *
     * @var list<RealtimeSession>
     */
    private array $sessions = [];

    /**
     * @param array<string, mixed> $sessionOptions cookie_lifetime, cookie_path, cookie_domain, cookie_secure (true, false or
     *                                             'auto' for the request's scheme), cookie_httponly, cookie_samesite and
     *                                             use_cookies, as in Symfony's session configuration
     */
    public function __construct(
        private readonly ?ContainerInterface $container = null,
        private readonly bool $debug = false,
        private readonly array $sessionOptions = [],
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if ($request->hasSession()) {
            return;
        }

        $request->setSessionFactory(function () use ($request): SessionInterface {
            // one session even when the request, and this factory with it, is cloned
            static $session = null;

            if (!$session instanceof SessionInterface) {
                $session = $this->createSession();
                $request->setSession($session);

                // an id set by the storage factory stays
                if (!$session->isStarted() && '' === $session->getId() && null !== $id = self::cookieId($request, $session->getName())) {
                    $session->setId($id);
                }
            }

            return $session;
        });
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $autoCacheControl = !$response->headers->has(self::NO_AUTO_CACHE_CONTROL_HEADER);
        // the internal header never goes out
        $response->headers->remove(self::NO_AUTO_CACHE_CONTROL_HEADER);

        if (!$event->getRequest()->hasSession(true)) {
            return;
        }

        $session = $event->getRequest()->getSession();

        // gives back the locks before the response goes out; a later use
        // starts the session again
        if ($session->isStarted()) {
            $session->save();
        }

        // also for a session saved earlier in the request
        if ($session instanceof RealtimeSession) {
            $this->decideCookie($event->getRequest(), $response, $session);
        }

        if ($session instanceof Session ? 0 === $session->getUsageIndex() : !$session->isStarted()) {
            return;
        }

        if ($autoCacheControl) {
            $maxAge = $response->headers->hasCacheControlDirective('public') ? 0 : (int) $response->getMaxAge();
            $response
                ->setExpires(\DateTimeImmutable::createFromTimestamp(time() + $maxAge))
                ->setPrivate()
                ->setMaxAge($maxAge)
                ->headers->addCacheControlDirective('must-revalidate');

            // a field such as CDN-Cache-Control replaces Cache-Control for the
            // caches it targets (RFC 9213); it is overwritten, not removed, so a
            // 304 also updates the copy a CDN may have stored
            $cacheControl = $response->headers->get('Cache-Control');

            foreach (array_keys($response->headers->allPreserveCase()) as $name) {
                if (str_ends_with(strtolower($name), '-cache-control')) {
                    $response->headers->set($name, $cacheControl);
                }
            }
        }

        if (!$event->getRequest()->attributes->get('_stateless', false)) {
            return;
        }

        if ($this->debug) {
            throw new UnexpectedSessionUsageException('Session was used while the request was declared stateless.');
        }

        $logger = $this->container?->has('logger') ? $this->container->get('logger') : null;

        if ($logger instanceof LoggerInterface) {
            $logger->warning('Session was used while the request was declared stateless.');
        }
    }

    /**
     * The usage reporter of the session factory: in debug, a use on a request
     * declared stateless saves the session and throws.
     */
    public function onSessionUsage(): void
    {
        if (!$this->debug) {
            return;
        }

        $collector = $this->container?->has('session_collector') ? $this->container->get('session_collector') : null;

        if (\is_callable($collector)) {
            $collector();
        }

        $requestStack = $this->container?->has('request_stack') ? $this->container->get('request_stack') : null;

        if (!$requestStack instanceof RequestStack) {
            return;
        }

        $stateless = false;
        $clonedRequestStack = clone $requestStack;

        while (null !== ($request = $clonedRequestStack->pop()) && !$stateless) {
            $stateless = $request->attributes->get('_stateless');
        }

        if (!$stateless) {
            return;
        }

        $session = $requestStack->getCurrentRequest()?->getSession();

        if (null === $session) {
            return;
        }

        if ($session->isStarted()) {
            $session->save();
        }

        throw new UnexpectedSessionUsageException('Session was used while the request was declared stateless.');
    }

    /**
     * Gives back the locks a session took after it was saved, by a listener
     * of this event or a streamed response say: a process that serves one
     * request is never reset, and its locks would hold up the next requests
     * until they expire.
     */
    public function onKernelTerminate(TerminateEvent $event): void
    {
        $failure = null;

        foreach ($this->sessions as $session) {
            try {
                $session->getStorage()->getStore()->releaseAll();
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 128],
            // late, so that the listeners before can still use the session
            KernelEvents::RESPONSE => ['onKernelResponse', -1000],
            // after the other listeners, which may still take a lock
            KernelEvents::TERMINATE => ['onKernelTerminate', -2048],
        ];
    }

    /**
     * Gives back the locks of the sessions handed out and forgets their ids,
     * for the next request of a worker. It never throws: a lock that could
     * not be given back is logged by its storage and expires by its
     * lifetime, and every other session is reset all the same.
     */
    public function reset(): void
    {
        $sessions = $this->sessions;
        $this->sessions = [];

        foreach ($sessions as $session) {
            try {
                $session->getStorage()->reset();
            } catch (\Throwable) {
                // a storage logs a failure of its store itself, so only its
                // logger failing gets here; the storage forgot the request
                // all the same, and the next sessions are reset too
            }
        }
    }

    private function createSession(): SessionInterface
    {
        $factory = $this->container?->has('session_factory') ? $this->container->get('session_factory') : null;

        if (!$factory instanceof SessionFactoryInterface) {
            throw new \LogicException('The session cannot be created: the container has no "session_factory" service.');
        }

        $session = $factory->createSession();

        if ($session instanceof RealtimeSession) {
            $this->sessions[] = $session;
        }

        return $session;
    }

    /**
     * Sends, clears or leaves the cookie, from the store's answer at the last
     * save(); nothing when the session was not started in this request.
     */
    private function decideCookie(Request $request, Response $response, RealtimeSession $session): void
    {
        $storage = $session->getStorage();
        $status = $storage->getSavedStatus();

        // a request whose id change failed stays on the browser's cookie as
        // it is: the login it was for did not happen
        if (null === $status || $status->isEnded() || $storage->isReadOnly() || !$this->option('use_cookies', true)) {
            return;
        }

        $name = $session->getName();
        $requestId = self::cookieId($request, $name);
        $path = $this->stringOption('cookie_path') ?? '/';
        $domain = $this->stringOption('cookie_domain');
        $secure = 'auto' === ($this->sessionOptions['cookie_secure'] ?? null) ? $request->isSecure() : $this->option('cookie_secure', false);
        $httpOnly = $this->option('cookie_httponly', true);
        $sameSite = $this->sameSite();

        if ($status->isEmpty()) {
            // an id another request ended may have been replaced in the
            // browser by a newer cookie of the same name
            if (null !== $requestId && !$storage->wasEndedElsewhere()) {
                $response->headers->clearCookie($name, $path, $domain, $secure, $httpOnly, $sameSite);
            }

            return;
        }

        $id = $session->getId();

        if ($id === $requestId) {
            return;
        }

        $lifetime = $storage->getCookieLifetime() ?? $this->intOption('cookie_lifetime');
        $expire = $lifetime ? time() + $lifetime : 0;

        $response->headers->setCookie(Cookie::create($name, $id, $expire, $path, $domain, $secure, $httpOnly, false, $sameSite));
    }

    /**
     * The request's session cookie when it holds an id; any other value counts
     * as no cookie.
     */
    private static function cookieId(Request $request, string $name): ?string
    {
        // all() rather than get(), which throws for a cookie sent as an array
        $value = $request->cookies->all()[$name] ?? null;

        return \is_string($value) && 1 === preg_match(RealtimeSessionStorage::ID_PATTERN, $value) ? $value : null;
    }

    private function option(string $key, bool $default): bool
    {
        $value = $this->sessionOptions[$key] ?? $default;

        return \is_bool($value) ? $value : (bool) filter_var($value, \FILTER_VALIDATE_BOOL);
    }

    private function stringOption(string $key): ?string
    {
        $value = $this->sessionOptions[$key] ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * @return Cookie::SAMESITE_*|''
     *
     * @throws \InvalidArgumentException for a value no cookie takes
     */
    private function sameSite(): string
    {
        $value = $this->stringOption('cookie_samesite') ?? Cookie::SAMESITE_LAX;

        return match (strtolower($value)) {
            Cookie::SAMESITE_LAX => Cookie::SAMESITE_LAX,
            Cookie::SAMESITE_STRICT => Cookie::SAMESITE_STRICT,
            Cookie::SAMESITE_NONE => Cookie::SAMESITE_NONE,
            // no SameSite attribute
            '' => '',
            default => throw new \InvalidArgumentException(\sprintf('The "cookie_samesite" option must be "lax", "strict", "none" or "", "%s" given.', $value)),
        };
    }

    private function intOption(string $key): ?int
    {
        $value = $this->sessionOptions[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
