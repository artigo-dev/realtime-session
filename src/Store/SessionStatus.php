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
 * The answer of SessionStoreInterface::touch().
 *
 * $created and $lastUsed are Unix seconds as the server's clock gave them;
 * both are null where there is no document. $lastUsed is the value from
 * before the touch that answered, so it tells when the session was used
 * the time before. $hasDocument says whether the id has a document, which
 * an empty session may have or not.
 */
final readonly class SessionStatus
{
    public function __construct(
        public SessionState $state,
        public ?int $created = null,
        public ?int $lastUsed = null,
        public bool $hasDocument = false,
    ) {
    }

    public function isLive(): bool
    {
        return SessionState::Live === $this->state;
    }

    public function isEmpty(): bool
    {
        return SessionState::Empty === $this->state;
    }

    public function isEnded(): bool
    {
        return SessionState::Ended === $this->state;
    }
}
