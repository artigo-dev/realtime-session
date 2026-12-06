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
 * What the server holds of the session index.
 */
final class IndexStatus
{
    /**
     * @internal
     *
     * @param string       $name         the index this configuration searches
     * @param list<string> $differences  how the index of this name differs from its fields; empty when it matches or is
     *                                   missing
     * @param bool         $building     the index is still reading the sessions there were when it was made
     * @param float        $indexed      the share of those it has read, from 0 to 1
     * @param int          $sessions     the sessions in the index
     * @param int          $failures     how often the server left a session out: for a value of another type than its
     *                                   field, and after a build failure for every write it refused since
     * @param string|null  $lastFailure  the server's words for the last of those, without the session's key
     * @param list<string> $others       indexes of the same name built from other fields, of this store's sessions
     * @param string|null  $buildFailure the server's words for why it stopped reading the sessions before it had read
     *                                   them all, "OOM failure" when it ran out of memory; null when it did not stop.
     *                                   Such an index finds part of the sessions and takes no new ones: create() makes
     *                                   it again
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $exists,
        public readonly array $differences = [],
        public readonly bool $building = false,
        public readonly float $indexed = 0.0,
        public readonly int $sessions = 0,
        public readonly int $failures = 0,
        public readonly ?string $lastFailure = null,
        public readonly array $others = [],
        public readonly ?string $buildFailure = null,
    ) {
    }

    /**
     * The index exists as configured and has indexed every session there
     * was when it was made.
     */
    public function isReady(): bool
    {
        return $this->exists && [] === $this->differences && !$this->building && null === $this->buildFailure;
    }
}
