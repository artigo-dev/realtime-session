<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

/**
 * Where a fixture notes that code of its own ran, for the tests that show no
 * code of a stored class runs on read.
 */
final class Journal
{
    /**
     * @var list<string>
     */
    private static array $entries = [];

    public static function note(string $entry): void
    {
        self::$entries[] = $entry;
    }

    /**
     * What was noted since the last time this was asked.
     *
     * @return list<string>
     */
    public static function take(): array
    {
        $entries = self::$entries;
        self::$entries = [];

        return $entries;
    }
}
