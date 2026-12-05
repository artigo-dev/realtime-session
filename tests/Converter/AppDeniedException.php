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
 * An error of an application with a message of its own and no field of its
 * own, which other errors of the application extend.
 */
class AppDeniedException extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'The %area% is closed.';
    }

    /**
     * @return array<string, string>
     */
    public function getMessageData(): array
    {
        return ['%area%' => 'shop'];
    }
}
