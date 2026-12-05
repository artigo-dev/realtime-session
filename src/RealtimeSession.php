<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session;

use Artigo\Session\Attribute\RealtimeAttributeBag;
use Artigo\Session\Flash\RealtimeFlashBag;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\PathConflictException;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * A Session whose values are read and written in the store one at a time.
 *
 * It extends Symfony's Session so that its usage counter and bag proxies keep
 * working: security and CSRF read through the counter without marking the
 * session used, and "used" is what makes a response private.
 *
 * Besides the attributes by name, it works on a value below the attribute bag
 * by name or by path, a list of keys one per level: update(), increment()
 * and append() change it in one step, getLocked() holds it for this request
 * until release() or a write of it. Each of them counts as use of the session,
 * as get() and set() do.
 */
final class RealtimeSession extends Session
{
    private readonly RealtimeSessionStorage $realtimeStorage;

    private readonly string $attributeBagName;

    private readonly ?\Closure $usageCallback;

    public function __construct(
        RealtimeSessionStorage $storage,
        ?RealtimeAttributeBag $attributes = null,
        ?FlashBagInterface $flashes = null,
        ?callable $usageReporter = null,
    ) {
        $attributes ??= new RealtimeAttributeBag($storage);
        $this->realtimeStorage = $storage;
        $this->attributeBagName = $attributes->getName();
        $this->usageCallback = null === $usageReporter ? null : $usageReporter(...);

        parent::__construct($storage, $attributes, $flashes ?? new RealtimeFlashBag($storage), $usageReporter);
    }

    /**
     * Locks the value, reads it, hands it to $change and writes what that
     * returns, all while other requests wait for it. When $change throws, the
     * lock is given back and nothing is written; so it is when the write
     * throws, for a value in the way of the path say. On an ended id $change
     * gets null and nothing is written; in a read-only request (see
     * isReadOnly()) it gets the stored value, and nothing is written either.
     *
     * @param string|list<string>    $name
     * @param callable(mixed): mixed $change
     *
     * @return mixed what $change returned
     *
     * @throws LockException         when the lock is not free within lock.wait, or its lifetime ran out before the write;
     *                               nothing is written then
     * @throws PathConflictException when a level of the path holds a value in the way, once the lock is given back
     * @throws \Throwable            what $change throws, once the lock is given back
     */
    public function update(string|array $name, callable $change): mixed
    {
        return $this->attributes()->update(self::path($name), $change);
    }

    /**
     * Adds $by to the number, which starts from 0.
     *
     * @param string|list<string> $name
     *
     * @return int|float|null the new number; null when the id is ended
     */
    public function increment(string|array $name, int|float $by = 1): int|float|null
    {
        return $this->attributes()->increment(self::path($name), $by);
    }

    /**
     * Adds the value to the end of the list and keeps the newest $limit
     * entries; 0 keeps all.
     *
     * @param string|list<string> $name
     */
    public function append(string|array $name, mixed $value, int $limit = 0): void
    {
        $this->attributes()->append(self::path($name), $value, $limit);
    }

    /**
     * Locks the value and reads it. Other requests wait for it until
     * release(), a set() or update() of it, or the end of this request, and
     * no longer than the lock's lifetime: a write of it after that throws
     * LockException and writes nothing.
     *
     * @param string|list<string> $name
     *
     * @throws LockException when the lock is not free within lock.wait
     */
    public function getLocked(string|array $name): mixed
    {
        return $this->attributes()->getLocked(self::path($name));
    }

    /**
     * Gives back the lock getLocked() took.
     *
     * @param string|list<string> $name
     */
    public function release(string|array $name): void
    {
        $this->attributes()->release(self::path($name));
    }

    /**
     * Whether the session id was ended while this request ran, by a logout
     * or an id change in another request: reads then answer nothing and
     * writes are dropped. False for a request that came with an id ended
     * before it: that request starts on a fresh id at its first write.
     */
    public function isEnded(): bool
    {
        $this->attributes();

        return $this->realtimeStorage->isEnded();
    }

    /**
     * Whether this request takes no more writes but flash messages: a
     * migrate(true) or an invalidate() of it threw, at a login say, and the
     * session stayed on its old id. Every other write is dropped from then
     * on, so the login is not signed in on that id, and reads answer what is
     * stored; the response sends no cookie. Flash messages are still stored
     * while the session the browser came with is still there, so the next
     * page shows them; otherwise they are dropped, and so is one the store
     * fails at, which is logged. An id change that succeeds later in the
     * request, invalidate() say, ends it; the next request starts without it.
     */
    public function isReadOnly(): bool
    {
        return $this->realtimeStorage->isReadOnly();
    }

    /**
     * Whether the session holds nothing, asked of the store. Counts as use as
     * Session::isEmpty() does.
     *
     * @internal
     */
    public function isEmpty(): bool
    {
        if ($this->isStarted()) {
            $usageIndex = &$this->getUsageIndex();
            ++$usageIndex;

            if (null !== $this->usageCallback && 0 <= $usageIndex) {
                ($this->usageCallback)();
            }
        }

        return $this->realtimeStorage->holdsNothing();
    }

    /**
     * The storage, for the session listener: asking it does not count as use.
     */
    public function getStorage(): RealtimeSessionStorage
    {
        return $this->realtimeStorage;
    }

    private function attributes(): RealtimeAttributeBag
    {
        // through getBag(), which counts the use
        $bag = $this->getBag($this->attributeBagName);

        if (!$bag instanceof RealtimeAttributeBag) {
            throw new \LogicException(\sprintf('The attribute bag "%s" is not a "%s".', $this->attributeBagName, RealtimeAttributeBag::class));
        }

        return $bag;
    }

    /**
     * The bag refuses an empty path.
     *
     * @param string|list<string> $name
     *
     * @return list<string>
     */
    private static function path(string|array $name): array
    {
        return \is_string($name) ? [$name] : $name;
    }
}
