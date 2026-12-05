<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Reads the value at "late" in a process of its own, which has loaded no
 * class of the tests when it reads, as a request that did not write the
 * value. Prints one JSON line:
 *
 *   php autoload.php <prefix> <id>
 */

use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\LateLoaded;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
$store = new RedisJsonSessionStore(Connection::connect(), $arguments[1] ?? '', 60);
$loadedBefore = class_exists(LateLoaded::class, false);
$value = $store->get($arguments[2] ?? '', ['late']);

echo json_encode([
    'loadedBefore' => $loadedBefore,
    'type' => get_debug_type($value),
    'note' => $value instanceof LateLoaded ? $value->note : null,
], \JSON_THROW_ON_ERROR), "\n";
