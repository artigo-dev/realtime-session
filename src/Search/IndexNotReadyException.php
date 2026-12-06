<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Search;

use Artigo\Session\Store\StoreException;

/**
 * A search found the session index unable to answer for every session, and
 * answered nothing: the server was still building it after the search had
 * waited five seconds, or it stopped building it before the end, out of
 * memory say.
 *
 * A search can be tried again later while the index is being built. Once
 * the server stopped the build, every search throws until the command
 * realtime-session:index:create, or SessionIndex::create(), makes the index
 * anew.
 */
final class IndexNotReadyException extends StoreException
{
    /**
     * Whether the server is still building the index; false when it stopped.
     */
    public readonly bool $building;

    /**
     * @internal
     *
     * @param string      $name         the index the search reads
     * @param float       $indexed      how far the build got as the server reports it: the sessions read so far over
     *                                  all keys of database 0, from 0 to 1, which reaches 1 only when the build ends
     * @param int         $sessions     the sessions in the index so far
     * @param string|null $buildFailure the server's words for why it stopped building it, "OOM failure" when it ran out
     *                                  of memory; null while it builds
     */
    public function __construct(
        public readonly string $name,
        public readonly float $indexed,
        public readonly int $sessions,
        public readonly ?string $buildFailure = null,
    ) {
        $this->building = null === $buildFailure;

        parent::__construct($this->building
            ? \sprintf('The session index "%s" is still being built: the server reports %d%%, the sessions read so far over all keys of database 0. A search waits for it five seconds at most, then throws; try again later.', $name, (int) floor($indexed * 100))
            : \sprintf('The server stopped building the session index "%s" (%s) after %d sessions, so every search throws until the command %s, or SessionIndex::create(), run as the user that loads the function library, makes it anew.', $name, $buildFailure, $sessions, SessionIndex::CREATE_COMMAND));
    }
}
