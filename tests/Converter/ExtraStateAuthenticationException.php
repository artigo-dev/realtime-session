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
 * An error of the family with a field of its own, which the converter does
 * not keep, so it comes back as the class it extends.
 */
final class ExtraStateAuthenticationException extends CustomUserMessageAuthenticationException
{
    public function __construct(
        public readonly string $tenant,
    ) {
        parent::__construct('Not in %tenant%.', ['%tenant%' => $tenant]);
    }
}
