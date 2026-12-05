<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Storage;

use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

/**
 * The metadata of a session as the store keeps it: created and last used come
 * from the store's own metadata, handed in by the storage through
 * initialize(); the cookie lifetime comes from the configuration. Nothing is
 * written under a storage key of its own, and no PHP setting is read.
 *
 * It extends MetadataBag because that class is the return type of
 * SessionInterface::getMetadataBag(); every getter of the metadata is
 * replaced.
 */
final class RealtimeMetadataBag extends MetadataBag
{
    private int $createdAt = 0;

    private int $usedAt = 0;

    private int $lifetime;

    /**
     * @param int $cookieLifetime the lifetime of the session cookie in seconds, 0 for one that ends with the browser
     */
    public function __construct(
        string $storageKey = '_sf2_meta',
        private readonly int $cookieLifetime = 0,
    ) {
        parent::__construct($storageKey, 0, $cookieLifetime);

        $this->lifetime = $cookieLifetime;
    }

    /**
     * Takes the times under the keys CREATED and UPDATED, Unix seconds; a
     * missing time is now. The array is read, never written.
     *
     * @param array<mixed> $array
     */
    public function initialize(array &$array): void
    {
        $created = $array[self::CREATED] ?? null;
        $used = $array[self::UPDATED] ?? null;

        $this->createdAt = \is_int($created) ? $created : time();
        $this->usedAt = \is_int($used) ? $used : $this->createdAt;
    }

    /**
     * Takes the cookie lifetime of a new id. The times stay those of the store,
     * which keeps them when the session moves to another id.
     */
    public function stampNew(?int $lifetime = null): void
    {
        $this->lifetime = $lifetime ?? $this->cookieLifetime;
    }

    public function getLifetime(): int
    {
        return $this->lifetime;
    }

    public function getCreated(): int
    {
        return $this->createdAt;
    }

    public function getLastUsed(): int
    {
        return $this->usedAt;
    }
}
