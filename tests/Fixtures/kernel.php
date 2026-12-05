<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Whole request cycles through Symfony's HttpKernel with the session
 * listener, using every operation of the session, as a process of its own
 * that the test starts with PHP's session functions disabled. It prints one
 * JSON line with what it saw. The clock the listener sets a cookie's expiry
 * by and the one HttpFoundation counts its Max-Age from stand at <now>.
 *
 *   php kernel.php <prefix> <now>
 */

use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\EventListener\Clock;
use Artigo\Session\Tests\HttpFoundationClock;
use Artigo\Session\Tests\ServiceContainer;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
// declared before the listener and HttpFoundation first ask for the time
require_once dirname(__DIR__).'/EventListener/Clock.php';
require_once dirname(__DIR__).'/HttpFoundationClock.php';

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
$prefix = $arguments[1] ?? '';
Clock::$now = HttpFoundationClock::$now = isset($arguments[2]) ? (int) $arguments[2] : null;

$requestStack = new RequestStack();
$container = new ServiceContainer();
$listener = new RealtimeSessionListener($container, false, ['cookie_secure' => 'auto', 'cookie_lifetime' => 600]);
$container->set('request_stack', $requestStack);
$container->set('session_factory', new RealtimeSessionFactory(
    $requestStack,
    new RealtimeSessionStorageFactory(new RedisJsonSessionStore(
        Connection::connect(),
        $prefix,
        60,
        subscriberFactory: static fn (): Redis => Connection::connect(),
    )),
    $listener->onSessionUsage(...),
));

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber($listener);
$kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());

$serve = static function (Request $request, Closure $controller) use ($kernel, $listener): Response {
    $request->attributes->set('_controller', static function (Request $request) use ($controller): Response {
        $session = $request->getSession();

        if (!$session instanceof RealtimeSession) {
            throw new LogicException('Not a RealtimeSession.');
        }

        return new Response((string) json_encode($controller($session)));
    });

    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $listener->reset();

    return $response;
};

$cookies = static fn (Response $response): array => array_map(strval(...), $response->headers->all('set-cookie'));

// a new browser signs in
$first = $serve(Request::create('https://example.com/login'), static function (RealtimeSession $session): array {
    $session->set('_security.main.target_path', '/account');
    $session->migrate(true);
    $session->set('user', 'first-user');
    $session->getFlashBag()->add('notice', 'Welcome.');
    $session->getLocked('visits');
    $session->release('visits');
    $session->increment('visits');
    $session->append('seen', '/login', 10);
    $session->getMetadataBag()->getCreated();

    return ['id' => $session->getId(), 'empty' => $session->isEmpty()];
});

$answer = json_decode((string) $first->getContent(), true);
$id = is_array($answer) && is_string($answer['id'] ?? null) ? $answer['id'] : '';

// the same browser again
$request = Request::create('https://example.com/account');
$request->cookies->set('PHPSESSID', $id);
$second = $serve($request, static function (RealtimeSession $session): array {
    $seen = [
        'user' => $session->get('user'),
        'flashes' => $session->getFlashBag()->all(),
        'visits' => $session->update('visits', static fn (mixed $visits): int => (is_int($visits) ? $visits : 0) + 1),
        'all' => array_keys($session->all()),
    ];
    $session->replace(['user' => 'first-user']);
    $session->remove('user');
    $session->invalidate();

    return $seen;
});

echo json_encode([
    'sessionStart' => function_exists('session_start'),
    'sessionVariable' => isset($_SESSION),
    'first' => $cookies($first),
    'firstId' => $id,
    'second' => json_decode((string) $second->getContent(), true),
    'secondCookies' => $cookies($second),
]), "\n";
