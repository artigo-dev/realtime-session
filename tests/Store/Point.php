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
 * A class of a library the application does not own, so stored through a
 * converter.
 */
class Point implements Shape
{
    public function __construct(
        public readonly int $x,
        public readonly int $y,
    ) {
    }
}
