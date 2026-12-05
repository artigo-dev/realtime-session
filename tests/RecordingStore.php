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

/**
 * A store that passes every call on and notes its name, to count what an
 * operation of the session costs. $after runs after each set() and
 * remove(), with the call's name, for a test that has another request act
 * between two writes.
 */
final class RecordingStore implements SessionStoreInterface
{
    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @var (\Closure(string): void)|null
     */
    public ?\Closure $after = null;

    public function __construct(
        private readonly SessionStoreInterface $store,
    ) {
    }

    public function touch(string $id): SessionStatus
    {
        $this->calls[] = 'touch';

        return $this->store->touch($id);
    }

    public function get(string $id, array $path, mixed $default = null): mixed
    {
        $this->calls[] = 'get';

        return $this->store->get($id, $path, $default);
    }

    public function has(string $id, array $path): bool
    {
        $this->calls[] = 'has';

        return $this->store->has($id, $path);
    }

    public function getMany(string $id, array $paths): array
    {
        $this->calls[] = 'getMany';

        return $this->store->getMany($id, $paths);
    }

    public function all(string $id): array
    {
        $this->calls[] = 'all';

        return $this->store->all($id);
    }

    public function validate(array $path, mixed $value): void
    {
        // sends nothing, so it costs no round trip and is not noted
        $this->store->validate($path, $value);
    }

    public function set(string $id, array $path, mixed $value): bool
    {
        $this->calls[] = 'set';
        $written = $this->store->set($id, $path, $value);

        if (null !== $this->after) {
            ($this->after)('set');
        }

        return $written;
    }

    public function remove(string $id, array $path): bool
    {
        $this->calls[] = 'remove';
        $removed = $this->store->remove($id, $path);

        if (null !== $this->after) {
            ($this->after)('remove');
        }

        return $removed;
    }

    public function take(string $id, array $path): mixed
    {
        $this->calls[] = 'take';

        return $this->store->take($id, $path);
    }

    public function increment(string $id, array $path, int|float $by = 1): int|float|null
    {
        $this->calls[] = 'increment';

        return $this->store->increment($id, $path, $by);
    }

    public function append(string $id, array $path, mixed $value, int $limit = 0): bool
    {
        $this->calls[] = 'append';

        return $this->store->append($id, $path, $value, $limit);
    }

    public function lock(string $id, array $path): void
    {
        $this->calls[] = 'lock';

        $this->store->lock($id, $path);
    }

    public function release(string $id, array $path): void
    {
        $this->calls[] = 'release';

        $this->store->release($id, $path);
    }

    public function releaseAll(): void
    {
        $this->calls[] = 'releaseAll';

        $this->store->releaseAll();
    }

    public function rename(string $id, string $newId): bool
    {
        $this->calls[] = 'rename';

        return $this->store->rename($id, $newId);
    }

    public function copy(string $id, string $newId): bool
    {
        $this->calls[] = 'copy';

        return $this->store->copy($id, $newId);
    }

    public function end(string $id): void
    {
        $this->calls[] = 'end';

        $this->store->end($id);
    }

    public function isKnownEnded(string $id): bool
    {
        // sends nothing, so it costs no round trip and is not noted
        return $this->store->isKnownEnded($id);
    }

    public function forget(string $id): void
    {
        $this->store->forget($id);
    }

    public function reset(): void
    {
        $this->calls[] = 'reset';

        $this->store->reset();
    }

    /**
     * The calls since the last time this was asked.
     *
     * @return list<string>
     */
    public function drain(): array
    {
        $calls = $this->calls;
        $this->calls = [];

        return $calls;
    }
}
