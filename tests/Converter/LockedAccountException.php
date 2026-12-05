<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Symfony\Component\Security\Core\Exception\AccountStatusException;

/**
 * An error of an application below an abstract class of Symfony, with no
 * field of its own.
 */
final class LockedAccountException extends AccountStatusException
{
    public function getMessageKey(): string
    {
        return 'Your account is locked.';
    }
}
