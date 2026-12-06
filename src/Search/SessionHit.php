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
 * One session a search found.
 *
 * It carries the session's id: whoever reads it can take over that session
 * or end it. Show it only to those who may, behind the application's admin,
 * and never write it to a log.
 *
 * A session whose id is being changed is found under its old id, $moving
 * true, from the copy the change keeps aside until the new id has the
 * session; for a moment it is found under both. Ending either id ends it.
 */
final class SessionHit
{
    /**
     * @internal
     *
     * @param array<string|int, mixed> $attributes
     * @param bool                     $moving     the hit is the copy an id change keeps aside under the old id
     */
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $id,
        #[\SensitiveParameter]
        public readonly array $attributes,
        public readonly ?int $created,
        public readonly ?int $lastUsed,
        public readonly bool $moving = false,
    ) {
    }
}
