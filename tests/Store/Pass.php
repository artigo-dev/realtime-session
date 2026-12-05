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
use Artigo\Session\Tests\Journal;

/**
 * A storable class no object of which can be made; its fromSession() notes
 * that it ran.
 */
abstract class Pass implements StorableInterface
{
    final public function __construct(
        public readonly string $holder,
    ) {
    }

    public function toSession(): array
    {
        return ['holder' => $this->holder];
    }

    public static function fromSession(array $data): static
    {
        Journal::note('fromSession of '.static::class);

        if (!\is_string($data['holder'] ?? null) || 1 !== \count($data)) {
            throw new \InvalidArgumentException('That is no pass.');
        }

        return new static($data['holder']);
    }
}
