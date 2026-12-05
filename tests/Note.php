<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\StorableInterface;

/**
 * A storable object that can be changed after it was stored, for the tests
 * that show a value read is a copy.
 */
final class Note implements StorableInterface
{
    public function __construct(
        public string $text = '',
    ) {
    }

    public function toSession(): array
    {
        return ['text' => $this->text];
    }

    public static function fromSession(array $data): static
    {
        $text = $data['text'] ?? null;

        if (!\is_string($text)) {
            throw new \InvalidArgumentException('That is no note.');
        }

        return new self($text);
    }
}
