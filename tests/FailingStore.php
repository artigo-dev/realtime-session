<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\Store\SessionStatus;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Store\StoreException;

/**
 * A store that answers touch() and fails every other call as a lost
 * connection would.
 */
final class FailingStore implements SessionStoreInterface
{
    public function __construct(
        private readonly SessionStoreInterface $store,
    ) {
    }

    public function touch(string $id): SessionStatus
    {
        return $this->store->touch($id);
    }

    public function get(string $id, array $path, mixed $default = null): mixed
    {
        throw self::lost();
    }

    public function has(string $id, array $path): bool
    {
        throw self::lost();
    }

    public function getMany(string $id, array $paths): array
    {
        throw self::lost();
    }

    public function all(string $id): array
    {
        throw self::lost();
    }

    public function validate(array $path, mixed $value): void
    {
        // needs no connection
        $this->store->validate($path, $value);
    }

    public function set(string $id, array $path, mixed $value): bool
    {
        throw self::lost();
    }

    public function remove(string $id, array $path): bool
    {
        throw self::lost();
    }

    public function take(string $id, array $path): mixed
    {
        throw self::lost();
    }

    public function increment(string $id, array $path, int|float $by = 1): int|float|null
    {
        throw self::lost();
    }

    public function append(string $id, array $path, mixed $value, int $limit = 0): bool
    {
        throw self::lost();
    }

    public function lock(string $id, array $path): void
    {
        throw self::lost();
    }

    public function release(string $id, array $path): void
    {
        throw self::lost();
    }

    public function releaseAll(): void
    {
        throw self::lost();
    }

    public function rename(string $id, string $newId): bool
    {
        throw self::lost();
    }

    public function copy(string $id, string $newId): bool
    {
        throw self::lost();
    }

    public function end(string $id): void
    {
        throw self::lost();
    }

    public function isKnownEnded(string $id): bool
    {
        // needs no connection
        return $this->store->isKnownEnded($id);
    }

    public function forget(string $id): void
    {
        $this->store->forget($id);
    }

    public function reset(): void
    {
        throw self::lost();
    }

    private static function lost(): StoreException
    {
        return new StoreException('The connection was lost.');
    }
}
