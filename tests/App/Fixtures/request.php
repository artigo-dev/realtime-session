<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * One request through the test application, in a process of its own: another
 * request of the same browser, served at the same time as others.
 *
 *   php request.php <environment> <debug 0|1> <method> <uri> <name=value of the cookie, or ""> [go key]
 *
 * The kernel boots first; with a go key, the request then waits until that
 * key exists in Redis, so that several processes send theirs together. It
 * prints one JSON line: the status, the body, the Set-Cookie lines, when the
 * handling started and ended, as microtime(true), and the errors logged.
 */

use Artigo\Session\Tests\App\Kernel;
use Artigo\Session\Tests\App\MemoryLogger;
use Artigo\Session\Tests\Connection;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
[, $environment, $debug, $method, $uri, $cookie] = $arguments + ['', 'prod', '0', 'GET', '/', ''];
$go = $arguments[6] ?? '';

$kernel = new Kernel($environment, '1' === $debug);
$kernel->boot();

if ('' !== $go) {
    $redis = Connection::connect();
    // the monotonic clock: a step of the wall clock cuts no wait short
    $deadline = hrtime(true) + 15 * 1_000_000_000;

    while (1 !== $redis->exists($go)) {
        if (hrtime(true) > $deadline) {
            echo json_encode(['error' => 'no go']), "\n";
            exit(1);
        }

        usleep(500);
    }
}

$cookies = [];

if ('' !== $cookie) {
    [$name, $value] = explode('=', $cookie, 2) + ['', ''];
    $cookies[$name] = $value;
}

$request = Request::create($uri, $method, [], $cookies);
$startedAt = microtime(true);
$response = $kernel->handle($request);
$endedAt = microtime(true);
$kernel->terminate($request, $response);
$logger = $kernel->getContainer()->get('logger');

echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => (string) $response->getContent(),
    'cookies' => $response->headers->all('set-cookie'),
    'startedAt' => $startedAt,
    'endedAt' => $endedAt,
    'errors' => $logger instanceof MemoryLogger ? [...$logger->messages('critical'), ...$logger->messages('error')] : [],
]), "\n";
