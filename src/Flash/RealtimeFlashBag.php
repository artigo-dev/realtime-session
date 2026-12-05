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
use Artigo\Session\Store\UnstorableValueException;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;

/**
 * Flash messages in the store: add() appends to the type's list, get() and
 * all() read and remove in one step, so a message is shown by one request
 * only, and two requests adding at the same time both keep theirs.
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
     */
    public function add(string $type, mixed $message): void
    {
        // refused before the id is asked for, which may issue one
        $this->storage->getStore()->validate([$this->storageKey, $type], $message);
        $id = $this->storage->writeId('add');

        if (null !== $id && !$this->storage->getStore()->append($id, [$this->storageKey, $type], $message)) {
            $this->storage->dropped('add');
        }
    }

    /**
     * @param string|array<mixed> $messages
     *
     * @throws UnstorableValueException for an object the store cannot store; no id is issued for it
     */
    public function set(string $type, string|array $messages): void
    {
        $this->storage->getStore()->validate([$this->storageKey, $type], (array) $messages);
        $id = $this->storage->writeId('set');

        if (null !== $id && !$this->storage->getStore()->set($id, [$this->storageKey, $type], (array) $messages)) {
            $this->storage->dropped('set');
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
     * Reads and removes the type's messages in one step. When the removal is
     * dropped, in a read-only request, it answers the messages it leaves.
     *
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    public function get(string $type, array $default = []): array
    {
        $id = $this->storage->removeId('get');

        if (null === $id) {
            return $this->peek($type, $default);
        }

        return self::messages($this->storage->getStore()->take($id, [$this->storageKey, $type]), $default);
    }

    /**
     * Reads and removes every message in one step. When the removal is
     * dropped, in a read-only request, it answers the messages it leaves.
     *
     * @return array<mixed>
     */
    public function all(): array
    {
        $id = $this->storage->removeId('all');

        if (null === $id) {
            return $this->peekAll();
        }

        $flashes = $this->storage->getStore()->take($id, [$this->storageKey]);

        return \is_array($flashes) ? $flashes : [];
    }

    /**
     * Replaces every message while the bag is locked, so no other request adds
     * one in between.
     *
     * @param array<mixed> $messages
     *
     * @throws UnstorableValueException for an object the store cannot store; nothing is removed or written then
     * @throws LockException            when the bag's lock is not free in time, or its lifetime ran out before a write; what was removed and written before stays
     */
    public function setAll(array $messages): void
    {
        $store = $this->storage->getStore();

        // every type checked before anything is removed
        foreach ($messages as $type => $typeMessages) {
            $store->validate([$this->storageKey, (string) $type], $typeMessages);
        }

        $id = $this->storage->writeId('setAll');

        if (null === $id) {
            return;
        }

        $store->lock($id, [$this->storageKey]);

        try {
            if (!$store->remove($id, [$this->storageKey])) {
                $this->storage->dropped('setAll');

                return;
            }

            foreach ($messages as $type => $typeMessages) {
                if (!$store->set($id, [$this->storageKey, (string) $type], $typeMessages)) {
                    $this->storage->dropped('setAll');

                    return;
                }
            }
        } finally {
            $store->release($id, [$this->storageKey]);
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
