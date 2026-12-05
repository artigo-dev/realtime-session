<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * An error whose code is text, which PHP allows a subclass to set.
 */
final class TextCodeException extends AuthenticationException
{
    public function __construct()
    {
        parent::__construct('Refused.');
        $this->code = 'E42';
    }
}
