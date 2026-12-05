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
 * An error without a field of its own that answers the message key of the
 * class it extends only while the error before it is there, which is not
 * stored. A class with the same fields as its own, the one it extends, would
 * answer that key, but a read takes this class for those fields.
 */
final class PreviousKeyException extends BadCredentialsException
{
    public function getMessageKey(): string
    {
        return null === $this->getPrevious() ? 'No reason given.' : parent::getMessageKey();
    }
}
