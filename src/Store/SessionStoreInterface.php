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
 * Single operations on the values of a session, each read, written or
 * locked on its own: there is no session-wide lock and no write at the end
 * of a request.
 *
 * A path is a list of segments, one per level of the document. A segment is
 * a UTF-8 string that does not begin with a space; an integer segment, which
 * is what PHP makes of a numeric map key, is taken as its digits. A segment
 * that begins with a space is refused: RedisJSON drops those spaces in a
 * path, so " a" would address "a". A map whose keys begin with a space is
 * stored and read back whole all the same; only a path cannot reach into it.
 * The empty list means the whole document and is taken only by all() and by
 * the lock methods.
 *
 * A path goes through maps only: the entries of a list are not addressable.
 * A write creates each missing level of its path as a map, and takes an
 * empty list or an empty map there as a map too; a level that holds anything
 * else, a scalar, a null or a list with entries, is in the way, and the
 * write throws PathConflictException and changes nothing. A write that would
 * nest the document deeper than the store holds is refused before it is sent.
 *
 * Values are PHP values: scalars, lists and maps, and the objects the store
 * knows how to store as data and rebuild, those that implement
 * Artigo\Session\StorableInterface, those a converter handles, dates and enum
 * cases. A stdClass, an ArrayObject and a JsonSerializable object are stored
 * as data, one way: they read back as that data, never as the object. A
 * write of any other object is refused before it is sent, with
 * UnstorableValueException; so is an object whose data uses the key
 * "__class", which marks a stored object, and a map with a key that is not
 * UTF-8, which JSON cannot hold. An application's own key "__class"
 * is stored and read back as written. What cannot be rebuilt reads back as
 * the map it is stored as.
 *
 * An ended id (see end() and rename()) refuses every write for a while and
 * reads as an id without data; a write that was refused says so in its
 * answer.
 *
 * A store never brings back a document it has seen. Once a call of it has
 * found the document of an id, by touch(), a read, a write that stored a
 * value or a move of a session there, a later call that finds the document
 * gone takes the id as ended, whether the session expired or was ended and
 * the while of its mark ran out since: writes are dropped and say so, reads
 * answer nothing, touch() answers ended, rename() and copy() answer false.
 * An id this store has seen no document for gets one from its first write:
 * a new session's id, and an ended id, once its while is over, for a store
 * that never saw its document. isKnownEnded() tells what a store has found;
 * forget() and reset() make it forget.
 *
 * A lock on a path holds up the reads and writes of every other holder at
 * that path and below it; a holder's own locks never hold it up. Only the
 * locks on the path and above it are looked at: a write above a locked path
 * replaces what is locked below it, a lock above a locked path is taken
 * without waiting for it, and all() waits only for the lock on the whole
 * session. A read or a write held up by another holder's lock waits while
 * the path is locked, by that holder or one that took the lock meanwhile, up
 * to the store's lock wait counted from the start of the call; then a write
 * goes ahead regardless and a read answers what is there.
 *
 * A write on a path under a lock this store took, and has not given back,
 * is refused with LockException when the lock's lifetime ran out before the
 * write: another holder may have written since.
 */
