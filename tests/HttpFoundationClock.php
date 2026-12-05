<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

/**
 * A fixed time for Symfony's HttpFoundation, which reads the clock with
 * time() when it writes a cookie's Max-Age. The function below takes its
 * place in that namespace; it has to be declared before HttpFoundation first
 * asks for the time.
 */
final class HttpFoundationClock
{
    public static ?int $now = null;
}

namespace Symfony\Component\HttpFoundation;

use Artigo\Session\Tests\HttpFoundationClock;

function time(): int
{
    // not time(), which in this namespace is this function
    return HttpFoundationClock::$now ?? new \DateTimeImmutable()->getTimestamp();
}
