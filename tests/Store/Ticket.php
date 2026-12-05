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
 * A storable object that is JsonSerializable too, each with other data, so a
 * test sees which of the two the store took.
 */
final class Ticket implements StorableInterface, \JsonSerializable
{
    public function __construct(
        public readonly string $code,
    ) {
    }

    public function toSession(): array
    {
        return ['code' => $this->code];
    }

    public static function fromSession(array $data): static
    {
        if (!\is_string($data['code'] ?? null) || 1 !== \count($data)) {
            throw new \InvalidArgumentException('That is no ticket.');
        }

        return new self($data['code']);
    }

    public function jsonSerialize(): mixed
    {
        return ['json' => $this->code];
    }
}
