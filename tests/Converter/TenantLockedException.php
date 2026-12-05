<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Symfony\Component\Security\Core\Exception\AccountStatusException;

/**
 * An account status error of an application with a field of its own, which
 * its message for the login page reads.
 */
final class TenantLockedException extends AccountStatusException
{
    public function __construct(
        public readonly string $tenant,
    ) {
        parent::__construct('The tenant '.$tenant.' is locked.');
    }

    public function getMessageKey(): string
    {
        return 'The account of %tenant% is locked.';
    }

    /**
     * @return array<string, string>
     */
    public function getMessageData(): array
    {
        return ['%tenant%' => $this->tenant];
    }
}
