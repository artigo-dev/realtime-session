<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * An error whose constructor skips its parent's, so the message key it
 * answers from is never set.
 */
final class UnsetMessageKeyException extends CustomUserMessageAuthenticationException
{
    public function __construct()
    {
    }
}
