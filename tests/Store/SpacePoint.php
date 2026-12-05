<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

/**
 * A subclass of a class the application does not own.
 */
final class SpacePoint extends Point
{
    public function __construct(
        int $x,
        int $y,
        public readonly int $z,
    ) {
        parent::__construct($x, $y);
    }
}
