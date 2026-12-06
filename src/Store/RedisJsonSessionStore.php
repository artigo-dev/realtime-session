<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Store;

use Artigo\Session\ConverterInterface;
use Psr\Log\LoggerInterface;

/**
 * SessionStoreInterface on Redis 8.10 or later: one RedisJSON document per
 * session, changed only by the server functions in Resources/functions.lua.
 * The function library refuses to load on an older server.
 *
 * For the prefix "p" and the id "sid", every key of a session shares the
 * hash tag {sid}, and so one hash slot of a Redis Cluster:
 *
 *     p:{sid}                         the document
 *     p:{sid}:ended                   the mark of an ended id, ENDED_SECONDS
 *     p:{sid}:lock:<path>             a value lock's token, while held
 *     p:{sid}:moving                  the document of an id change, until
 *                                     the new id has it or the change is
 *                                     undone
 *
 * <path> is the path as a JSON list, so two paths never share a lock. A
 * lock's Pub/Sub channel is CHANNEL_PREFIX, the prefix, a colon and the SHA-1
 * of its key, "artigo_session:released:p:<sha1>": channels reach every
 * database and every node, so they name no session, and the prefix lets an
 * ACL rule give each application the channels of its own sessions.
 *
 * A store remembers the ids whose document a call of it has found and the
 * ids it has found ended, until forget() or reset(). It never creates again
 * a document it has seen: a call that finds one gone takes the id as ended.
 *
 * An id change whose second step fails is undone from the copy kept aside:
 * the document goes back to the old id and its mark is lifted. When a try of
 * that step went unanswered, the new id is first shut with a mark of its own
 * (NEVER_ARRIVED), so the session never lives under both ids. A change that
 * could not be undone either leaves the copy, and a touch() of the old id
 * undoes it once the change is a lock's lifetime old; a touch before that
 * waits until then, or until the change ends. A change slower than that,
 * which such a touch undid before its second step, or whose second step
 * comes too late to be sent, ends as a failed one: the session is back on
 * the old id and rename() throws SlowIdChangeException. It answers false
 * only when the old id was ended meanwhile.
 *
 * The top-level key $metaKey holds {c: created, u: last touched}, in Unix
 * seconds of the server's clock. Scalars, lists and maps are stored as
 * JSON, and an object as a map of its fields with its class name under
 * "__class": one that implements StorableInterface, one a converter given
 * here handles, a date or an enum case. A stdClass, an ArrayObject and a
 * JsonSerializable object are stored as data, one way, and read back as
 * data; any other object, and a map with a key that is not UTF-8, is refused
 * before anything is sent. A string that is not UTF-8 and a float that JSON
 * cannot hold are stored as a leaf, a string that begins with LEAF_MARKER.
 * ValueCodec describes the forms; nothing is unserialized.
 *
 * The function library is named after its code: artigo_session_ and the
 * first 12 hex digits of the SHA-1 of Resources/functions.lua below its first
 * line, line ends as LF. The file names the library "{library}" wherever the
 * name appears, so the hash is taken before the name is known; each
 * "{library}" is replaced by the name when the library is loaded, and every
 * function is named after it: artigo_session_<hash>_<function>. Two code
 * versions therefore sit side by side on a server, each calling its own. The
 * store loads its library when a call finds it missing; loadLibrary() does
 * so on purpose, deleteOtherLibraries() removes every other one on the
 * server, other applications' too.
 *
 * The client must not carry a key prefix of its own (OPT_PREFIX): the keys
 * travel as raw command arguments, and the prefix belongs in $prefix.
 */
final class RedisJsonSessionStore implements SessionStoreInterface
{
    /**
     * How long the mark of an ended id lives: meanwhile every store refuses
     * the id's writes, and the mark names the id that replaced it. A store
     * that saw the id's document refuses them after that too.
     */
    public const ENDED_SECONDS = 300;

    /**
     * How many ids end() follows after its own, through the marks of the id
     * changes between them. Bounds the work where the marks form a long
     * chain or a loop.
     */
    public const SUCCESSOR_STEPS = 5;

    /**
     * The ids this store takes. No brace, so the hash tag stays the id; at
     * least 22 characters, so the mark of an id without a successor
     * (NO_SUCCESSOR) never reads as an id.
     */
    public const ID_PATTERN = '/^[0-9A-Za-z,-]{22,128}\z/';

    /**
     * The mark's value when no other id replaced the ended one.
     */
    public const NO_SUCCESSOR = '1';

    /**
     * The start of a leaf, a value JSON cannot hold. A NUL is no character a
     * text begins with, and a string that does is stored as a leaf all the
     * same.
     */
    public const LEAF_MARKER = "\0leaf:";

    /**
     * How deep a document nests at most: the segments of a path plus the
     * levels of the value written there, where a list or a map is one level
     * and each list or map inside it one more. RedisJSON's own limit: one
     * level more and it writes nothing.
     */
    public const MAX_DEPTH = 127;

    /**
     * The start of every lock's Pub/Sub channel; the store's prefix and a
     * colon follow it.
     */
    public const CHANNEL_PREFIX = 'artigo_session:released:';

    /**
     * The start of the function library's name.
     */
    public const LIBRARY_PREFIX = 'artigo_session_';

    private const FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;

    /**
     * What Resources/functions.lua names the library before it is loaded.
     */
    private const PLACEHOLDER = '{library}';

    /**
     * The variable the library reads to fail its load on a server older than
     * it runs on.
     */
    private const TOO_OLD = 'artigo_session_needs_redis_8_10_or_later';

    /**
     * How long an id change may take from its read of the old id to its
     * write of the new one. An end() that follows the move marks the new id
     * for ENDED_SECONDS; past that the write could bring an ended session
     * back, so the move is given up well before. The old document is kept
     * aside as long, since no later write could use it, and never longer
     * than the session lives.
     */
    private const ARRIVE_WITHIN_SECONDS = 240;

    /**
     * How many times a step of an id change is asked again when its answer
     * was lost on the way, a read that timed out say.
     */
    private const MOVE_RETRIES = 2;

    /**
     * The mark's value on the new id of an id change that was undone before
     * the document arrived there; like NO_SUCCESSOR, no id has this form.
     */
    private const NEVER_ARRIVED = '0';

    /**
     * What arrive() answers for a read too old to be written anywhere.
     */
    private const TOO_LATE = -2;

    /**
     * How often a touch looks again at an id change that may still be at
     * work.
     */
    private const MOVE_POLL_MS = 25;

    /**
     * @var array{name: string, code: string}|null
     */
    private static ?array $library = null;

    /**
     * The token of every lock this store took and has not given back, by
     * lock key, with the hrtime(true) at which it expires at the latest. A
     * lock whose lifetime ran out stays until it is given back, so a write
     * under it is refused rather than sent without it.
     *
     * @var array<string, array{string, int}>
     */
    private array $held = [];

