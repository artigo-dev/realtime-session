<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Storage;

use Artigo\Session\Flash\RealtimeFlashBag;
use Artigo\Session\Store\SessionState;
use Artigo\Session\Store\SessionStatus;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Store\SlowIdChangeException;
use Artigo\Session\Store\StoreException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A session storage on a SessionStoreInterface: it holds the id and the bags,
 * while the values live in the store and are read and written one at a time
 * by the bags. Nothing is loaded up front and nothing is written at the end,
 * except for the part of a bag that is not one of this package's.
 *
 * Ids are 32 characters of [0-9A-Za-z]. An id handed in that the store has no
 * document for is not taken over: reads answer nothing, and the first write
 * goes to a fresh id. Nothing is created by reading. Only an id this storage
 * issued, a fresh one or the new id of an id change, gets its document from
 * a write.
 *
 * An id is ended for a request in one of two ways, told apart by the touch
 * that starts the storage on it:
 *
 *  - Ended before: the touch finds it ended. It is not taken over either,
 *    as an id without a document: reads answer nothing and the first write
 *    goes to a fresh id, whose cookie the response carries. The id that
 *    replaced it, which its mark may name, is never reached. isEnded() is
 *    false.
 *  - Ended while the request runs: the touch found the session, and a later
 *    read, write or touch finds the mark, or the document gone, ended
 *    elsewhere however long ago or expired. From then on reads answer
 *    nothing, writes are dropped and no fresh id is taken for them; isEnded()
 *    is true.
 *
 * Changing the id, for migrate() and invalidate():
 *
 *     regenerate(false)                 copies the session to a fresh id, the old one stays
 *     regenerate(true)                  moves it; the old id is ended and names the new one
 *     clear(), then regenerate(true)    ends the id and every id that replaced it while the
 *                                       request ran, then a fresh id
 *     any of them on an id handed in    a fresh, empty id; the id that replaced it is left
 *     already ended                     alone, so an old cookie cannot end that session
 *
 * Otherwise, on an id ended while the request ran, regenerate() answers with
 * a fresh, empty id as well.
 *
 * Each answers true and leaves a usable session. A move slower than a lock
 * lives, which another request undid meanwhile, is tried once more, to
 * another new id. A move the store could not make throws its
 * StoreException, and so does that second try when it fails as well: the
 * session stays on its id with its values and no new id is taken, or, when
 * the store could not even put it back, is ended for the rest of the
 * request and back on its id for a later one. A change of id gives back
 * every lock the store holds.
 *
 * A regenerate(true) that throws, at its move, its end() or before them,
 * makes the request read-only (see isReadOnly()): it stores nothing more
 * but flash messages, so a login's token, which the firewall writes at the
 * response whatever the move did, never signs in an id that did not change.
 * The flash messages go to the browser's own session, so that a message
 * about the failed login reaches the next page: the id the request came
 * with, when it had its document as the storage started on it and the
 * request is still on it. On any other id they are dropped, so they never
 * create a document or issue an id; so is one the store cannot write, which
 * is logged and not thrown. A regenerate(false) that throws does not make
 * the request read-only: its id stays as live as a copy leaves it.
 *
 * save() gives back the locks, writes back the bags that are not this
 * package's, and asks the store once what the id stands for; the session
 * listener decides the cookie from that answer. A read-only request writes
 * nothing back and asks nothing. A use after save() starts the storage
 * again.
 *
 * One store object is one holder of locks: give each request served at the
 * same time a store of its own. save() and reset() give back every lock it
 * holds; reset() logs a lock it could not give back, which expires by its
 * lifetime.
 */
final class RealtimeSessionStorage implements SessionStorageInterface, ResetInterface
{
    /**
     * The ids this storage issues and takes.
     */
    public const ID_PATTERN = '/^[0-9A-Za-z]{32}\z/';

    private const ID_LENGTH = 32;

    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * An id this storage issued, without a document yet.
     */
    private const FRESH = 'fresh';

    /**
     * An id handed in that the store has no document for, or that was ended
     * before this request: read as empty, replaced by a fresh id at the first
     * write.
     */
    private const UNADOPTED = 'unadopted';

    /**
     * An id whose document may exist: reads and writes go to the store.
     */
    private const DOCUMENT = 'document';

    /**
     * An id ended while the request ran on it: reads answer nothing, writes
     * are dropped.
     */
    private const ENDED = 'ended';

    private string $id = '';

