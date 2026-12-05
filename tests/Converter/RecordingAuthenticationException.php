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
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * An error of the family with a destructor, which the converter never makes:
 * it would run on a rebuilt object. Notes each of its methods PHP could run.
 */
final class RecordingAuthenticationException extends AuthenticationException
{
    public function __construct(string $message = '')
    {
        Journal::note('RecordingAuthenticationException::__construct');
        parent::__construct($message);
    }

    public function __wakeup(): void
    {
        Journal::note('RecordingAuthenticationException::__wakeup');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        Journal::note('RecordingAuthenticationException::__unserialize');
    }

    public function __destruct()
    {
        Journal::note('RecordingAuthenticationException::__destruct');
    }
}