    /**
     * Whether the last call got an answer: false when its connection failed
     * with no answer read, which the server may still have acted on.
     */
    private bool $answered = true;

    /**
     * The ids whose document a call of this store has found or created.
     *
     * @var array<string, true>
     */
    private array $seen = [];

    /**
     * The ids a call of this store has found ended, or ended itself.
     *
     * @var array<string, true>
     */
    private array $ended = [];

    private readonly ValueLock $locks;

    /**
     * The metadata key as a JSON string, and its JSONPath.
     */
    private readonly string $metaJson;

    private readonly string $metaPath;

    private readonly ValueCodec $codec;

    private readonly ?LoggerInterface $logger;

    /**
     * @param int                                            $lifetime          seconds a session lives after its last write or touch
     * @param int                                            $lockTtlMs         how long a value lock lives when its holder never gives it back
     * @param int                                            $lockWaitMs        how long lock() waits to take a lock before it throws, and a read or a
     *                                                                          write waits for another holder's lock before it goes ahead regardless;
     *                                                                          each counted from the start of the call
     * @param (\Closure(float): (\Redis|\RedisCluster))|null $subscriberFactory opens a new connection on every call, used for one wait for a
     *                                                                          lock's release on its channel and closed after it; given the
     *                                                                          seconds the wait has left, which its connect and reads should
     *                                                                          not outlast. Without one, or once one failed, waiters poll the lock
     * @param iterable<ConverterInterface>                   $converters        store and rebuild objects of classes that do not implement
     *                                                                          StorableInterface; for one class, the first given wins
     * @param (\Closure(): int)|null                         $clock             a monotonic clock in nanoseconds that times an id change;
     *                                                                          hrtime(true) without one
     */
    public function __construct(
        private readonly \Redis|\RedisCluster $redis,
        private readonly string $prefix = 'session',
        private readonly int $lifetime = 1440,
        private readonly string $metaKey = '_meta',
        private readonly int $lockTtlMs = 5_000,
        private readonly int $lockWaitMs = 10_000,
        ?\Closure $subscriberFactory = null,
        ?LoggerInterface $logger = null,
        iterable $converters = [],
        private readonly ?\Closure $clock = null,
    ) {
        if ('' === $prefix || strpbrk($prefix, '{}')) {
            throw new \InvalidArgumentException(\sprintf('The prefix must be a non-empty string without braces, "%s" given.', $prefix));
        }

        if ('' === $metaKey || !mb_check_encoding($metaKey, 'UTF-8')) {
            throw new \InvalidArgumentException('The metadata key must be a non-empty UTF-8 string.');
        }

        // RedisJSON drops spaces at the start of a key in a path
        if (str_starts_with($metaKey, ' ')) {
            throw new \InvalidArgumentException('The metadata key must not begin with a space.');
        }

        foreach (['lifetime' => $lifetime, 'lockTtlMs' => $lockTtlMs] as $name => $value) {
            if ($value < 1) {
                throw new \InvalidArgumentException(\sprintf('Argument "$%s" must be a positive number, %d given.', $name, $value));
            }
        }

        if ($lockWaitMs < 0) {
            throw new \InvalidArgumentException(\sprintf('Argument "$lockWaitMs" must not be negative, %d given.', $lockWaitMs));
        }

        $this->codec = new ValueCodec($converters);

        $clientPrefix = $redis->getOption(\Redis::OPT_PREFIX);

        if (\is_string($clientPrefix) && '' !== $clientPrefix) {
            throw new \InvalidArgumentException('The Redis client carries a key prefix (OPT_PREFIX); pass it as the store\'s $prefix instead.');
        }

        // as the document holds it, as every key is
        $this->metaJson = json_encode(ValueCodec::escape($metaKey), self::FLAGS);
        $this->metaPath = self::jsonPath([$metaKey]);
        $this->logger = $logger;
        $this->locks = new ValueLock($redis, $subscriberFactory, $logger);
    }

    /**
     * The name of the function library this code calls.
     */
    public static function libraryName(): string
    {
        return self::library()['name'];
    }

    /**
     * The name and the code to load of a library whose source, the text of
     * Resources/functions.lua, is $source.
     *
     * @internal
     *
     * @return array{name: string, code: string}
     */
    public static function compileLibrary(string $source): array
    {
        $source = str_replace("\r\n", "\n", $source);
        [$first, $body] = explode("\n", $source, 2) + [1 => ''];

        if ('#!lua name='.self::PLACEHOLDER !== $first) {
            throw new StoreException(\sprintf('The function library must begin with "#!lua name=%s".', self::PLACEHOLDER));
        }

        $name = self::LIBRARY_PREFIX.substr(sha1($body), 0, 12);

        return ['name' => $name, 'code' => '#!lua name='.$name."\n".str_replace(self::PLACEHOLDER, $name, $body)];
    }

    /**
     * Loads this code's function library, on every master of a cluster,
     * where it is not loaded yet. The store does so by itself on a call that
     * finds a function missing; this is for a deploy that loads it ahead, on
     * a connection that may run FUNCTION LOAD where the application's own
     * may not.
     *
     * @throws StoreException when it could not be loaded, a server older than
     *                        Redis 8.10 among the reasons
     */
    public function loadLibrary(): void
    {
        $library = self::library();

        foreach ($this->nodes() as $node) {
            $error = null;

            try {
                $this->redis->clearLastError();

                if (false === $this->onNode($node, 'FUNCTION', 'LOAD', $library['code'])) {
                    $error = $this->redis->getLastError() ?? 'no reply';
                }
            } catch (\RedisException|\RedisClusterException $e) {
                $error = $e->getMessage();
                ConnectionGuard::closeIfUnanswered($this->redis, $e);
            }

            // loaded by another process meanwhile
            if (null === $error || false !== stripos($error, 'already exists')) {
                continue;
            }

            if (str_contains($error, self::TOO_OLD)) {
                throw new StoreException(\sprintf('The function library "%s" needs Redis 8.10 or later; the server refused it: %s', $library['name'], $error));
            }

            throw new StoreException(\sprintf('The function library "%s" could not be loaded: %s', $library['name'], $error));
        }
    }

    /**
     * Deletes every function library of this package other than the one
     * this code calls, on every master of a cluster, and answers their names:
     * the earlier versions of this application, and the libraries of every
     * other application on the server, whatever version it runs. For once
     * every application on the server runs this version; a process whose
     * library is gone loads it again only if its Redis user may load
     * functions. Never called by the store itself.
     *
     * @return list<string>
     *
     * @throws StoreException when a library could not be listed or deleted
     */
    public function deleteOtherLibraries(): array
    {
        $current = self::libraryName();
        $deleted = [];

        foreach ($this->nodes() as $node) {
            $listed = $this->admin($node, 'FUNCTION', 'LIST', 'LIBRARYNAME', self::LIBRARY_PREFIX.'*');

            foreach (\is_array($listed) ? $listed : [] as $entry) {
                $name = self::field($entry, 'library_name');

                if (\is_string($name) && $name !== $current && 1 === preg_match('/^'.self::LIBRARY_PREFIX.'[0-9a-f]{12}\z/', $name)) {
                    $this->admin($node, 'FUNCTION', 'DELETE', $name);
                    $deleted[$name] = $name;
                }
            }
        }

        ksort($deleted);

        return array_values($deleted);
    }

