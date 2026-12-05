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
 * A storable object whose data uses the key that names a stored object's
 * class, which the store refuses.
 */
final class ClassKeyHolder implements StorableInterface
{
    public function toSession(): array
    {
        return ['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'];
    }

    public static function fromSession(array $data): static
    {
        return new self();
    }
}
