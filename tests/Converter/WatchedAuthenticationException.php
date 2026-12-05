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
 * An error of the family the converter rebuilds, which notes each of its
 * methods PHP could run on the way: none of them may.
 */
final class WatchedAuthenticationException extends BadCredentialsException
{
    public function __construct(string $message = '')
    {
        Journal::note('WatchedAuthenticationException::__construct');
        parent::__construct($message);
    }

    public function __wakeup(): void
    {
        Journal::note('WatchedAuthenticationException::__wakeup');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        Journal::note('WatchedAuthenticationException::__unserialize');
    }
}
