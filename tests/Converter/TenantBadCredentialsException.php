<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/**
 * An error of Symfony with a field of an application, which its message for
 * the login page does not read.
 */
final class TenantBadCredentialsException extends BadCredentialsException
{
    public function __construct(
        public readonly string $tenant,
    ) {
        parent::__construct('Bad credentials in '.$tenant.'.');
    }
}
