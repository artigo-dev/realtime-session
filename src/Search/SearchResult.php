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
 * The sessions one page of a search found, and how many it found in all.
 *
 * Every hit carries a session id: see SessionHit.
 *
 * @implements \IteratorAggregate<int, SessionHit>
 */
final class SearchResult implements \Countable, \IteratorAggregate
{
    /**
     * @internal
     *
     * @param list<SessionHit> $hits
     */
    public function __construct(
        public readonly int $total,
        public readonly array $hits,
    ) {
    }

    /**
     * The hits on this page.
     */
    public function count(): int
    {
        return \count($this->hits);
    }

    /**
     * @return \ArrayIterator<int, SessionHit>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->hits);
    }
}
