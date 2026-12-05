<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Flash;

use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Store\UnstorableValueException;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;

/**
 * Flash messages in the store: add() appends to the type's list, get() and
 * all() read and remove in one step, so a message is shown by one request
 * only, and two requests adding at the same time both keep theirs.
 *
 * A request whose id change failed (see RealtimeSession::isReadOnly())
 * stores nothing more but flash messages: they are added, set and taken on
 * the session the browser arrived with, while it is stored and the request
 * is still on it, so that a message about the failed login reaches the next
 * page. On any other id, and while the session is aside, they are dropped as
 * every write is. A write the store fails at is dropped there too and logged
 * as a warning, so that the failed login still gets its response; get() and
 * all() throw as in any request when the store cannot be read.
 */
final class RealtimeFlashBag implements FlashBagInterface
{
    private string $name = 'flashes';

    public function __construct(
        private readonly RealtimeSessionStorage $storage,
        private readonly string $storageKey = '_symfony_flashes',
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
     * Takes nothing: the messages are read from the store when asked for.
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

    /**
     * @throws UnstorableValueException for an object the store cannot store; no id is issued for it
     * @throws StoreException           when the store fails, but in a read-only request
     */
    public function add(string $type, mixed $message): void
    {
        // refused before the id is asked for, which may issue one
        $this->storage->getStore()->validate([$this->storageKey, $type], $message);

        try {
            $id = $this->storage->flashWriteId($this, 'add');

            if (null !== $id && !$this->storage->getStore()->append($id, [$this->storageKey, $type], $message)) {
                $this->storage->dropped('add');
            }
        } catch (StoreException $e) {
            $this->storage->flashFailed($this, 'add', $e);
        }
    }

    /**
     * @param string|array<mixed> $messages
     *
     * @throws UnstorableValueException for an object the store cannot store; no id is issued for it
     * @throws StoreException           when the store fails, but in a read-only request
     */
    public function set(string $type, string|array $messages): void
    {
        $this->storage->getStore()->validate([$this->storageKey, $type], (array) $messages);

        try {
            $id = $this->storage->flashWriteId($this, 'set');

            if (null !== $id && !$this->storage->getStore()->set($id, [$this->storageKey, $type], (array) $messages)) {
                $this->storage->dropped('set');
            }
        } catch (StoreException $e) {
            $this->storage->flashFailed($this, 'set', $e);
        }
    }

    /**
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    public function peek(string $type, array $default = []): array
    {
        $id = $this->storage->readId();

        return self::messages(null === $id ? null : $this->storage->getStore()->get($id, [$this->storageKey, $type]), $default);
    }

    /**
     * @return array<mixed>
     */
    public function peekAll(): array
    {
        $id = $this->storage->readId();
        $flashes = null === $id ? null : $this->storage->getStore()->get($id, [$this->storageKey]);

        return \is_array($flashes) ? $flashes : [];
    }

    /**
     * Reads and removes the type's messages in one step, in a read-only
     * request too. When the removal is dropped, it answers what a read
     * answers.
     *
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    public function get(string $type, array $default = []): array
    {
        $id = $this->storage->flashRemoveId($this, 'get');

        if (null === $id) {
            return $this->peek($type, $default);
        }

        return self::messages($this->storage->getStore()->take($id, [$this->storageKey, $type]), $default);
    }

    /**
     * Reads and removes every message in one step, in a read-only request
     * too. When the removal is dropped, it answers what a read answers.
     *
     * @return array<mixed>
     */
    public function all(): array
    {
        $id = $this->storage->flashRemoveId($this, 'all');

        if (null === $id) {
            return $this->peekAll();
        }

        $flashes = $this->storage->getStore()->take($id, [$this->storageKey]);

        return \is_array($flashes) ? $flashes : [];
    }

    /**
     * Replaces every message while the bag is locked, so no other request adds
     * one in between. The lock is given back however the replacement ends;
     * when the store fails at the replacement and at giving the lock back,
     * the first failure is the one thrown, and the lock expires by itself.
     *
     * @param array<mixed> $messages
     *
     * @throws UnstorableValueException for an object the store cannot store; nothing is removed or written then
     * @throws LockException            when the bag's lock is not free in time, or its lifetime ran out before a write; what was removed and written before stays
     * @throws StoreException           when the store fails, but in a read-only request
     */
    public function setAll(array $messages): void
    {
        $store = $this->storage->getStore();

        // every type checked before anything is removed
        foreach ($messages as $type => $typeMessages) {
            $store->validate([$this->storageKey, (string) $type], $typeMessages);
        }

        try {
            $id = $this->storage->flashWriteId($this, 'setAll');

            if (null !== $id && !$this->replaceAll($id, $messages)) {
                $this->storage->dropped('setAll');
            }
        } catch (StoreException $e) {
            $this->storage->flashFailed($this, 'setAll', $e);
        }
    }

    public function has(string $type): bool
    {
        $id = $this->storage->readId();

        return null !== $id && (bool) $this->storage->getStore()->get($id, [$this->storageKey, $type]);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(strval(...), array_keys($this->peekAll()));
    }

    /**
     * @return array<mixed>
     */
    public function clear(): array
    {
        return $this->all();
    }

    /**
     * Replaces every message while the bag is locked; false when the store
     * dropped a write, as the id is ended. The lock is given back however
     * the replacement ends.
     *
     * @param array<mixed> $messages
     */
    private function replaceAll(#[\SensitiveParameter] string $id, array $messages): bool
    {
        $store = $this->storage->getStore();
        $store->lock($id, [$this->storageKey]);

        try {
            $written = $this->removeAndSet($id, $messages);
        } catch (\Throwable $e) {
            try {
                $store->release($id, [$this->storageKey]);
            } catch (StoreException) {
                // the lock expires by itself; the first failure is the one told
            }

            throw $e;
        }

        $store->release($id, [$this->storageKey]);

        return $written;
    }

    /**
     * Removes every message and writes the new ones; false when the store
     * dropped a write, as the id is ended.
     *
     * @param array<mixed> $messages
     */
    private function removeAndSet(#[\SensitiveParameter] string $id, array $messages): bool
    {
        $store = $this->storage->getStore();

        if (!$store->remove($id, [$this->storageKey])) {
            return false;
        }

        foreach ($messages as $type => $typeMessages) {
            if (!$store->set($id, [$this->storageKey, (string) $type], $typeMessages)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a type holds as messages: $default when it holds none.
     *
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    private static function messages(mixed $value, array $default): array
    {
        if (!$value) {
            return $default;
        }

        return \is_array($value) ? $value : [$value];
    }
}
