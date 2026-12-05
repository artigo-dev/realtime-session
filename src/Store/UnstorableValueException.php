<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Store;

/**
 * A write was refused before anything was sent: the value holds an object the
 * session cannot store, an object whose data uses the key "__class", or a map
 * with a key that is not UTF-8.
 */
final class UnstorableValueException extends StoreException
{
    /**
     * How many bytes of a key a message shows.
     */
    private const KEY_SHOWN = 64;

    /**
     * @param list<string> $path  where the object sits: the write's path, then the keys down to it
     * @param string       $class the object's class; "array" for a map
     * @param string|null  $why   what is wrong with it, when it is not that the class has no way to be stored
     */
    public function __construct(
        public readonly array $path,
        public readonly string $class,
        ?string $why = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(\sprintf(
            '%s at %s cannot be stored in the session: %s.',
            'array' === $class ? 'The map' : \sprintf('The object of class "%s"', $class),
            json_encode($path, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE),
            $why ?? 'give it Artigo\Session\StorableInterface, or register an Artigo\Session\ConverterInterface for it',
        ), 0, $previous);
    }

    /**
     * A map with a key that is not UTF-8, which a JSON object cannot hold.
     *
     * @param list<string> $path where the map sits
     */
    public static function forKey(array $path, string $key): self
    {
        return new self($path, 'array', \sprintf('its key "%s" is not UTF-8', self::printable($key)));
    }

    /**
     * The key as text a log can hold: a byte that is no part of a UTF-8
     * character, and a control character, as \xNN; a backslash doubled.
     */
    private static function printable(string $key): string
    {
        $shown = substr($key, 0, self::KEY_SHOWN);
        // a run of UTF-8 characters is kept, any other byte escaped
        $printable = (string) preg_replace_callback(
            '/(?:[\x20-\x5B\x5D-\x7E]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++(*SKIP)(*FAIL)|\\\\|[\x00-\xFF]/',
            static fn (array $match): string => '\\' === $match[0] ? '\\\\' : \sprintf('\x%02X', \ord($match[0])),
            $shown,
        );

        return \strlen($key) > self::KEY_SHOWN ? $printable.'...' : $printable;
    }
}
