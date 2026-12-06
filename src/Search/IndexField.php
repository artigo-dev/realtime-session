<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Search;

/**
 * One field of the session index: an attribute, a value inside one, or the
 * session's creation or last use.
 *
 * A path names the attribute as RealtimeSession::update() does: a string is
 * one attribute's name, dots and all; a list leads into the value below it,
 * through the keys of maps and the fields of stored objects. A key is UTF-8,
 * does not begin with a space and holds no line feed, carriage return or
 * NUL: the server reads such a path otherwise or not at all.
 *
 * What each type takes, measured on Redis 8.10 and 8.12:
 *
 *     value                                tag   text  numeric
 *     a string                             yes   yes   -
 *     true or false                        yes   -     -
 *     an integer or a float                -     -     yes
 *     a list of strings                    yes   yes   -
 *     a list of numbers                    -     -     yes
 *     a list of booleans, a list that      -     -     -
 *     mixes types, a list of lists or maps
 *     a map with entries, a stored object  -     -     -
 *
 * A value that is missing or null, an empty list or map, and a null in a
 * list count as nothing: the field is empty. A tag is matched whole and
 * case-sensitively, each string of a list a tag of its own, true and false
 * as the tags "true" and "false"; a text is matched by its words. A session
 * holding a value its field does not take, "-" above, is left out of the
 * index altogether, until the value is changed. INF, -INF and NAN, and a
 * string that is not UTF-8, the store writes as a string of its own form: a
 * numeric field leaves such a session out, and as a tag or a text it is a
 * value no query matches.
 */
final class IndexField
{
    public const TAG = 'tag';

    public const TEXT = 'text';

    public const NUMERIC = 'numeric';

    /**
     * The session's creation, in Unix seconds of the server's clock.
     */
    public const CREATED = 'created';

    /**
     * The session's last write or touch, in Unix seconds of the server's clock.
     */
    public const LAST_USED = 'last_used';

    /**
     * @param self::TAG|self::TEXT|self::NUMERIC $type
     * @param non-empty-list<string>|null        $path     below the attributes; null for the metadata
     * @param self::CREATED|self::LAST_USED|null $metadata
     */
    private function __construct(
        public readonly string $type,
        public readonly ?array $path,
        public readonly ?string $metadata,
        public readonly bool $sortable,
    ) {
    }

    /**
     * @param string|list<string|int> $path
     */
    public static function tag(string|array $path, bool $sortable = false): self
    {
        return new self(self::TAG, self::path($path), null, $sortable);
    }

    /**
     * @param string|list<string|int> $path
     */
    public static function text(string|array $path, bool $sortable = false): self
    {
        return new self(self::TEXT, self::path($path), null, $sortable);
    }

    /**
     * @param string|list<string|int> $path
     */
    public static function numeric(string|array $path, bool $sortable = false): self
    {
        return new self(self::NUMERIC, self::path($path), null, $sortable);
    }

    public static function created(bool $sortable = false): self
    {
        return new self(self::NUMERIC, null, self::CREATED, $sortable);
    }

    public static function lastUsed(bool $sortable = false): self
    {
        return new self(self::NUMERIC, null, self::LAST_USED, $sortable);
    }

    /**
     * @param string|array<mixed> $path
     *
     * @return non-empty-list<string>
     */
    private static function path(string|array $path): array
    {
        if (\is_string($path)) {
            $path = [$path];
        }

        if ([] === $path || !array_is_list($path)) {
            throw new \InvalidArgumentException('The path of an index field must be an attribute\'s name or a non-empty list of keys.');
        }

        $segments = [];

        foreach ($path as $segment) {
            // what PHP makes of a numeric key of a map
            if (\is_int($segment)) {
                $segment = (string) $segment;
            }

            if (!\is_string($segment) || '' === $segment || !mb_check_encoding($segment, 'UTF-8')) {
                throw new \InvalidArgumentException('Every key in the path of an index field must be a non-empty UTF-8 string.');
            }

            // RedisJSON drops spaces at the start of a key in a path, as the
            // store refuses them
            if (str_starts_with($segment, ' ')) {
                throw new \InvalidArgumentException('A key in the path of an index field must not begin with a space.');
            }

            // the server describes a path with a line break in another form,
            // so the index would never match its fields; a NUL it refuses
            if (false !== strpbrk($segment, "\r\n\0")) {
                throw new \InvalidArgumentException('A key in the path of an index field must not hold a line feed, a carriage return or a NUL.');
            }

            $segments[] = $segment;
        }

        return $segments;
    }
}
