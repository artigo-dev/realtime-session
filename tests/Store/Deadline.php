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
 * A date that stores itself: StorableInterface comes before the date the
 * store knows.
 */
final class Deadline extends \DateTimeImmutable implements StorableInterface
{
    public function toSession(): array
    {
        return ['due' => $this->format('Y-m-d')];
    }

    public static function fromSession(array $data): static
    {
        $due = $data['due'] ?? null;

        if (!\is_string($due) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}\z/', $due)) {
            throw new \InvalidArgumentException('That is no deadline.');
        }

        return new self($due, new \DateTimeZone('UTC'));
    }
}
