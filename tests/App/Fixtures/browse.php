<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A browser's visit through the test application, one kernel serving every
 * request as a worker does: the login page, a form login, a page, a flash
 * message, a logout and the page again.
 *
 *   php browse.php <environment> <debug 0|1>
 *
 * It prints one JSON line: per request the status, the body (the location of
 * a redirect) and the Set-Cookie lines; and whether session_start() exists
 * and $_SESSION was ever set.
 */

use Artigo\Session\Tests\App\Kernel;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
$kernel = new Kernel($arguments[1] ?? 'prod', '1' === ($arguments[2] ?? '0'));
$jar = [];
$steps = [];

$send = static function (string $method, string $uri, array $parameters = []) use ($kernel, &$jar, &$steps): string {
    $request = Request::create($uri, $method, $parameters, $jar);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->isCleared()) {
            unset($jar[$cookie->getName()]);
        } else {
            $jar[$cookie->getName()] = (string) $cookie->getValue();
        }
    }

    $body = $response->isRedirection() ? 'redirect to '.$response->headers->get('Location') : (string) $response->getContent();
    $steps[] = [
        'request' => $method.' '.$uri,
        'status' => $response->getStatusCode(),
        'body' => $body,
        'cookies' => array_map(static fn (Cookie $cookie): string => (string) $cookie, $response->headers->getCookies()),
    ];

    return (string) $response->getContent();
};

$page = $send('GET', '/login');
preg_match('/name="_csrf_token" value="([^"]*)"/', $page, $token);
$send('POST', '/login', ['_username' => 'alice', '_password' => 'alice-password', '_csrf_token' => html_entity_decode($token[1] ?? '')]);
$send('GET', '/home');
$send('GET', '/flash/add?message=saved');
$send('GET', '/flash/show');
$send('GET', '/logout');
$send('GET', '/home');

echo json_encode([
    'steps' => $steps,
    'sessionStart' => function_exists('session_start'),
    'sessionVariable' => isset($_SESSION),
]), "\n";
