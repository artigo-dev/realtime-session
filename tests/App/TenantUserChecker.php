<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Tests\Converter\TenantLockedException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuses the user "carol" with an error of the application that has a field
 * of its own, so a failed login leaves such an error in the session.
 */
final class TenantUserChecker implements UserCheckerInterface
{
    public const LOCKED = 'carol';

    public function checkPreAuth(UserInterface $user): void
    {
        if (self::LOCKED === $user->getUserIdentifier()) {
            throw new TenantLockedException('acme');
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
