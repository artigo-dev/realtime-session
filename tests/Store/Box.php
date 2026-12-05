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
 * A storable object that holds any value, so a test can put what the store
 * refuses inside a stored object.
 */
final class Box implements StorableInterface
{
    public function __construct(
        public readonly mixed $content,
    ) {
    }

    public function toSession(): array
    {
        return ['content' => $this->content];
    }

    public static function fromSession(array $data): static
    {
        if (!\array_key_exists('content', $data) || 1 !== \count($data)) {
            throw new \InvalidArgumentException('That is no box.');
        }

        return new self($data['content']);
    }
}
