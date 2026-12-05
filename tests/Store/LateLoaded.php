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
 * A storable class that a process has not loaded when it reads a value of
 * it, as a request that did not write the value.
 */
final class LateLoaded implements StorableInterface
{
    public function __construct(
        public readonly string $note,
    ) {
    }

    public function toSession(): array
    {
        return ['note' => $this->note];
    }

    public static function fromSession(array $data): static
    {
        $note = $data['note'] ?? null;

        if (!\is_string($note)) {
            throw new \InvalidArgumentException('That is no note.');
        }

        return new self($note);
    }
}
