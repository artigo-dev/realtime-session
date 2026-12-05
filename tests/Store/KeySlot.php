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
 * The hash slot Redis Cluster puts a key in, computed as the cluster
 * specification gives it, so a single server can tell where a key would go.
 */
final class KeySlot
{
    public static function of(string $key): int
    {
        return self::crc16(self::hashed($key)) & 16383;
    }

    /**
     * The part of a key that is hashed: what stands between the first "{"
     * and the next "}" when that is not empty, else the whole key.
     */
    public static function hashed(string $key): string
    {
        $start = strpos($key, '{');

        if (false === $start) {
            return $key;
        }

        $end = strpos($key, '}', $start + 1);

        if (false === $end || $end === $start + 1) {
            return $key;
        }

        return substr($key, $start + 1, $end - $start - 1);
    }

    /**
     * CRC16-CCITT (XModem): polynomial 0x1021, starting from 0.
     */
    public static function crc16(string $data): int
    {
        $crc = 0;

        for ($i = 0, $length = \strlen($data); $i < $length; ++$i) {
            $crc ^= \ord($data[$i]) << 8;

            for ($bit = 0; $bit < 8; ++$bit) {
                $crc = 0 !== ($crc & 0x8000) ? ($crc << 1) ^ 0x1021 : $crc << 1;
                $crc &= 0xFFFF;
            }
        }

        return $crc;
    }
}
