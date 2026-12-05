<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * An error of Symfony with a kept field, the threshold, and a field of an
 * application.
 */
final class LimitedAttemptsException extends TooManyLoginAttemptsAuthenticationException
{
    public function __construct(
        int $threshold,
        public readonly string $route,
    ) {
        parent::__construct($threshold);
    }
}
