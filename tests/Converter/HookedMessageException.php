<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Artigo\Session\Tests\Journal;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/**
 * An error that declares the message again, with a hook that notes each
 * time it is set: setting the message through reflection runs it, so the
 * converter never makes this class.
 */
final class HookedMessageException extends BadCredentialsException
{
    protected $message = '' {
        set($value) {
            Journal::note('HookedMessageException::$message');
            $this->message = \is_string($value) ? $value : '';
        }
    }
}
