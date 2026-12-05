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
 * An enum that is JsonSerializable too, with other data.
 */
enum JsonSuit implements \JsonSerializable
{
    case Clubs;

    public function jsonSerialize(): mixed
    {
        return 'clubs';
    }
}
