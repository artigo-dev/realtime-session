<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * The README's listener that writes the user's identifier at a login of the
 * main firewall, for the session index to find: as written there.
 */
#[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
final class StoreUserId
{
    public function __invoke(LoginSuccessEvent $event): void
    {
        $event->getRequest()->getSession()->set('user_id', $event->getUser()->getUserIdentifier());
    }
}