interface SessionStoreInterface
{
    /**
     * Refreshes the lifetime of the session and its "last used" time, and
     * says what the id stands for. Creates nothing. Ended, too, for an id
     * whose document this store has seen and that is gone.
     *
     * Empty: there is no document, or every top-level key other than the
     * metadata key holds an empty object or an empty list. Live: at least
     * one of those keys holds anything else, a null included. Only the top
     * level counts, so a non-empty map of empty maps is live.
     *
     * An id whose change by rename() is between its steps, with the session
     * aside, is waited for while the change may still be at work, for as
     * long as a lock lives from its start: the id is ended once the change
     * finished. After that the change failed, and when the new id never got
     * the session, touch() puts it back on this id and answers for it there.
     */
    public function touch(#[\SensitiveParameter] string $id): SessionStatus;

    /**
     * The value at the path; $default when nothing is stored there, a stored
     * null being something. Waits for a lock another holder has on the path
     * or above it.
     *
     * @param list<string|int> $path
     */
    public function get(#[\SensitiveParameter] string $id, array $path, mixed $default = null): mixed;

    /**
     * Whether a value is stored at the path; a stored null counts.
     *
     * @param list<string|int> $path
     */
    public function has(#[\SensitiveParameter] string $id, array $path): bool;

    /**
     * The values at the paths, in the paths' order, in one round trip; null
     * where nothing is stored.
     *
     * @param list<list<string|int>> $paths
     *
     * @return list<mixed>
     */
    public function getMany(#[\SensitiveParameter] string $id, array $paths): array;

    /**
     * The whole document without its metadata.
     *
     * @return array<array-key, mixed>
     */
    public function all(#[\SensitiveParameter] string $id): array;

    /**
     * Checks that set() would take the value at the path, sending nothing:
     * for a write that must not begin, a new session id say, unless the value
     * can be stored.
     *
     * @param list<string|int> $path
     *
     * @throws UnstorableValueException  for an object the store cannot store
     * @throws \InvalidArgumentException for a path or a value the store refuses otherwise
     */
    public function validate(array $path, mixed $value): void;

    /**
     * Stores the value, replacing whatever is at the path, and creates the
     * document, the missing levels and the metadata, and gives back a lock
     * this store holds on exactly the path. False when the write was dropped
     * because the id is ended.
     *
     * @param list<string|int> $path
     *
     * @throws PathConflictException    when a level of the path holds a value in the way
     * @throws UnstorableValueException for an object the store cannot store; nothing is sent
     * @throws LockException            when a lock this store took on the path or above it ran out
     */
    public function set(#[\SensitiveParameter] string $id, array $path, mixed $value): bool;

    /**
     * Removes the value; never creates the document. A lock this store holds
     * on the path stays held, so a removal and the writes after it can be one
     * change under it. False when the write was dropped because the id is
     * ended.
     *
     * @param list<string|int> $path
     *
     * @throws LockException when a lock this store took on the path or above it ran out
     */
    public function remove(#[\SensitiveParameter] string $id, array $path): bool;

    /**
     * Reads and removes the value in one step. Null when nothing was stored
     * there, and when the write was dropped because the id is ended.
     *
     * @param list<string|int> $path
     *
     * @throws LockException when a lock this store took on the path or above it ran out
     */
    public function take(#[\SensitiveParameter] string $id, array $path): mixed;

    /**
     * Adds $by to the number at the path. Where nothing is stored, or an
     * empty list or an empty map, it starts from 0. The new number; null when
     * the write was dropped because the id is ended.
     *
     * @param list<string|int> $path
     *
     * @throws PathConflictException when the path holds another value, or a level above it is in the way
     * @throws StoreException        when the sum is out of range; the number stays as it was
     * @throws LockException         when a lock this store took on the path or above it ran out
     */
    public function increment(#[\SensitiveParameter] string $id, array $path, int|float $by = 1): int|float|null;

    /**
     * Adds the value to the end of the list at the path and keeps only the
     * newest $limit entries (0 keeps all). Where nothing is stored, or an
     * empty map, a list is created. False when the write was dropped because
     * the id is ended.
     *
     * @param list<string|int> $path
     *
     * @throws PathConflictException    when the path holds another value, or a level above it is in the way
     * @throws UnstorableValueException for an object the store cannot store; nothing is sent
     * @throws LockException            when a lock this store took on the path or above it ran out
     */
    public function append(#[\SensitiveParameter] string $id, array $path, mixed $value, int $limit = 0): bool;

    /**
     * Takes the lock on the path, waiting for another holder's lock on it or
     * above it to go; a lock below the path is not waited for. Returns at
     * once when this store already holds it. On an ended id it returns at
     * once and takes nothing: every write there is dropped anyway.
     *
     * @param list<string|int> $path
     *
     * @throws LockException when the lock could not be taken in time
     */
    public function lock(#[\SensitiveParameter] string $id, array $path): void;

    /**
     * Gives back a lock this store holds and wakes those waiting for it.
     *
     * @param list<string|int> $path
     */
    public function release(#[\SensitiveParameter] string $id, array $path): void;

    /**
     * Gives back every lock this store holds.
     */
    public function releaseAll(): void;

    /**
     * Moves the session to $newId and ends $id. False when nothing arrived
     * at $newId: when $id is ended, before or during the move, and when
     * $newId could not take the document, as it holds one or was ended
     * otherwise than by the undoing of this move (below). A step whose
     * answer is lost on the way is asked again, and answered from a copy
     * kept aside until the new id has the document.
     *
     * When the second step fails, the move is undone from that copy: the
     * session is back on $id, not ended, and the failure is thrown. The same
     * holds for a move that was too slow: one that another holder's touch()
     * of $id undid meanwhile, which shuts $newId, and one whose second step
     * came too late to be sent; that throws SlowIdChangeException, and a move
     * to another new id may be tried. When the undoing fails too, the copy
     * stays aside, and a later touch() of $id puts the session back.
     *
     * @throws SlowIdChangeException when the move was too slow and was undone; the session is back on $id
     * @throws StoreException        when the move failed; the session stays on $id, or is aside until a touch() of
     *                               $id puts it back
     */
    public function rename(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId): bool;

    /**
     * Copies the session to $newId; $id stays as it is. False when nothing
     * arrived at $newId: when $id is ended, and when $newId could not take
     * the document.
     */
    public function copy(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId): bool;

    /**
     * Ends the id: deletes its document and refuses writes to it for a
     * while. When the session had already moved on to another id by a
     * rename, that id is ended too, and the one after it, up to a fixed
     * number of steps; past them, and the ids a session was copied to, are
     * not reached.
     *
     * @throws StoreException when it cannot tell that the id was ended
     */
    public function end(#[\SensitiveParameter] string $id): void;

    /**
     * Whether a call of this store found the id ended, or ended it: its mark,
     * or the document of an id this store had seen gone. Asks nothing of the
     * server.
     */
    public function isKnownEnded(#[\SensitiveParameter] string $id): bool;

    /**
     * Forgets what this store learnt of the id: whether it saw its document
     * and whether it found it ended. For a holder that takes the id up anew,
     * from the cookie of another request say.
     */
    public function forget(#[\SensitiveParameter] string $id): void;

    /**
     * Gives back every lock this store holds and forgets what it learnt of
     * every id, for a store that serves another request next.
     */
    public function reset(): void;
}