    public function touch(#[\SensitiveParameter] string $id): SessionStatus
    {
        self::checkId($id);

        $reply = $this->touchReply($id);

        if ('moving' === $reply[0]) {
            $reply = $this->settleMove($id, $reply);
        }

        $status = match ($reply[0]) {
            'ended' => new SessionStatus(SessionState::Ended),
            'absent' => new SessionStatus(SessionState::Empty),
            'empty' => new SessionStatus(SessionState::Empty, self::time($reply[1] ?? null), self::time($reply[2] ?? null), true),
            'live' => new SessionStatus(SessionState::Live, self::time($reply[1] ?? null), self::time($reply[2] ?? null), true),
            default => throw self::unreadable('touch', $reply),
        };

        if ($status->isEnded()) {
            $this->ended[$id] = true;
        } elseif ($status->hasDocument) {
            $this->seen[$id] = true;
        }

        return $status;
    }

    public function isKnownEnded(#[\SensitiveParameter] string $id): bool
    {
        return isset($this->ended[$id]);
    }

    public function forget(#[\SensitiveParameter] string $id): void
    {
        unset($this->seen[$id], $this->ended[$id]);
    }

    public function reset(): void
    {
        try {
            $this->releaseAll();
        } finally {
            $this->seen = [];
            $this->ended = [];
        }
    }

    public function get(#[\SensitiveParameter] string $id, array $path, mixed $default = null): mixed
    {
        $path = $this->checkPath($path);

        return $this->decode($this->read($id, [$path], 'get')[0], $default);
    }

    public function has(#[\SensitiveParameter] string $id, array $path): bool
    {
        $path = $this->checkPath($path);

        return 1 === $this->read($id, [$path], 'type')[0];
    }

    public function getMany(#[\SensitiveParameter] string $id, array $paths): array
    {
        $paths = array_map(fn (array $path): array => $this->checkPath($path), $paths);

        if ([] === $paths) {
            self::checkId($id);

            return [];
        }

        return array_map(fn (mixed $raw): mixed => $this->decode($raw), $this->read($id, $paths, 'get'));
    }

    public function all(#[\SensitiveParameter] string $id): array
    {
        $raw = $this->read($id, [[]], 'get')[0];

        if (!\is_string($raw)) {
            return [];
        }

        $matches = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        $document = \is_array($matches) ? ($matches[0] ?? []) : [];

        if (!\is_array($document)) {
            return [];
        }

        unset($document[ValueCodec::escape($this->metaKey)]);

        return $this->codec->decodeDocument($document);
    }

    public function validate(array $path, mixed $value): void
    {
        $path = $this->checkPath($path);
        self::checkDepth(\count($path) + self::depth($this->codec->encode($value, $path)));
    }

    public function set(#[\SensitiveParameter] string $id, array $path, mixed $value): bool
    {
        $path = $this->checkPath($path);
        $value = $this->codec->encode($value, $path);
        self::checkDepth(\count($path) + self::depth($value));

        return null !== $this->write('set', $id, $path, [json_encode($value, self::FLAGS), ...self::levels($path)], true);
    }

    public function remove(#[\SensitiveParameter] string $id, array $path): bool
    {
        $path = $this->checkPath($path);

        // a lock on the path stays: replace() removes and writes under it
        return null !== $this->write('remove', $id, $path, [self::jsonPath($path)], false);
    }

    public function take(#[\SensitiveParameter] string $id, array $path): mixed
    {
        $path = $this->checkPath($path);

        return $this->decode($this->write('take', $id, $path, [self::jsonPath($path)], false));
    }

    public function increment(#[\SensitiveParameter] string $id, array $path, int|float $by = 1): int|float|null
    {
        $path = $this->checkPath($path);

        if (\is_float($by) && !is_finite($by)) {
            throw new \InvalidArgumentException('The amount must be a finite number.');
        }

        self::checkDepth(\count($path));

        $result = $this->write('increment', $id, $path, [json_encode($by, self::FLAGS), ...self::levels($path)], false);

        if (null === $result) {
            return null;
        }

        $number = \is_string($result) ? json_decode($result, true, 512, \JSON_THROW_ON_ERROR) : null;
        $number = \is_array($number) ? ($number[0] ?? null) : null;

        if (!\is_int($number) && !\is_float($number)) {
            throw self::unreadable('increment', $result);
        }

        return $number;
    }

    public function append(#[\SensitiveParameter] string $id, array $path, mixed $value, int $limit = 0): bool
    {
        $path = $this->checkPath($path);

        if ($limit < 0) {
            throw new \InvalidArgumentException(\sprintf('The limit must not be negative, %d given.', $limit));
        }

        $value = $this->codec->encode($value, $path);
        // the list is one level, the entry below it
        self::checkDepth(\count($path) + 1 + self::depth($value));

        return null !== $this->write('append', $id, $path, [json_encode($value, self::FLAGS), (string) $limit, ...self::levels($path)], false);
    }

    public function lock(#[\SensitiveParameter] string $id, array $path): void
    {
        $path = $this->checkPath($path, true);
        self::checkId($id);

        $key = $this->lockKey($id, $path);

        if (null !== $this->heldToken($key)) {
            return;
        }

        $deadline = hrtime(true) + $this->lockWaitMs * 1_000_000;
        $scope = $this->scope($id, $path);
        $above = $this->tokens(\array_slice($scope, 0, -1));
        $token = bin2hex(random_bytes(16));

        while (true) {
            // the lock expires no later than its lifetime after it was asked for
            $askedAt = hrtime(true);
            $reply = $this->callForList('lock', [$this->documentKey($id), $this->markKey($id), ...$scope], [(string) $this->lockTtlMs, $token, $this->seenFlag($id), ...$above]);

            if ('taken' === $reply[0]) {
                $this->held[$key] = [$token, $askedAt + $this->lockTtlMs * 1_000_000];

                return;
            }

            // every write to an ended id is dropped: there is nothing to guard
            if ('ended' === $reply[0]) {
                $this->ended[$id] = true;

                return;
            }

            $index = $reply[1] ?? null;

            if ('locked' !== $reply[0] || !\is_int($index) || !isset($scope[$index - 1])) {
                throw self::unreadable('lock', $reply);
            }

            // named by its path: the key carries the session id
            if (hrtime(true) >= $deadline) {
                throw new LockException(\sprintf('The lock on %s was not free within %d ms.', json_encode($path, self::FLAGS), $this->lockWaitMs));
            }

            $this->wait($scope[$index - 1], $deadline);
        }
    }

    public function release(#[\SensitiveParameter] string $id, array $path): void
    {
        $path = $this->checkPath($path, true);
        self::checkId($id);

        $this->giveBack($this->lockKey($id, $path));
    }

    public function releaseAll(): void
    {
        $failure = null;

        foreach (array_keys($this->held) as $key) {
            try {
                $this->giveBack($key);
            } catch (StoreException $e) {
                $failure ??= $e;
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    public function rename(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId): bool
    {
        $this->checkIds($id, $newId);

        // locks on the old id guard nothing once it is ended
        $this->giveBackAllOf($id);

        $readAt = $this->now();
        $keys = [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)];
        // the copy never outlives the session: a session that expired at the
        // new id meanwhile is never put back from it
        $aside = min(self::ARRIVE_WITHIN_SECONDS, $this->lifetime) * 1000;
        $arguments = [(string) (self::ENDED_SECONDS * 1000), $newId, $this->seenFlag($id), (string) $aside];
        // asked again, the step answers what its first try moved aside
        $reply = $this->retried(fn (): array => $this->callForList('leave', $keys, $arguments));

        // ended before, or by this move
        if ('ended' === $reply[0] || 'left' === $reply[0]) {
            $this->ended[$id] = true;
        }

        if ('ended' === $reply[0]) {
            return false;
        }

        if ('left' !== $reply[0]) {
            throw self::unreadable('leave', $reply);
        }

        if (!isset($reply[1])) {
            return true;
        }

        $unanswered = false;

        try {
            $stored = $this->arrive($newId, $reply[1], $readAt, $unanswered);
        } catch (StoreException $e) {
            return $this->putBack($id, $newId, $e, $unanswered);
        }

        if (1 === $stored || 0 === $stored) {
            // the new id has the document, or holds one of its own
            $this->dropMoving($id);

            return 1 === $stored;
        }

        return $this->settleOvertaken($id, $newId, -1 === $stored);
    }

    public function copy(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId): bool
    {
        $this->checkIds($id, $newId);

        $readAt = $this->now();
        $reply = $this->callForList('snapshot', [$this->documentKey($id), $this->markKey($id)], [$this->seenFlag($id)], true);

        if ('ended' === $reply[0]) {
            $this->ended[$id] = true;
        } elseif (isset($reply[1])) {
            $this->seen[$id] = true;
        }

        return match ($reply[0]) {
            'ended' => false,
            'read' => !isset($reply[1]) || 1 === $this->arrive($newId, $reply[1], $readAt),
            default => throw self::unreadable('snapshot', $reply),
        };
    }

    public function end(#[\SensitiveParameter] string $id): void
    {
        self::checkId($id);

        $successor = $this->endOne($id);

        // each step marks the next id and reads where it went in one call: an
        // id change of that id came first and is followed, or is refused
        for ($step = 0; $step < self::SUCCESSOR_STEPS && null !== $successor; ++$step) {
            $successor = $this->endOne($successor);
        }
    }

    /**
     * The client the store sends its commands through.
     *
     * @internal
     */
    public function client(): \Redis|\RedisCluster
    {
        return $this->redis;
    }

    /**
     * @internal
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * What the key of every session document begins with.
     *
     * @internal
     */
    public function documentKeyPrefix(): string
    {
        return $this->prefix.':{';
    }

    /**
     * The id a session's JSON key names, and whether the key is the copy an
     * id change keeps aside under its old id rather than the document; null
     * for any other key.
     *
     * @internal
     *
     * @return array{string, bool}|null
     */
    public function idOfKey(#[\SensitiveParameter] string $key): ?array
    {
        $start = $this->documentKeyPrefix();
        $moving = str_ends_with($key, '}:moving');

        if (!str_starts_with($key, $start) || (!$moving && !str_ends_with($key, '}'))) {
            return null;
        }

        $id = substr($key, \strlen($start), $moving ? -\strlen('}:moving') : -1);

        return 1 === preg_match(self::ID_PATTERN, $id) ? [$id, $moving] : null;
    }

    /**
     * The JSONPath that addresses the value at $path in a session document,
     * as this store's own reads and writes address it.
     *
     * @internal
     *
     * @param array<mixed> $path
     *
     * @throws \InvalidArgumentException for a path the store refuses
     */
    public function valuePath(array $path): string
    {
        return self::jsonPath($this->checkPath($path));
    }

    /**
     * The JSONPath of the session's creation time ("created") or of its
     * last write or touch ("last_used"), in Unix seconds of the server's clock.
     *
     * @internal
     */
    public function metadataPath(string $name): string
    {
        // the names functions.lua gives them
        $field = match ($name) {
            'created' => 'c',
            'last_used' => 'u',
            default => throw new \InvalidArgumentException(\sprintf('The metadata holds "created" and "last_used", "%s" given.', $name)),
        };

        return self::jsonPath([$this->metaKey, $field]);
    }

    /**
     * The PHP value of a value of a session document given as JSON, objects
     * rebuilt as a read rebuilds them.
     *
     * @internal
     *
     * @throws \JsonException for text that is no JSON
     */
    public function decodeValue(#[\SensitiveParameter] string $json): mixed
    {
        return $this->codec->decode(json_decode($json, true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * Ends one id and answers the id its mark names, null when none.
     */
    private function endOne(#[\SensitiveParameter] string $id): ?string
    {
        $this->giveBackAllOf($id);

        $mark = $this->call('end', [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)], [(string) (self::ENDED_SECONDS * 1000), self::NO_SUCCESSOR]);

        // the function always answers the mark's value: anything else means
        // the id may not be ended, and a logout must not pass for done then
        if (!\is_string($mark)) {
            throw self::unreadable('end', $mark);
        }

        $this->ended[$id] = true;

        // a key is built only from a value that is an id
        return $mark !== $id && 1 === preg_match(self::ID_PATTERN, $mark) ? $mark : null;
    }

    /**
     * The second step of an id change: 1 when the new id took the document,
     * 0 when it has one already, -1 when it is ended, TOO_LATE when the read
     * of the document is too old to be written anywhere, and nothing is
     * sent. $unanswered is set when a try went without an answer, which the
     * server may have run.
     */
    private function arrive(#[\SensitiveParameter] string $id, #[\SensitiveParameter] mixed $document, int $readAt, bool &$unanswered = false): int
    {
        if (!\is_string($document)) {
            throw self::unreadable('leave', $document);
        }

        if ($this->now() - $readAt > self::ARRIVE_WITHIN_SECONDS * 1_000_000_000) {
            return self::TOO_LATE;
        }

        $keys = [$this->documentKey($id), $this->markKey($id)];
        $lifetime = (string) ($this->lifetime * 1000);
        // asked again, the step takes a document there for its first try's
        $stored = $this->retried(fn (int $try): mixed => $this->call('arrive', $keys, [$lifetime, $document, $try > 0 ? '1' : '0']), $unanswered);

        if (1 === $stored) {
            $this->seen[$id] = true;
        } elseif (-1 === $stored) {
            $this->ended[$id] = true;
        } elseif (0 !== $stored) {
            throw self::unreadable('arrive', $stored);
        }

        return $stored;
    }

    /**
     * Undoes an id change whose second step failed: the session goes back to
     * the old id, unended, and the failure is thrown. When a try of that step
     * went unanswered, the new id is shut first, so that no late try stores
     * the document there too; one that found it stored there answers true.
     * False when the old id was ended meanwhile, which deleted the copy.
     *
     * When this fails as well, the copy stays aside, and a later touch() of
     * the old id undoes the change (see settleMove()).
     *
     * @throws StoreException the failure of the second step, once the session is back on the old id
     */
    private function putBack(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId, StoreException $failure, bool $unanswered): bool
    {
        try {
            $shut = $unanswered ? $this->shut($newId) : 'shut';

            if ('arrived' === $shut) {
                $this->seen[$newId] = true;
                $this->dropMoving($id);

                return true;
            }

            // an end() that followed the mark from the old id deleted the copy
            if ('shut' !== $shut) {
                return false;
            }

            $restored = $this->restore($id, $newId);
        } catch (StoreException) {
            throw new StoreException(\sprintf('The session id could not be changed, and the session is kept aside until a later request puts it back on its id: %s', $failure->getMessage()), 0, $failure);
        }

        if ('gone' === $restored) {
            return false;
        }

        unset($this->ended[$id]);

        throw new StoreException(\sprintf('The session id could not be changed; the session stays on its id: %s', $failure->getMessage()), 0, $failure);
    }

    /**
     * The end of an id change whose second step found the new id ended
     * ($refused), or came too late to be sent. False when the old id was
     * ended meanwhile: by an end() that followed its mark, which deleted the
     * copy and marked the new id, or after the change was undone. Otherwise
     * the change was undone, by a request that took it for failed once it
     * was older than a lock lives (see settleMove()), or is undone here: the
     * session is back on the old id, and that is thrown.
     *
     * @throws SlowIdChangeException once the session is back on the old id
     * @throws StoreException        when it could not be put back
     */
    private function settleOvertaken(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId, bool $refused): bool
    {
        try {
            // a request that undoes a change shuts its new id first; any
            // other mark there is an end()'s
            if ($refused && 'shut' !== $this->shut($newId)) {
                return false;
            }

            $restored = $this->restore($id, $newId);
        } catch (StoreException $e) {
            throw new StoreException(\sprintf('The session id could not be changed, and the session is kept aside until a later request puts it back on its id: %s', $e->getMessage()), 0, $e);
        }

        if ('gone' === $restored) {
            return false;
        }

        throw new SlowIdChangeException('The session id could not be changed in time, so the change was undone; the session stays on its id.');
    }

    /**
     * The touch of an id whose change has the document aside. While the
     * change may still be at work, for a lock's lifetime from its first step,
     * the touch waits for its end and answers what it left: an ended id once
     * it finished. After that the change failed: its new id is shut, and when
     * it never got the session, the session goes back to this id and is
     * touched there. When it did, the copy is deleted and the id is ended.
     *
     * @param non-empty-list<mixed> $reply
     *
     * @return non-empty-list<mixed>
     */
    private function settleMove(#[\SensitiveParameter] string $id, #[\SensitiveParameter] array $reply): array
    {
        $deadline = hrtime(true) + $this->lockTtlMs * 1_000_000;

        while (true) {
            $newId = $reply[1] ?? null;
            $markLeftMs = $reply[2] ?? null;

            if (!\is_int($markLeftMs)) {
                throw self::unreadable('touch', $reply);
            }

            if (!\is_string($newId) || $newId === $id || 1 !== preg_match(self::ID_PATTERN, $newId)) {
                return ['ended'];
            }

            // the mark was set for ENDED_SECONDS by the first step
            if (self::ENDED_SECONDS * 1000 - $markLeftMs >= $this->lockTtlMs || hrtime(true) >= $deadline) {
                break;
            }

            usleep(self::MOVE_POLL_MS * 1_000);
            $reply = $this->touchReply($id);

            // the change finished, or another request undid it
            if ('moving' !== $reply[0]) {
                return $reply;
            }
        }

        $shut = $this->shut($newId);

        // the session got to the new id, and lives there or was ended there
        // since: the copy was left behind and never comes back
        if ('shut' !== $shut) {
            $this->dropMoving($id);

            return ['ended'];
        }

        if ('gone' === $this->restore($id, $newId)) {
            return ['ended'];
        }

        $this->logger?->warning('An id change that did not finish was undone: the session is back on its id.');
        $reply = $this->touchReply($id);

        return 'moving' === $reply[0] ? ['ended'] : $reply;
    }

    /**
     * Shuts the new id of an id change that is undone: 'arrived' when it
     * has the document, 'shut' when it never will, 'ended' when another
     * mark was there.
     */
    private function shut(#[\SensitiveParameter] string $newId): string
    {
        $keys = [$this->documentKey($newId), $this->markKey($newId)];
        $arguments = [(string) (self::ENDED_SECONDS * 1000), self::NEVER_ARRIVED];
        // asked again, the step answers as it did the first time
        $shut = $this->retried(fn (): mixed => $this->call('shut', $keys, $arguments));

        if (!\in_array($shut, ['arrived', 'shut', 'ended'], true)) {
            throw self::unreadable('shut', $shut);
        }

        return $shut;
    }

    /**
     * Moves the copy an id change kept aside back to the old id, and lifts
     * its mark: 'restored', 'back' when an earlier try or another request
     * did, 'gone' when the copy is gone.
     */
    private function restore(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId): string
    {
        $keys = [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)];
        $arguments = [$newId, (string) ($this->lifetime * 1000)];
        $restored = $this->retried(fn (): mixed => $this->call('restore', $keys, $arguments));

        if (!\in_array($restored, ['restored', 'back', 'gone'], true)) {
            throw self::unreadable('restore', $restored);
        }

        if ('gone' !== $restored) {
            unset($this->ended[$id]);
        }

        return $restored;
    }

    /**
     * Runs a step of an id change, and runs it again when its answer was
     * lost: each step answers a second try as it did the first. $step is
     * given the number of the try, from 0. $unanswered is set when a try
     * went without an answer.
     *
     * @template T
     *
     * @param \Closure(int): T $step
     *
     * @return T
     */
    private function retried(#[\SensitiveParameter] \Closure $step, bool &$unanswered = false): mixed
    {
        for ($try = 0;; ++$try) {
            try {
                return $step($try);
            } catch (StoreException $e) {
                $unanswered = $unanswered || !$this->answered;

                // an error the server answered is answered alike again
                if ($this->answered || $try >= self::MOVE_RETRIES) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Deletes the copy an id change kept aside. A failure leaves the copy
     * to its own expiry: the move is over either way.
     */
    private function dropMoving(#[\SensitiveParameter] string $id): void
    {
        try {
            $this->call('moved', [$this->movingKey($id)], []);
        } catch (StoreException $e) {
            $this->logger?->debug('The copy an id change kept aside expires by itself: {message}', ['message' => $e->getMessage()]);
        }
    }

    /**
     * @return non-empty-list<mixed>
     */
    private function touchReply(#[\SensitiveParameter] string $id): array
    {
        return $this->callForList('touch', [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)], [(string) ($this->lifetime * 1000), $this->metaPath, $this->seenFlag($id)]);
    }

    /**
     * Reads the paths with the lock check in the same step. While another
     * holder has a lock on a path or above it, the read waits, up to the lock
     * wait from the start of the call; then it reads past the locks.
     *
     * @param list<list<string>> $paths
     *
     * @return list<mixed> the raw result per path: JSON for 'get', a count
     *                     for 'type'; null, or 0, for an ended or empty id
     */
    private function read(#[\SensitiveParameter] string $id, array $paths, string $mode): array
    {
        self::checkId($id);

        $deadline = $this->waitDeadline();
        $scope = [];

        foreach ($paths as $path) {
            foreach ($this->scope($id, $path) as $key) {
                $scope[$key] = $key;
            }
        }

        $reply = $this->waitForLocks($id, array_values($scope), array_map(self::jsonPath(...), $paths), $mode, $deadline);

        if ('ended' === $reply[0]) {
            $this->ended[$id] = true;
        }

        if ('ended' === $reply[0] || 'absent' === $reply[0]) {
            return array_fill(0, \count($paths), 'type' === $mode ? 0 : null);
        }

        $results = \array_slice($reply, 1);

        if ('ok' !== $reply[0] || \count($results) !== \count($paths)) {
            throw self::unreadable('read', $reply);
        }

        $this->seen[$id] = true;

        return $results;
    }

    /**
     * Calls the read function until no other holder's lock among $locks is
     * in the way, waiting for the lock that is, by its holder or one that
     * took it meanwhile; once $deadline has passed, calls it past the locks.
     *
     * @param list<string> $locks
     * @param list<string> $jsonPaths
     *
     * @return non-empty-list<mixed> the function's reply
     */
    private function waitForLocks(#[\SensitiveParameter] string $id, #[\SensitiveParameter] array $locks, array $jsonPaths, string $mode, int $deadline): array
    {
        while (true) {
            $reply = $this->callForList('read', [$this->documentKey($id), $this->markKey($id), ...$locks], [$mode, $this->seenFlag($id), ...$this->tokens($locks), ...$jsonPaths], true);

            if ('locked' !== $reply[0]) {
                return $reply;
            }

            $index = $reply[1] ?? null;

            if (!\is_int($index) || !isset($locks[$index - 1])) {
                throw self::unreadable('read', $reply);
            }

            $this->wait($locks[$index - 1], $deadline);

            // the wait is over: what is there is read, locked or not
            if (hrtime(true) >= $deadline) {
                $locks = [];
            }
        }
    }

    /**
     * Calls a write function. A write another holder's lock holds up waits
     * while the path is locked, by that holder or one that took the lock
     * meanwhile, up to the lock wait from the start of the call; then it is
     * sent regardless of other holders' locks. The session's end, and the
     * locks this store took, are checked all the same. Null when the write
     * was dropped because the id is ended, or its document, seen before, is
     * gone; else what the operation answered.
     *
     * @param list<string> $path
     * @param list<string> $arguments
     *
     * @throws PathConflictException when a value is in the way of the path
     * @throws LockException         when a lock of this store on the path or above it ran out before the write
     */
    private function write(string $function, #[\SensitiveParameter] string $id, array $path, #[\SensitiveParameter] array $arguments, bool $releasesOwn): mixed
    {
        self::checkId($id);

        $deadline = $this->waitDeadline();
        $scope = $this->scope($id, $path);
        $exact = $scope[\count($scope) - 1];
        $release = $releasesOwn && isset($this->held[$exact]);
        $keys = [$this->documentKey($id), $this->markKey($id), ...$scope];
        $tokens = $this->tokens($scope);
        $ttl = (string) ($this->lifetime * 1000);
        $seen = $this->seenFlag($id);
        $forced = false;

        while (true) {
            $reply = $this->callForList($function, $keys, [$forced ? '1' : '0', $release ? '1' : '0', $ttl, $this->metaJson, $seen, ...$tokens, ...$arguments]);

            // a forced write is never held up
            if ('locked' !== $reply[0] || $forced) {
                break;
            }

            $index = $reply[1] ?? null;

            if (!\is_int($index) || !isset($scope[$index - 1])) {
                throw self::unreadable($function, $reply);
            }

            $this->wait($scope[$index - 1], $deadline);
            $forced = hrtime(true) >= $deadline;
        }

        if ('ended' === $reply[0]) {
            $this->ended[$id] = true;
        } elseif ('ok' === $reply[0] && 'remove' !== $function && 'take' !== $function) {
            // set, increment and append leave a document; remove and take
            // answer the same without one
            $this->seen[$id] = true;
        }

        if ('conflict' === $reply[0]) {
            $level = $reply[1] ?? null;

            if (!\is_int($level) || $level < 1 || $level > \count($path)) {
                throw self::unreadable($function, $reply);
            }

            // answered before anything was written: the lock stays held
            throw new PathConflictException(\array_slice($path, 0, $level));
        }

        if ('overflow' === $reply[0]) {
            throw new StoreException(\sprintf('The number at %s is left as it was: the sum is out of range (%s).', json_encode($path, self::FLAGS), \is_string($reply[1] ?? null) ? $reply[1] : 'no reason given'));
        }

        if ('lost' === $reply[0]) {
            $index = $reply[1] ?? null;

            if (!\is_int($index) || !isset($scope[$index - 1])) {
                throw self::unreadable($function, $reply);
            }

            // not this store's any more: nothing to give back
            unset($this->held[$scope[$index - 1]]);

            throw new LockException(\sprintf('The lock on %s ran out before the write to %s; nothing was written.', self::lockName($scope[$index - 1]), json_encode($path, self::FLAGS)));
        }

        // the function gave the lock back, or it was no longer ours
        if ($release) {
            unset($this->held[$exact]);
        }

        return match ($reply[0]) {
            'ok' => $reply[1] ?? throw self::unreadable($function, $reply),
            'ended' => null,
            default => throw self::unreadable($function, $reply),
        };
    }

    private function giveBack(#[\SensitiveParameter] string $key): void
    {
        $token = $this->heldToken($key);
        unset($this->held[$key]);

        // an expired lock is not this store's to give back
        if (null === $token) {
            return;
        }

        $this->call('release', [$key], [$token]);
    }

    /**
     * Gives back every lock this store holds on the id.
     */
    private function giveBackAllOf(#[\SensitiveParameter] string $id): void
    {
        $start = $this->documentKey($id).':lock:';

        foreach (array_keys($this->held) as $key) {
            if (str_starts_with($key, $start)) {
                $this->giveBack($key);
            }
        }
    }

    /**
     * The token this store holds the lock by; null when it holds none, or
     * took one whose lifetime ran out.
     */
    private function heldToken(#[\SensitiveParameter] string $key): ?string
    {
        [$token, $expiresAt] = $this->held[$key] ?? [null, 0];

        return null !== $token && hrtime(true) < $expiresAt ? $token : null;
    }

    /**
     * Calls a function that answers a list, the first element naming the
     * outcome.
     *
     * @param non-empty-list<string> $keys
     * @param list<string>           $arguments
     *
     * @return non-empty-list<mixed>
     */
    private function callForList(string $function, #[\SensitiveParameter] array $keys, #[\SensitiveParameter] array $arguments, bool $readOnly = false): array
    {
        $reply = $this->call($function, $keys, $arguments, $readOnly);

        if (!\is_array($reply) || [] === $reply || !array_is_list($reply)) {
            throw self::unreadable($function, $reply);
        }

        return $reply;
    }

    /**
     * Calls a function of the library, loading the library when the server
     * does not know the function.
     *
     * @param non-empty-list<string> $keys
     * @param list<string>           $arguments
     */
    private function call(string $function, #[\SensitiveParameter] array $keys, #[\SensitiveParameter] array $arguments, bool $readOnly = false): mixed
    {
        $name = self::libraryName().'_'.$function;
        $loaded = false;

        while (true) {
            $error = null;
            $previous = null;
            $this->answered = true;

            try {
                $this->redis->clearLastError();
                $reply = $this->raw($keys[0], $readOnly ? 'FCALL_RO' : 'FCALL', $name, (string) \count($keys), ...$keys, ...$arguments);

                // no function of the library answers false or nil
                if (false === $reply) {
                    $error = $this->redis->getLastError() ?? 'no reply';
                }
            } catch (\RedisException|\RedisClusterException $e) {
                $error = $e->getMessage();
                // the client's own frame keeps the keys, and so the session
                // id, among its arguments: the chained copy has none of it
                $previous = new ($e::class)($error, $e->getCode());
                $this->answered = !ConnectionGuard::closeIfUnanswered($this->redis, $e);
            }

            if (null === $error) {
                return $reply;
            }

            if (!$loaded && false !== stripos($error, 'function not found')) {
                $this->loadLibrary();
                $loaded = true;

                continue;
            }

            // the function library loads without RedisJSON, and its first
            // JSON command fails
            if (str_contains($error, 'Unknown Redis command called from script')) {
                throw new StoreException(\sprintf('Redis did not run "%s": the server does not know a command it calls; the store needs Redis 8.10 or later with RedisJSON (%s).', $name, $error), 0, $previous);
            }

            throw new StoreException(\sprintf('Redis did not run "%s": %s', $name, $error), 0, $previous);
        }
    }

    /**
     * Runs an administrative command on one node.
     */
    private function admin(mixed $node, string $command, string ...$arguments): mixed
    {
        $error = null;
        $reply = null;

        try {
            $this->redis->clearLastError();
            $reply = $this->onNode($node, $command, ...$arguments);

            if (false === $reply) {
                $error = $this->redis->getLastError() ?? 'no reply';
            }
        } catch (\RedisException|\RedisClusterException $e) {
            $error = $e->getMessage();
            ConnectionGuard::closeIfUnanswered($this->redis, $e);
        }

        if (null !== $error) {
            throw new StoreException(\sprintf('Redis did not run "%s %s": %s', $command, implode(' ', $arguments), $error));
        }

        return $reply;
    }

    /**
     * The nodes a command for the whole server goes to: every master of a
     * cluster, as \RedisCluster names them, or the one server as null.
     *
     * @return list<mixed>
     */
    private function nodes(): array
    {
        if (!$this->redis instanceof \RedisCluster) {
            return [null];
        }

        return array_values(array_filter($this->redis->_masters(), static fn (mixed $master): bool => \is_array($master) || \is_string($master)));
    }

    private function onNode(mixed $node, string $command, string ...$arguments): mixed
    {
        if (!$this->redis instanceof \RedisCluster) {
            return $this->redis->rawCommand($command, ...$arguments);
        }

        if (!\is_array($node) && !\is_string($node)) {
            throw new \LogicException('A cluster node is named by an address.');
        }

        // a command without a key reaches only the node it is sent to
        return $this->redis->rawCommand($node, $command, ...$arguments);
    }

    /**
     * @return array{name: string, code: string}
     */
    private static function library(): array
    {
        if (null !== self::$library) {
            return self::$library;
        }

        $source = file_get_contents(__DIR__.'/Resources/functions.lua');

        if (false === $source) {
            throw new StoreException('The function library could not be read.');
        }

        return self::$library = self::compileLibrary($source);
    }

    /**
     * A value of a RESP2 map, a flat list of names and values.
     */
    private static function field(mixed $flat, string $name): mixed
    {
        if (!\is_array($flat)) {
            return null;
        }

        $flat = array_values($flat);

        for ($i = 0; $i + 1 < \count($flat); $i += 2) {
            if ($name === $flat[$i]) {
                return $flat[$i + 1];
            }
        }

        return null;
    }

    private function raw(#[\SensitiveParameter] string $key, string $command, #[\SensitiveParameter] string ...$arguments): mixed
    {
        if ($this->redis instanceof \RedisCluster) {
            return $this->redis->rawCommand($key, $command, ...$arguments);
        }

        return $this->redis->rawCommand($command, ...$arguments);
    }

    /**
     * When a read or a write that another holder's lock holds up stops
     * waiting, counted from now.
     */
    private function waitDeadline(): int
    {
        return hrtime(true) + $this->lockWaitMs * 1_000_000;
    }

    private function now(): int
    {
        return null === $this->clock ? hrtime(true) : ($this->clock)();
    }

    /**
     * The token of each lock this store took and has not given back, its
     * lifetime run out or not, '' for one it did not take: the functions
     * tell its own locks by them, and refuse a write under one it lost.
     *
     * @param list<string> $locks
     *
     * @return list<string>
     */
    private function tokens(#[\SensitiveParameter] array $locks): array
    {
        return array_map(fn (string $key): string => $this->held[$key][0] ?? '', $locks);
    }

    private function documentKey(#[\SensitiveParameter] string $id): string
    {
        return $this->prefix.':{'.$id.'}';
    }

    private function markKey(#[\SensitiveParameter] string $id): string
    {
        return $this->documentKey($id).':ended';
    }

    private function movingKey(#[\SensitiveParameter] string $id): string
    {
        return $this->documentKey($id).':moving';
    }

    /**
     * @param list<string> $path
     */
    private function lockKey(#[\SensitiveParameter] string $id, array $path): string
    {
        return $this->documentKey($id).':lock:'.json_encode($path, self::FLAGS);
    }

    /**
     * The functions build the same name with redis.sha1hex(), taking the
     * prefix from the key.
     */
    private function channel(#[\SensitiveParameter] string $lockKey): string
    {
        return self::CHANNEL_PREFIX.$this->prefix.':'.sha1($lockKey);
    }

    /**
     * Waits for another holder's lock to go, naming it in logs by its path.
     */
    private function wait(#[\SensitiveParameter] string $lockKey, int $deadline): void
    {
        $this->locks->wait($lockKey, $this->channel($lockKey), $deadline, self::lockName($lockKey));
    }

    /**
     * A lock as messages and log lines name it, by its path as JSON: the
     * key carries the session id.
     */
    private static function lockName(#[\SensitiveParameter] string $lockKey): string
    {
        $at = strpos($lockKey, '}:lock:');

        return false === $at ? '' : substr($lockKey, $at + \strlen('}:lock:'));
    }

    /**
     * '1' for an id whose document this store has seen: the functions then
     * take its absence for the session's end and create nothing.
     */
    private function seenFlag(#[\SensitiveParameter] string $id): string
    {
        return isset($this->seen[$id]) ? '1' : '0';
    }

    /**
     * The locks that guard a path: the whole session's first, then each
     * level down to the path's own.
     *
     * @param list<string> $path
     *
     * @return non-empty-list<string>
     */
    private function scope(#[\SensitiveParameter] string $id, array $path): array
    {
        $keys = [$this->lockKey($id, [])];
        $level = [];

        foreach ($path as $segment) {
            $level[] = $segment;
            $keys[] = $this->lockKey($id, $level);
        }

        return $keys;
    }

    /**
     * The JSONPath of every level of a path, the path's own last.
     *
     * @param list<string> $path
     *
     * @return list<string>
     */
    private static function levels(array $path): array
    {
        $paths = [];

        for ($length = 1, $count = \count($path); $length <= $count; ++$length) {
            $paths[] = self::jsonPath(\array_slice($path, 0, $length));
        }

        return $paths;
    }

    /**
     * Bracket notation takes any character in a key; RedisJSON reads only
     * a backslash and a double quote as escapes there, and refuses JSON's
     * other escapes such as \n, so those two are the only ones written. Each
     * segment is the key as the document holds it, "__class" escaped.
     *
     * @param list<string> $path
     */
    private static function jsonPath(array $path): string
    {
        $jsonPath = '$';

        foreach ($path as $segment) {
            $jsonPath .= '["'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) ValueCodec::escape($segment)).'"]';
        }

        return $jsonPath;
    }

    /**
     * The path as the store uses it: every segment a string, an integer one,
     * which is what PHP makes of a numeric map key, as its digits.
     *
     * @param array<mixed> $path
     *
     * @return list<string>
     */
    private function checkPath(array $path, bool $emptyAllowed = false): array
    {
        if (!array_is_list($path)) {
            throw new \InvalidArgumentException('A path must be a list of strings.');
        }

        if ([] === $path) {
            if (!$emptyAllowed) {
                throw new \InvalidArgumentException('The empty path is taken only by all() and the lock methods.');
            }

            return [];
        }

        $segments = [];

        foreach ($path as $segment) {
            if (\is_int($segment)) {
                $segment = (string) $segment;
            }

            // a JSON key is text
            if (!\is_string($segment) || !mb_check_encoding($segment, 'UTF-8')) {
                throw new \InvalidArgumentException('Every segment of a path must be a UTF-8 string.');
            }

            // RedisJSON drops spaces at the start of a key in a path, so " a"
            // would address "a"
            if (str_starts_with($segment, ' ')) {
                throw new \InvalidArgumentException(\sprintf('A segment of a path must not begin with a space, "%s" given.', $segment));
            }

            $segments[] = $segment;
        }

        if ($segments[0] === $this->metaKey) {
            throw new \InvalidArgumentException(\sprintf('The top-level key "%s" is reserved for the metadata.', $this->metaKey));
        }

        return $segments;
    }

    /**
     * How many levels an encoded value adds below its path: a list or a
     * map one, and one more for each inside it. Counts no further than past
     * MAX_DEPTH.
     */
    private static function depth(mixed $value): int
    {
        if (!\is_array($value)) {
            return 0;
        }

        $deepest = 0;

        foreach ($value as $entry) {
            $deepest = max($deepest, self::depth($entry));

            if ($deepest >= self::MAX_DEPTH) {
                break;
            }
        }

        return 1 + $deepest;
    }

    private static function checkDepth(int $levels): void
    {
        if ($levels > self::MAX_DEPTH) {
            throw new \InvalidArgumentException(\sprintf('The write would nest %s levels deep; a document holds %d.', $levels > self::MAX_DEPTH + 1 ? 'more than '.(self::MAX_DEPTH + 1) : (string) $levels, self::MAX_DEPTH));
        }
    }

    private static function checkId(#[\SensitiveParameter] string $id): void
    {
        // the value is not quoted: it may be a session id of another form
        if (1 !== preg_match(self::ID_PATTERN, $id)) {
            throw new \InvalidArgumentException('The session id is none this store takes: 22 to 128 characters of [0-9A-Za-z,-].');
        }
    }

    private function checkIds(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $newId): void
    {
        self::checkId($id);
        self::checkId($newId);

        if ($id === $newId) {
            throw new \InvalidArgumentException('The new id must differ from the old one.');
        }
    }

    /**
     * A JSON.GET reply for a "$" path to the value; $default where nothing
     * is stored there.
     */
    private function decode(mixed $raw, mixed $default = null): mixed
    {
        if (!\is_string($raw)) {
            return $default;
        }

        $matches = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);

        if (!\is_array($matches) || [] === $matches) {
            return $default;
        }

        return $this->codec->decode($matches[0]);
    }

    private static function time(mixed $value): ?int
    {
        // the functions answer times as text: see time_text()
        return \is_string($value) && 1 === preg_match('/^\d{1,18}\z/', $value) ? (int) $value : null;
    }

    private static function unreadable(string $function, #[\SensitiveParameter] mixed $reply): StoreException
    {
        return new StoreException(\sprintf('The reply of "%s" cannot be read: %s', self::libraryName().'_'.$function, get_debug_type($reply)));
    }
}
