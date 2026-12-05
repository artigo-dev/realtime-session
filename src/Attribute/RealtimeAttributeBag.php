<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Attribute;

use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\PathConflictException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Store\UnstorableValueException;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Attributes read and written in the store one at a time: get() is one read,
 * set() one write, and nothing is held in memory. An attribute name is one
 * key below the bag's storage key, whatever characters it has.
 *
 * A value comes back as a copy each time it is read, so a change made to it
 * is saved only by set().
 *
 * Below a name, update(), increment(), append() and the locks work on paths:
 * lists of keys, one per level.
 *
 * get() of "_security.last_error", where Symfony's security keeps the error
 * of a failed login, answers the default for a value that is neither null nor an
 * AuthenticationException: a stored error that could not be rebuilt reads as
 * no error. has() still finds it, so Symfony's AuthenticationUtils removes it
 * after reading; all() and remove() answer it as stored.
 *
 * @implements \IteratorAggregate<array-key, mixed>
 */
final class RealtimeAttributeBag implements AttributeBagInterface, \IteratorAggregate, \Countable
{
    /**
     * SecurityRequestAttributes::AUTHENTICATION_ERROR, written out: the
     * package does not need symfony/security-http.
     */
    private const LAST_ERROR = '_security.last_error';

    private string $name = 'attributes';

