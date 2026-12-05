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
 * An error without a field of its own whose message key comes from the error
 * before it, which is not stored.
 */
final class PreviousMessageException extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return $this->getPrevious()?->getMessage() ?? 'No reason given.';
    }
}
