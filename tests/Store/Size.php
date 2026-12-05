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
 * An enum with values, stored by its case name all the same.
 */
enum Size: string
{
    case Small = 's';
    case Large = 'l';
}
