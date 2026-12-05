<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\StorableInterface;

/**
 * A class of the application that the session stores through
 * StorableInterface: the Money of the README, as written there.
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
        // the data comes from the session store: check it as any input
        if (!\is_int($data['amount'] ?? null) || !\is_string($data['currency'] ?? null)) {
            throw new \InvalidArgumentException('That is no sum of money.');
        }

        return new self($data['amount'], $data['currency']);
    }
}
