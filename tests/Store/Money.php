<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\StorableInterface;

/**
 * A value of an application that the session stores through
 * StorableInterface, and that checks what it is rebuilt from.
 */
final class Money implements StorableInterface
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {
    }

    public function toSession(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    public static function fromSession(array $data): static
    {
        $amount = $data['amount'] ?? null;
        $currency = $data['currency'] ?? null;

        if (!\is_int($amount) || !\is_string($currency) || 1 !== preg_match('/^[A-Z]{3}\z/', $currency) || 2 !== \count($data)) {
            throw new \InvalidArgumentException('That is no sum of money.');
        }

        return new self($amount, $currency);
    }
}
