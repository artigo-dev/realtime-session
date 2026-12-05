<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\RealtimeSession;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Takes a lock after the response went out, on a request whose route asks
 * for it: nothing saves the session after that. Counts the locks it took.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class LockOnTerminateListener
{
    public static int $taken = 0;

    public function __invoke(TerminateEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->attributes->getBoolean('_lock_on_terminate') || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();

        if ($session instanceof RealtimeSession) {
            $session->getLocked('cart');
            ++self::$taken;
        }
    }
}