    /**
     * What the id stands for; null for an id handed in and not asked about
     * yet.
     *
     * @var self::FRESH|self::UNADOPTED|self::DOCUMENT|self::ENDED|null
     */
    private ?string $state = null;

    private bool $started = false;

    /**
     * The id handed in, when it had its document as the storage started on
     * it: the browser's own session, the one place a read-only request still
     * stores flash messages. Null for an id this storage issued, one handed
     * in without a document, and once the request left the id.
     */
    private ?string $arrivedOn = null;

    /**
     * Whether another request ended an id of this one: the id handed in,
     * before this request or while it ran, or one this request moved to.
     */
    private bool $endedElsewhere = false;

    /**
     * Whether clear() ran with no write after it, so that regenerate(true)
     * ends the session instead of moving an emptied one.
     */
    private bool $cleared = false;

    /**
     * Whether an id change of this request failed and left the session on
     * its old id: the request's writes, but flash messages on the session it
     * arrived with, are dropped until an id change succeeds.
     */
    private bool $readOnly = false;

    /**
     * Whether a write was dropped since the request became read-only, so
     * that the warning is logged once.
     */
    private bool $refusalLogged = false;

    /**
     * The cookie lifetime the last id change was asked for.
     */
    private ?int $cookieLifetime = null;

    /**
     * The answer of the touch in the last save().
     */
    private ?SessionStatus $savedStatus = null;

    private bool $metadataInitialized = false;

    /**
     * @var array<string, SessionBagInterface>
     */
    private array $bags = [];

    /**
     * The storage keys of this package's bags, which read the store
     * themselves.
     *
     * @var array<string, true>
     */
    private array $claimed = [];

    /**
     * The part of each bag as handed to its initialize(): what was read for a
     * bag that is not this package's, an empty array for one that is.
     *
     * @var array<string, array<mixed>>
     */
    private array $data = [];

    /**
     * The serialized part of each bag that is not this package's, as read,
     * to tell whether it changed; null where serialize() refused it.
     *
     * @var array<string, string|null>
     */
    private array $loaded = [];

    private RealtimeMetadataBag $metadataBag;

    public function __construct(
        private readonly SessionStoreInterface $store,
        private string $name = 'PHPSESSID',
        ?RealtimeMetadataBag $metadataBag = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->metadataBag = $metadataBag ?? new RealtimeMetadataBag();
    }