    public function __construct(
        private readonly RealtimeSessionStorage $storage,
        private readonly string $storageKey = '_sf2_attributes',
    ) {
        $storage->claim($storageKey);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * Takes nothing: the values are read from the store when asked for.
     *
     * @param array<mixed> $array
     */
    public function initialize(array &$array): void
    {
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function has(string $name): bool
    {
        $id = $this->storage->readId();

        return null !== $id && $this->storage->getStore()->has($id, [$this->storageKey, $name]);
    }

    /**
     * One read; $default only when the attribute is not set, so a stored
     * null answers null, and for LAST_ERROR when it holds no error.
     */
    public function get(string $name, mixed $default = null): mixed
    {
        $id = $this->storage->readId();

        if (null === $id) {
            return $default;
        }

        $value = $this->storage->getStore()->get($id, [$this->storageKey, $name], $default);

        // Symfony's login page takes nothing else there and would fail on it
        if (self::LAST_ERROR === $name && null !== $value && !$value instanceof AuthenticationException) {
            return $default;
        }

        return $value;
    }

    /**
     * @throws UnstorableValueException for an object the store cannot store; no id is issued for it
     * @throws LockException            when getLocked() took the value, or a level above it, and the lock ran out
     */
    public function set(string $name, mixed $value): void
    {
        // refused before the id is asked for, which may issue one
        $this->storage->getStore()->validate([$this->storageKey, $name], $value);
        $id = $this->storage->writeId('set');

        if (null !== $id && !$this->storage->getStore()->set($id, [$this->storageKey, $name], $value)) {
            $this->storage->dropped('set');
        }
    }

    /**
     * @return array<string|int, mixed>
     */
    public function all(): array
    {
        $id = $this->storage->readId();
        $attributes = null === $id ? null : $this->storage->getStore()->get($id, [$this->storageKey]);

        return \is_array($attributes) ? $attributes : [];
    }

    /**
     * Removes every attribute and sets the given ones while the bag is locked,
     * so no other request writes an attribute in between.
     *
     * @param array<mixed> $attributes
     *
     * @throws UnstorableValueException for an object the store cannot store; nothing is removed or written then
     * @throws LockException            when the bag's lock is not free in time, or its lifetime ran out before a write; what was removed and written before stays
     */
    public function replace(array $attributes): void
    {
        $store = $this->storage->getStore();

        // every value checked before anything is removed
        foreach ($attributes as $name => $value) {
            $store->validate([$this->storageKey, (string) $name], $value);
        }

        $id = $this->storage->writeId('replace');

        if (null === $id) {
            return;
        }

        $store->lock($id, [$this->storageKey]);

        try {
            if (!$store->remove($id, [$this->storageKey])) {
                $this->storage->dropped('replace');

                return;
            }

            foreach ($attributes as $name => $value) {
                if (!$store->set($id, [$this->storageKey, (string) $name], $value)) {
                    $this->storage->dropped('replace');

                    return;
                }
            }
        } finally {
            $store->release($id, [$this->storageKey]);
        }
    }

    /**
     * Reads and removes the value in one step. When the removal is dropped,
     * in a read-only request, it answers the value it leaves.
     */
    public function remove(string $name): mixed
    {
        $id = $this->storage->removeId('remove');

        return null === $id ? $this->read([$this->storageKey, $name]) : $this->storage->getStore()->take($id, [$this->storageKey, $name]);
    }

    /**
     * Reads and removes every attribute in one step. When the removal is
     * dropped, in a read-only request, it answers the attributes it leaves.
     *
     * @return array<string|int, mixed>
     */
    public function clear(): array
    {
        $id = $this->storage->removeId('clear');
        $attributes = null === $id ? $this->read([$this->storageKey]) : $this->storage->getStore()->take($id, [$this->storageKey]);

        return \is_array($attributes) ? $attributes : [];
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(strval(...), array_keys($this->all()));
    }

    /**
     * The attributes by name; a numeric name comes as a string too.
     *
     * @return \ArrayIterator<array-key, mixed>
     */
    public function getIterator(): \ArrayIterator
    {
        return new
            /** @extends \ArrayIterator<array-key, mixed> */
            class($this->all()) extends \ArrayIterator {
                public function key(): string
                {
                    // a numeric name comes back from an array as an int
                    return (string) parent::key();
                }
            };
    }

    public function count(): int
    {
        return \count($this->all());
    }

    /**
     * Locks the value, reads it, hands it to $change and writes what that
     * returns; the write gives the lock back. When anything throws once the
     * lock is taken, $change, the check of the value it returns or the
     * write, the lock is given back before the exception leaves.
     *
     * On an ended id $change gets null and what it returns is not written;
     * in a read-only request it gets the stored value, and what it returns
     * is not written either.
     *
     * @param list<string>           $path
     * @param callable(mixed): mixed $change
     *
     * @return mixed what $change returned
     *
     * @throws UnstorableValueException for an object the store cannot store; nothing is written
     * @throws PathConflictException    when a level of the path holds a value in the way; nothing is written
     * @throws LockException            when the lock is not free in time, or its lifetime ran out before the write
     */
    public function update(array $path, callable $change): mixed
    {
        // refused before the id is asked for, which may issue one
        $path = $this->path($path);
        $id = $this->storage->writeId('update');

        if (null === $id) {
            return $change($this->read($path));
        }

        $store = $this->storage->getStore();
        $store->lock($id, $path);

        try {
            $value = $change($store->get($id, $path));
            $store->validate($path, $value);
            $written = $store->set($id, $path, $value);
        } catch (\Throwable $e) {
            // only a write that went through gives the lock back
            try {
                $store->release($id, $path);
            } catch (StoreException) {
                // the lock expires by itself; the first failure is the one told
            }

            throw $e;
        }

        if (!$written) {
            $this->storage->dropped('update');
        }

        return $value;
    }

    /**
     * Adds $by to the number at the path, which starts from 0.
     *
     * @param list<string> $path
     *
     * @return int|float|null the new number; null when the id is ended
     */
    public function increment(array $path, int|float $by = 1): int|float|null
    {
        $path = $this->path($path);
        $id = $this->storage->writeId('increment');

        if (null === $id) {
            return null;
        }

        $number = $this->storage->getStore()->increment($id, $path, $by);

        if (null === $number) {
            $this->storage->dropped('increment');
        }

        return $number;
    }

    /**
     * Adds the value to the end of the list at the path and keeps the newest
     * $limit entries; 0 keeps all.
     *
     * @param list<string> $path
     *
     * @throws UnstorableValueException for an object the store cannot store; no id is issued for it
     */
    public function append(array $path, mixed $value, int $limit = 0): void
    {
        $path = $this->path($path);
        $this->storage->getStore()->validate($path, $value);
        $id = $this->storage->writeId('append');

        if (null !== $id && !$this->storage->getStore()->append($id, $path, $value, $limit)) {
            $this->storage->dropped('append');
        }
    }

    /**
     * Locks the value and reads it. The lock holds up every other request's
     * read and write there until release(), or a set() or update() of exactly
     * that path, or the end of the request, and no longer than its lifetime:
     * a write there after that throws LockException. In a read-only request
     * it takes no lock, since every write of an attribute is dropped, and
     * reads the value.
     *
     * @param list<string> $path
     *
     * @throws LockException when the lock is not free in time
     */
    public function getLocked(array $path): mixed
    {
        $path = $this->path($path);
        // a lock goes where the write after it goes
        $id = $this->storage->writeId('lock');

        if (null === $id) {
            return $this->read($path);
        }

        $store = $this->storage->getStore();
        $store->lock($id, $path);

        return $store->get($id, $path);
    }

    /**
     * Gives back the lock getLocked() took on the path.
     *
     * @param list<string> $path
     */
    public function release(array $path): void
    {
        $this->storage->getStore()->release($this->storage->lockId(), $this->path($path));
    }

    /**
     * The value at the path as a read answers it: what is stored, nothing on
     * an ended id or one without a document.
     *
     * @param non-empty-list<string> $path
     */
    private function read(array $path): mixed
    {
        $id = $this->storage->readId();

        return null === $id ? null : $this->storage->getStore()->get($id, $path);
    }

    /**
     * @param list<string> $path
     *
     * @return non-empty-list<string>
     */
    private function path(array $path): array
    {
        if ([] === $path) {
            throw new \InvalidArgumentException('A path names at least one attribute.');
        }

        return [$this->storageKey, ...$path];
    }
}
