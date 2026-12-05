<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\EventListener;

/**
 * A fixed time for the session listener, which reads the clock with time().
 * The function below takes its place in the listener's namespace; it has to
 * be declared before the listener first asks for the time.
 */
final class Clock
{
    public static ?int $now = null;
}

namespace Artigo\Session\EventListener;

use Artigo\Session\Tests\EventListener\Clock;

function time(): int
{
    // not time(), which in this namespace is this function
    return Clock::$now ?? new \DateTimeImmutable()->getTimestamp();
}