    public function start(): bool
    {
        if ($this->started) {
            return true;
        }

        $status = null;

        if ('' === $this->id) {
            $this->issueId();
        } elseif (null === $this->state) {
            // an id handed in is taken up anew: what a store serving an
            // earlier request learnt of it does not count
            $this->store->forget($this->id);
            $status = $this->store->touch($this->id);
            $this->state = match ($status->state) {
                SessionState::Live => self::DOCUMENT,
                // ended before this request: not taken over either, so the
                // request's writes go to a fresh id, never to the id the
                // mark may name
                SessionState::Ended => self::UNADOPTED,
                // no document: the id is not taken over
                SessionState::Empty => $status->hasDocument ? self::DOCUMENT : self::UNADOPTED,
            };
            // an id handed in after the id change failed is not the
            // session the request arrived with
            $this->arrivedOn = !$this->readOnly && self::DOCUMENT === $this->state ? $this->id : null;
            // the browser may hold the cookie of the id that replaced it
            $this->endedElsewhere = $status->isEnded();
        } elseif (self::DOCUMENT === $this->state) {
            // a start after save(): another request may have ended the id
            if ($this->store->touch($this->id)->isEnded()) {
                $this->endedByAnother();
            }
        }

        if (!$this->metadataInitialized) {
            $this->initializeMetadata($status);
        }

        $this->started = true;
        $this->loadBags();

        return true;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @throws \LogicException           when the storage has started
     * @throws \InvalidArgumentException when the id is none this storage takes
     */
    public function setId(#[\SensitiveParameter] string $id): void
    {
        if ($this->started) {
            throw new \LogicException('Cannot set session ID after the session has started.');
        }

        if ('' !== $id && 1 !== preg_match(self::ID_PATTERN, $id)) {
            throw new \InvalidArgumentException('The session id must be 32 characters of [0-9A-Za-z].');
        }

        $this->id = $id;
        $this->state = null;
        $this->arrivedOn = null;
        $this->endedElsewhere = false;
        $this->metadataInitialized = false;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        try {
            $this->changeId($destroy, $lifetime);
        } catch (\Throwable $e) {
            // the session stays on its old id, or goes back there later:
            // nothing the request writes from now on is stored under it
            if ($destroy) {
                $this->readOnly = true;
            }

            throw $e;
        }

        // the request is on another id now
        $this->readOnly = false;
        $this->refusalLogged = false;

        return true;
    }

    /**
     * @throws \RuntimeException when the storage has not started, or was saved
     *                           and not used since
     */
    public function save(): void
    {
        if (!$this->started) {
            throw new \RuntimeException('Trying to save a session that was not started yet or was already closed.');
        }

        try {
            $this->store->releaseAll();
            $this->writeBack();
            $this->noteEndedByStore();

            // after the write-back, which can create the document; a request
            // whose id change failed renews nothing either
            $this->savedStatus = $this->readOnly ? null : match ($this->state) {
                self::DOCUMENT => $this->touchAtSave(),
                self::ENDED => new SessionStatus(SessionState::Ended),
                default => new SessionStatus(SessionState::Empty),
            };
        } finally {
            $this->started = false;
            $this->cleared = false;
        }
    }

    public function clear(): void
    {
        $this->start();

        foreach ($this->bags as $bag) {
            $bag->clear();
        }

        $this->cleared = true;
    }

    public function getBag(string $name): SessionBagInterface
    {
        if (!isset($this->bags[$name])) {
            throw new \InvalidArgumentException(\sprintf('The SessionBagInterface "%s" is not registered.', $name));
        }

        $this->start();

        return $this->bags[$name];
    }

    /**
     * @throws \LogicException when the storage has started
     */
    public function registerBag(SessionBagInterface $bag): void
    {
        if ($this->started) {
            throw new \LogicException('Cannot register a bag when the session is already started.');
        }

        $this->bags[$bag->getName()] = $bag;
    }

    public function getMetadataBag(): RealtimeMetadataBag
    {
        return $this->metadataBag;
    }

    /**
     * Gives back every lock, makes the store forget what it learnt of ids,
     * and forgets the id, its state, the statuses and whether the request
     * was read-only, so that nothing of one request reaches the next one of
     * a worker. It throws nothing of the store's: a failure of the store is
     * logged as a warning, and everything else is forgotten all the same.
     */
    public function reset(): void
    {
        try {
            $this->store->reset();
        } catch (\Throwable $e) {
            // the next request starts clean all the same: a lock that could
            // not be given back expires by its lifetime; the message of a
            // store's error carries no id
            $this->logger?->warning('The session store could not give back its locks at the reset; they expire by themselves: {message}', ['message' => $e->getMessage()]);
        } finally {
            $this->id = '';
            $this->state = null;
            $this->arrivedOn = null;
            $this->started = false;
            $this->endedElsewhere = false;
            $this->cleared = false;
            $this->readOnly = false;
            $this->refusalLogged = false;
            $this->cookieLifetime = null;
            $this->savedStatus = null;
            $this->metadataInitialized = false;
            $this->metadataBag->stampNew();
            $this->data = [];
            $this->loaded = [];
        }
    }

    /**
     * What the store answered in the last save(): live, empty or ended. Null
     * when the storage was not saved since it was made or reset, or when the
     * last save() was in a read-only request, which asks the store nothing.
     */
    public function getSavedStatus(): ?SessionStatus
    {
        return $this->savedStatus;
    }

    /**
     * Whether the id was ended while the request ran on it: found so by a
     * read, a write or a touch of the store after the one that started the
     * storage. An id that was ended before is not taken over, and this
     * answers false for it.
     */
    public function isEnded(): bool
    {
        $this->noteEndedByStore();

        return self::ENDED === $this->state;
    }

    /**
     * Whether the request takes no more writes but flash messages: an id
     * change of it, by regenerate(true), threw, and the session stays on its
     * old id, or is aside until a later request puts it back there. From
     * then on every other write of the request is dropped, at save() too,
     * which renews nothing then, and logged once as a warning; reads answer
     * what is stored, and the session listener sends no cookie. Flash
     * messages are added, set and taken on the id the request arrived with,
     * while that is the browser's own session and still stored; otherwise
     * they are dropped too, and one the store fails to take is dropped and
     * logged. An id change that succeeds later in the request ends it, as
     * the request is on another id then; so does reset().
     */
    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * Whether another request ended an id of this one: the id handed in,
     * before this request or while it ran, or one this request moved to. The
     * browser may then already hold the cookie of the id that replaced it,
     * under the same name.
     */
    public function wasEndedElsewhere(): bool
    {
        return $this->endedElsewhere;
    }

    /**
     * The cookie lifetime that migrate() or invalidate() was given, null when
     * none was.
     */
    public function getCookieLifetime(): ?int
    {
        return $this->cookieLifetime;
    }

    /**
     * Whether the session holds nothing: no value in the store, and nothing in
     * the part of a bag that is not this package's.
     */
    public function holdsNothing(): bool
    {
        foreach ($this->data as $key => $part) {
            if (!isset($this->claimed[$key]) && [] !== $part) {
                return false;
            }
        }

        $this->noteEndedByStore();

        if (self::DOCUMENT !== $this->state) {
            return true;
        }

        foreach ($this->store->all($this->id) as $key => $value) {
            // the store's copy of such a part may be older than the bag's
            if (isset($this->data[$key]) && !isset($this->claimed[$key])) {
                continue;
            }

            if ([] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @internal for the bags of this package
     */
    public function claim(string $storageKey): void
    {
        $this->claimed[$storageKey] = true;
    }

    /**
     * @internal for the bags and the session listener of this package
     */
    public function getStore(): SessionStoreInterface
    {
        return $this->store;
    }

    /**
     * The id to read from; null when nothing can be stored under it.
     *
     * @internal for the bags of this package
     */
    public function readId(): ?string
    {
        $this->start();
        $this->noteEndedByStore();

        return self::DOCUMENT === $this->state ? $this->id : null;
    }

    /**
     * The id to write to, a fresh one in place of an id not taken over; null
     * when the write is dropped, as the id is ended or the request
     * read-only.
     *
     * @internal for the bags of this package
     */
    public function writeId(string $operation): ?string
    {
        $this->start();

        // before a fresh id is issued in place of one not taken over
        if ($this->readOnly) {
            $this->refuse($operation);

            return null;
        }

        $this->noteEndedByStore();

        if (self::ENDED === $this->state) {
            $this->logDropped($operation);

            return null;
        }

        if (self::UNADOPTED === $this->state) {
            $this->issueId();
        }

        $this->state = self::DOCUMENT;
        $this->cleared = false;

        return $this->id;
    }

    /**
     * The id to remove from; null when there is nothing to remove, or when
     * the removal is dropped, as the id is ended or the request read-only.
     *
     * @internal for the bags of this package
     */
    public function removeId(string $operation): ?string
    {
        $this->start();

        if ($this->readOnly) {
            $this->refuse($operation);

            return null;
        }

        $this->noteEndedByStore();

        if (self::ENDED === $this->state) {
            $this->logDropped($operation);
        }

        return self::DOCUMENT === $this->state ? $this->id : null;
    }

    /**
     * The id a flash message is written to: as writeId(), and in a read-only
     * request the browser's own session, so that a message about the failed
     * login reaches the next page. The flash bag of this package takes this
     * way, passing itself, and writes under its bag's storage key; a
     * RealtimeFlashBag an application builds on another bag's key writes
     * there, as it can through the store directly.
     *
     * @internal for the flash bag of this package
     */
    public function flashWriteId(RealtimeFlashBag $bag, string $operation): ?string
    {
        // in a read-only request the write leaves a clear() before it in
        // force: the clear's removal of the attributes was dropped, so a
        // regenerate(true) after it ends the session instead of moving them
        return $this->readOnly ? $this->arrivalId($operation) : $this->writeId($operation);
    }

    /**
     * The id flash messages are taken from: as removeId(), and in a read-only
     * request the browser's own session. The flash bag of this package takes
     * this way, passing itself, and takes from its bag's storage key; a
     * RealtimeFlashBag an application builds on another bag's key takes from
     * there, as it can through the store directly.
     *
     * @internal for the flash bag of this package
     */
    public function flashRemoveId(RealtimeFlashBag $bag, string $operation): ?string
    {
        return $this->readOnly ? $this->arrivalId($operation) : $this->removeId($operation);
    }

    /**
     * Tells a flash write that failed in the store: in a read-only request
     * the write is dropped and logged, so that the response of a failed
     * login is still sent; in any other request the failure is thrown.
     *
     * @internal for the flash bag of this package
     *
     * @throws StoreException the failure, when the request is not read-only
     */
    public function flashFailed(RealtimeFlashBag $bag, string $operation, StoreException $failure): void
    {
        if (!$this->readOnly) {
            throw $failure;
        }

        // the message of a store's error carries no id
        $this->logger?->warning('The session store failed at a flash message after the session id could not be changed; the {operation} was not finished: {message}', ['operation' => $operation, 'message' => $failure->getMessage()]);
    }

    /**
     * The id a read-only request arrived with, while it is the browser's own
     * session: it had its document as the storage started, the request is
     * still on it and it is not ended. Otherwise null, logged as a dropped
     * write: no document is created and no id issued, as the response sends
     * no cookie.
     */
    private function arrivalId(string $operation): ?string
    {
        $this->start();
        $this->noteEndedByStore();

        if (null === $this->arrivedOn || self::ENDED === $this->state) {
            $this->refuse($operation);

            return null;
        }

        return $this->id;
    }

    /**
     * The id locks are given back on.
     *
     * @internal for the bags of this package
     */
    public function lockId(): string
    {
        $this->start();

        return $this->id;
    }

    /**
     * Notes that the store dropped a write because the id is ended.
     *
     * @internal for the bags of this package
     */
    public function dropped(string $operation): void
    {
        $this->endedByAnother();
        $this->logDropped($operation);
    }

    /**
     * The id change of regenerate().
     *
     * @throws SlowIdChangeException when a move was too slow twice; the session stays on its id
     */
    private function changeId(bool $destroy, ?int $lifetime): void
    {
        $this->start();

        $this->metadataBag->stampNew($lifetime);

        if (null !== $lifetime) {
            $this->cookieLifetime = $lifetime;
        }

        $cleared = $this->cleared;
        $this->cleared = false;
        $this->noteEndedByStore();

        // a lock on the old id guards nothing the request still writes
        $this->store->releaseAll();

        // an id ended before this request is not taken over, so it is never
        // ended again: its mark may name the session that replaced it, which
        // an old cookie must not end
        if ($destroy && $cleared && (self::DOCUMENT === $this->state || self::ENDED === $this->state)) {
            // the session may have moved on meanwhile: the ids it moved to end too
            $this->store->end($this->id);
            $this->freshId();

            return;
        }

        if (self::DOCUMENT !== $this->state) {
            $this->freshId();

            return;
        }

        // a move undone meanwhile throws, and the session stays on its id
        $newId = $destroy ? $this->move() : $this->copyTo();

        if (null === $newId) {
            // the id was ended meanwhile, so there is nothing to take along
            $this->logger?->debug('The session id was ended before it could change; a fresh one replaces it.');
            $this->endedElsewhere = true;
            $this->freshId();

            return;
        }

        $this->id = $newId;
        $this->arrivedOn = null;
    }

    /**
     * Moves the session to a new id and answers it; null when the id was
     * ended meanwhile. A move too slow to finish is tried once more, to
     * another new id: another request undid it, so the session is back on
     * its id and the first new id is shut.
     *
     * @throws SlowIdChangeException when the second try was too slow as well
     */
    private function move(): ?string
    {
        $newId = self::generateId();

        try {
            return $this->store->rename($this->id, $newId) ? $newId : null;
        } catch (SlowIdChangeException) {
            $this->logger?->info('The session id could not be changed in time; it is changed once more, to another id.');
        }

        $newId = self::generateId();

        return $this->store->rename($this->id, $newId) ? $newId : null;
    }

    /**
     * Copies the session to a new id and answers it; null when the id was
     * ended meanwhile.
     */
    private function copyTo(): ?string
    {
        $newId = self::generateId();

        return $this->store->copy($this->id, $newId) ? $newId : null;
    }

    private function endedByAnother(): void
    {
        $this->state = self::ENDED;
        $this->endedElsewhere = true;
    }

    /**
     * Takes over what a call of the store found since: an id it found ended,
     * by a read or a lock say, is ended for this request from then on.
     */
    private function noteEndedByStore(): void
    {
        if (self::DOCUMENT === $this->state && $this->store->isKnownEnded($this->id)) {
            $this->endedByAnother();
        }
    }

    private function logDropped(string $operation): void
    {
        $this->logger?->debug('The session id is ended; the {operation} was dropped.', ['operation' => $operation]);
    }

    /**
     * Logs a write dropped because the request is read-only: the first one
     * as a warning, the others for debugging.
     */
    private function refuse(string $operation): void
    {
        if ($this->refusalLogged) {
            $this->logger?->debug('The session id could not be changed in this request; the {operation} was dropped.', ['operation' => $operation]);

            return;
        }

        $this->refusalLogged = true;
        $this->logger?->warning('The session id could not be changed, so what this request writes to the session from now on is not stored, but flash messages on the session it arrived with.', ['operation' => $operation]);
    }

    private function touchAtSave(): SessionStatus
    {
        $status = $this->store->touch($this->id);

        if ($status->isEnded()) {
            $this->endedByAnother();
        }

        return $status;
    }

    /**
     * Hands every bag its part: what was read for a bag that is not this
     * package's, all of them in one round trip.
     */
    private function loadBags(): void
    {
        $foreign = [];

        foreach ($this->bags as $bag) {
            $key = $bag->getStorageKey();

            if (!isset($this->claimed[$key])) {
                $foreign[] = $key;
            }
        }

        $values = self::DOCUMENT === $this->state && [] !== $foreign
            ? $this->store->getMany($this->id, array_map(static fn (string $key): array => [$key], $foreign))
            : [];

        $this->data = [];
        $this->loaded = [];

        foreach ($foreign as $index => $key) {
            $value = $values[$index] ?? null;
            $this->data[$key] = \is_array($value) ? $value : [];
            $this->loaded[$key] = self::fingerprint($this->data[$key]);
        }

        foreach ($this->bags as $bag) {
            $key = $bag->getStorageKey();
            $this->data[$key] ??= [];
            $bag->initialize($this->data[$key]);
        }
    }

    /**
     * Writes back the part of each bag that is not this package's when it
     * changed.
     */
    private function writeBack(): void
    {
        foreach ($this->loaded as $key => $loaded) {
            $part = $this->data[$key] ?? [];
            $serialized = self::fingerprint($part);

            if (null !== $serialized && $serialized === $loaded) {
                continue;
            }

            // dropped before the check, which could throw on the way out of a
            // request whose id change failed already
            if ($this->readOnly) {
                $this->refuse('write-back');

                continue;
            }

            // refused before the part counts as written and before an id is
            // asked for, which may issue one
            if ([] !== $part) {
                $this->store->validate([$key], $part);
            }

            $this->loaded[$key] = $serialized;

            if ([] === $part) {
                // removing never creates the document
                $id = $this->removeId('write-back');

                if (null !== $id && !$this->store->remove($id, [$key])) {
                    $this->dropped('write-back');
                }

                continue;
            }

            $id = $this->writeId('write-back');

            if (null !== $id && !$this->store->set($id, [$key], $part)) {
                $this->dropped('write-back');
            }
        }
    }

    /**
     * What a part is compared by to tell a change. Null for a part that
     * serialize() refuses, a closure in it say: that part counts as changed,
     * so the store's check names what it holds.
     *
     * @param array<mixed> $part
     */
    private static function fingerprint(array $part): ?string
    {
        try {
            return serialize($part);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A fresh, empty id in place of the current one.
     */
    private function freshId(): void
    {
        $this->issueId();

        // what a bag that is not this package's held belonged to the old id
        foreach ($this->loaded as $key => $_) {
            $this->data[$key] = [];
            $this->loaded[$key] = serialize([]);
        }

        $this->initializeMetadata(null);
    }

    private function issueId(): void
    {
        $this->id = self::generateId();
        $this->state = self::FRESH;
        $this->arrivedOn = null;
    }

    private function initializeMetadata(?SessionStatus $status): void
    {
        $now = time();
        $created = $status->created ?? $now;
        $metadata = [
            RealtimeMetadataBag::CREATED => $created,
            RealtimeMetadataBag::UPDATED => $status->lastUsed ?? $created,
        ];
        $this->metadataBag->initialize($metadata);
        $this->metadataInitialized = true;
    }

    /**
     * 32 characters of [0-9A-Za-z]; bytes from 248 up are skipped, so every
     * character is equally likely.
     */
    private static function generateId(): string
    {
        $id = '';

        while (\strlen($id) < self::ID_LENGTH) {
            foreach (unpack('C*', random_bytes(self::ID_LENGTH)) ?: [] as $byte) {
                if (\is_int($byte) && $byte < 248 && \strlen($id) < self::ID_LENGTH) {
                    $id .= self::ALPHABET[$byte % 62];
                }
            }
        }

        return $id;
    }
}
