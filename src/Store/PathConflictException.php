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
 * A write found a value in its way and changed nothing: a scalar, a null or
 * a list with entries where its path needs a map, or, for increment() and
 * append(), a value at the path itself that they do not take over.
 */
final class PathConflictException extends StoreException
{
    /**
     * @param list<string> $path the part of the path down to the value in the way
     */
    public function __construct(
        public readonly array $path,
    ) {
        parent::__construct(\sprintf('A value at %s is in the way of the write; nothing was changed.', json_encode($path, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)));
    }
}
