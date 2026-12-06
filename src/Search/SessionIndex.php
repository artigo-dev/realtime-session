<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Search;

use Artigo\Session\Store\ConnectionGuard;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;

/**
 * Finds sessions by the values they hold, through a RediSearch index of the
 * store's session documents.
 *
 * A query is RediSearch's own, of dialect 2, with the fields by the names
 * they are configured under. Build every part that takes a value with tag(),
 * text() and range(): they escape the value, so a value from a request cannot
 * change the query.
 *
 *     $index->count('@user_id:'.SessionIndex::tag($userId));
 *
 * Only live sessions are hits. The index holds the session documents of one
 * prefix: a write is found at once, and a session leaves the index when it
 * is ended or expires. A session whose id is being changed is found under
 * its old id, from the copy the change keeps aside until the new id has the
 * session, and for a moment within the request that changes it under both;
 * SessionHit::$moving marks the copy. Ending either id ends the session.
 *
 * A search answers only from an index that has read every key of database 0:
 * it asks FT.INFO first, one more round trip, and while the index is being
 * built, by this search or another, it asks again every fifty milliseconds,
 * five seconds at most in all, and then throws an IndexNotReadyException, as
 * it does at once when the server stopped the build. An index of this name
 * made otherwise, over other keys or fields, fails the search with the
 * exception that names the command which makes it anew. A Redis user that
 * may not run FT.INFO is not asked, and its search during a build answers
 * part of the sessions. A search that finds the index missing, after a flush
 * of any database or a restart without persistence say, makes it when the
 * user may run FT.CREATE, an unrestricted user or one given +ft.create on a
 * server of this application alone, waits for its build, and searches then;
 * it makes the index twice at most, and drops none. A user that may not, as
 * the application's user on a server several applications share, where
 * FT.CREATE would let it delete their data, gets the exception that names
 * the command which makes it, by create(): create() builds the index at
 * deploy, before traffic, and again whenever the server has lost it, and
 * says how that went. FT.INFO does not show an index made TEMPORARY: one
 * someone else made so under this name deletes the sessions it covers when
 * it expires or is dropped, by create() remaking it or by drop(). The
 * index's name is the configured one, unique on the server, and a mark of
 * its fields, so other fields make another index, which the first search of
 * the new fields makes beside the one there is. The index of this very name
 * is this one's: a search refuses it when it was made otherwise, over other
 * keys say, create() makes it again and drop() drops it. Of the other names
 * the configured one and a mark make, those over this store's sessions are
 * of earlier fields, which dropOthers() drops; those over other keys, or
 * over keys the user may not read, are another application's, which this
 * one neither counts nor drops.
 *
 * Search results carry session ids: whoever reads them can take over those
 * sessions or end them. This is a tool for the application's operators,
 * behind its admin.
 *
 * RediSearch indexes database 0 only. On a cluster, every node answers for
 * the whole index.
 */
final class SessionIndex
{
    /**
     * The command that makes the index.
     */
    public const CREATE_COMMAND = 'realtime-session:index:create';

    /**
     * The shape of a field's name: a query writes it without quoting.
     */
    public const FIELD_NAME = '/^[A-Za-z][A-Za-z0-9_]{0,63}\z/';

    /**
     * What RediSearch's tokenizer splits a text at.
     */
    private const SEPARATORS = " \t,./(){}[]:;~!@#$%^&*-=+|'`\"<>?";

    /**
     * Every ASCII character a query reads as more than itself; a backslash
     * before one makes it a character of the value. The underscore is among
     * them: alone as a tag or a word it is a syntax error. Letters and digits
     * stay as they are, and so does every byte of a non-ASCII character,
     * which is no part of the query's syntax.
     */
    private const SPECIAL = '/[\x09-\x0d\x20-\x2f\x3a-\x40\x5b-\x60\x7b-\x7e]/';

    /**
     * Control characters a tag query cannot match, escaped or not.
     */
    private const UNMATCHABLE = '/[\x00-\x08\x0e-\x1f\x7f]/';

    private const DIALECT = '2';

    /**
     * How long a search waits for the server to build the index, in all,
     * however often it makes the index again.
     */
    private const BUILD_WAIT_MS = 5_000;

    /**
     * How often it asks the server how far the build has got.
     */
    private const BUILD_POLL_MS = 50;

    /**
     * How often one search makes the index at most: where it finds it
     * missing, and once more where it is taken away again meanwhile.
     */
    private const MAKINGS = 2;

    /**
     * The settings FT.INFO shows under index_definition for every index, as
     * FT.CREATE sets them without the option, beside the keys and filter.
     */
    private const DEFAULTS = ['default_score' => '1', 'indexes_all' => 'false'];

    /**
     * The option of FT.CREATE that sets each of the other settings.
     */
    private const OPTIONS = [
        'default_language' => 'LANGUAGE',
        'language_field' => 'LANGUAGE_FIELD',
        'default_score' => 'SCORE',
        'score_field' => 'SCORE_FIELD',
        'payload_field' => 'PAYLOAD_FIELD',
        'indexes_all' => 'INDEXALL',
    ];

    /**
     * The options of a field FT.INFO shows with a value after them.
     */
    private const VALUED = ['SEPARATOR', 'WEIGHT'];

    private \Redis|\RedisCluster $redis;

    private readonly string $base;

    private readonly string $name;

    /**
     * @var list<string>
     */
    private readonly array $definition;

    /**
     * @var array<string, array{path: string, type: string, sortable: bool}>
     */
    private readonly array $schema;

    private readonly string $attributesPath;

    private readonly string $createdPath;

    private readonly string $lastUsedPath;

    /**
     * @param array<string, IndexField> $fields        by the name a query calls them: a letter, then letters, digits and
     *                                                 underscores
     * @param string|null               $name          what the index's name begins with, unique on the server;
     *                                                 "<prefix>:index" without one
     * @param string                    $attributesKey where a session document holds the attributes, as
     *                                                 RealtimeAttributeBag keeps them
     *
     * @throws \InvalidArgumentException for fields, a name or a prefix the index cannot serve
     */
    public function __construct(
        private readonly RedisJsonSessionStore $store,
        array $fields,
        ?string $name = null,
        string $attributesKey = '_sf2_attributes',
    ) {
        if ([] === $fields) {
            throw new \InvalidArgumentException('The session index needs at least one field.');
        }

        self::checkPrefix($store->prefix());
        $name ??= $store->prefix().':index';
        self::checkName($name);

        $schema = [];
        $arguments = [];

        foreach ($fields as $alias => $field) {
            // PHP makes a key of digits an integer
            if (1 !== preg_match(self::FIELD_NAME, (string) $alias)) {
                throw new \InvalidArgumentException(\sprintf('The name of an index field must be a letter followed by up to 63 letters, digits or underscores, "%s" given.', $alias));
            }

            // addressed as the store's own reads and writes address it
            $path = null === $field->path
                ? $store->metadataPath($field->metadata ?? '')
                : $store->valuePath([$attributesKey, ...$field->path]);

            $schema[$alias] = ['path' => $path, 'type' => $field->type, 'sortable' => $field->sortable];

            // a tag matched as written; every word of a text as written, no
            // stemming, no stop words
            array_push($arguments, $path, 'AS', $alias, ...match ($field->type) {
                IndexField::TAG => ['TAG', 'CASESENSITIVE'],
                IndexField::TEXT => ['TEXT', 'NOSTEM'],
                default => ['NUMERIC'],
            });

            if ($field->sortable) {
                $arguments[] = 'SORTABLE';
            }
        }

        // the key prefix with the brace keeps out an application whose prefix
        // begins with this one's. It takes in the copy an id change keeps
        // aside, a hit under the old id; no filter on the key could leave it
        // out: RediSearch answers a RENAME to a key such a filter leaves out
        // by keeping the old key, which Redis 8.10 then keeps for good
        $this->definition = ['ON', 'JSON', 'PREFIX', '1', $store->documentKeyPrefix(), 'STOPWORDS', '0', 'SCHEMA', ...$arguments];
        $this->schema = $schema;
        $this->base = $name;
        $this->name = $name.':'.substr(sha1(implode("\0", $this->definition)), 0, 12);
        $this->attributesPath = $store->valuePath([$attributesKey]);
        $this->createdPath = $store->metadataPath(IndexField::CREATED);
        $this->lastUsedPath = $store->metadataPath(IndexField::LAST_USED);
        $this->redis = $store->client();
    }

    /**
     * Refuses a name the index's name cannot begin with.
     *
     * @internal
     *
     * @throws \InvalidArgumentException for an empty name, one that is not UTF-8, and one with a space or a control
     *                                   character
     */
    public static function checkName(string $name): void
    {
        if ('' === $name || !mb_check_encoding($name, 'UTF-8') || 1 === preg_match('/[\x00-\x20\x7f]/', $name)) {
            throw new \InvalidArgumentException('The name of the session index must be a UTF-8 string without spaces or control characters.');
        }
    }

    /**
     * Refuses a store prefix the index cannot serve: the server describes a
     * prefix with a line break or a NUL in another form, so the index would
     * never match its definition.
     *
     * @internal
     *
     * @throws \InvalidArgumentException for a prefix with a line feed, a carriage return or a NUL
     */
    public static function checkPrefix(string $prefix): void
    {
        if (false !== strpbrk($prefix, "\r\n\0")) {
            throw new \InvalidArgumentException('The session index cannot serve a store whose prefix holds a line feed, a carriage return or a NUL.');
        }
    }

    /**
     * The same index, read and made through another client.
     *
     * @internal
     */
    public function withClient(\Redis|\RedisCluster $redis): self
    {
        $index = clone $this;
        $index->redis = $redis;

        return $index;
    }

    /**
     * The name of the index these fields make.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * How many live sessions the query finds. An index that is missing is
     * made first, when the Redis user may, as the class's description says.
     * While the index is being built, it waits five seconds at most in all,
     * and then throws.
     *
     * @throws IndexNotReadyException    when the index is still being built after five seconds, or the server stopped
     *                                   its build
     * @throws StoreException            when the index is missing and the user or a full server may not make it, when
     *                                   it keeps going missing or was made otherwise, and when the server refused the
     *                                   query
     * @throws \InvalidArgumentException for an empty query
     */
    public function count(#[\SensitiveParameter] string $query): int
    {
        return $this->find($query, ['LIMIT', '0', '0'])[0];
    }

    /**
     * One page of the live sessions the query finds, each with its id, its
     * attributes as RealtimeSession::all() answers them, objects rebuilt, and
     * its times. Without $sortBy the order is the server's. An index that is
     * missing is made first, as count() makes it, and one being built is
     * waited for five seconds at most, then the call throws.
     *
     * @param int         $limit  the most hits on the page, at least 1
     * @param int         $offset the hits to skip before the page
     * @param string|null $sortBy a field's name
     *
     * @throws IndexNotReadyException    when the index is still being built after five seconds, or the server stopped
     *                                   its build
     * @throws StoreException            when the index is missing and the user or a full server may not make it, when
     *                                   it keeps going missing or was made otherwise, and when the server refused the
     *                                   query
     * @throws \InvalidArgumentException for an empty query, a page out of range and an unknown field to sort by
     */
    public function search(#[\SensitiveParameter] string $query, int $limit = 10, int $offset = 0, ?string $sortBy = null, bool $ascending = true): SearchResult
    {
        [$total, $found] = $this->find($query, ['RETURN', '3', $this->attributesPath, $this->createdPath, $this->lastUsedPath, ...$this->page($limit, $offset, $sortBy, $ascending)]);
        $hits = [];

        // each key followed by its values
        for ($i = 0, $count = \count($found); $i + 1 < $count; $i += 2) {
            $session = \is_string($found[$i]) ? $this->store->idOfKey($found[$i]) : null;

            if (null !== $session) {
                $hits[] = $this->hit($session[0], $session[1], $found[$i + 1]);
            }
        }

        return new SearchResult($total, $hits);
    }

    /**
     * The ids of one page of the live sessions the query finds, without
     * their values: see search(). The old id of a session whose id is being
     * changed is among them. As in search(), an entry the index still holds
     * for a key that is gone takes its place on the page and is left out, so
     * a page can hold fewer ids than $limit while later pages hold more. An
     * index that is missing is made first, as count() makes it, and one being
     * built is waited for five seconds at most, then the call throws.
     *
     * @return list<string>
     *
     * @throws IndexNotReadyException    when the index is still being built after five seconds, or the server stopped
     *                                   its build
     * @throws StoreException            when the index is missing and the user or a full server may not make it, when
     *                                   it keeps going missing or was made otherwise, and when the server refused the
     *                                   query
     * @throws \InvalidArgumentException for an empty query, a page out of range and an unknown field to sort by
     */
    public function ids(#[\SensitiveParameter] string $query, int $limit = 10, int $offset = 0, ?string $sortBy = null, bool $ascending = true): array
    {
        // one value is loaded rather than none: the server then leaves out an
        // entry whose key is gone, which Redis 8.10 keeps for good when a key
        // is renamed onto another it indexes. A session without that value
        // is answered all the same, with an empty list
        $found = $this->find($query, ['RETURN', '1', $this->createdPath, ...$this->page($limit, $offset, $sortBy, $ascending)])[1];
        $ids = [];

        // each key followed by its values
        for ($i = 0, $count = \count($found); $i + 1 < $count; $i += 2) {
            $session = \is_string($found[$i]) ? $this->store->idOfKey($found[$i]) : null;

            if (null !== $session) {
                $ids[] = $session[0];
            }
        }

        return $ids;
    }

    /**
     * Makes the index of these fields, unless it exists as they make it; an
     * index of this name made otherwise, over other keys say, or one the
     * server stopped building, is dropped first. The server then reads every
     * key of database 0 in the background, to find the sessions among them:
     * status() says when it is done.
     * Indexes of the same name made from other fields stay until
     * dropOthers().
     *
     * @return bool whether it made the index
     *
     * @throws StoreException on database other than 0, and when the server refused
     */
    public function create(): bool
    {
        if (\in_array($this->name, $this->listed(), true)) {
            $info = $this->info($this->name);

            // null when it was dropped since it was listed: made below
            if (null !== $info) {
                if ([] === $this->differences($info) && null === self::buildFailure($info)) {
                    return false;
                }

                $this->dropIndex($this->name);
            }
        }

        [, $failure, $error] = $this->send('FT.CREATE', $this->name, ...$this->definition);

        // another deploy made it in the meantime: the server's code opens
        // its reply, while a refusal quotes the user's name further on
        if (null !== $failure && str_starts_with($error, 'SEARCH_INDEX_EXISTS ')) {
            return false;
        }

        if (null !== $failure) {
            throw $failure;
        }

        return true;
    }

    /**
     * Drops the indexes of the same name made from other fields of this
     * store's sessions, without their documents: the sessions stay. FT.INFO
     * does not show an index made TEMPORARY, and one someone else made so
     * under such a name deletes every session it covers when it is dropped.
     *
     * @return list<string> the names dropped
     *
     * @throws StoreException on database other than 0, and when the server refused
     */
    public function dropOthers(): array
    {
        $dropped = [];

        foreach ($this->others($this->listed()) as $name) {
            if ($this->dropIndex($name)) {
                $dropped[] = $name;
            }
        }

        return $dropped;
    }

    /**
     * Drops the index, and those of the same name made from other fields of
     * this store's sessions, without their documents: the sessions stay, but
     * under an index someone else made TEMPORARY, as dropOthers() says.
     *
     * @return list<string> the names dropped
     *
     * @throws StoreException on database other than 0, and when the server refused
     */
    public function drop(): array
    {
        $listed = $this->listed();
        $names = $this->others($listed);
        $dropped = [];

        if (\in_array($this->name, $listed, true)) {
            array_unshift($names, $this->name);
        }

        foreach ($names as $name) {
            if ($this->dropIndex($name)) {
                $dropped[] = $name;
            }
        }

        return $dropped;
    }

    /**
     * What the server holds of the index.
     *
     * @throws StoreException on database other than 0, and when the server refused
     */
    public function status(): IndexStatus
    {
        $listed = $this->listed();
        $others = $this->others($listed);
        $info = \in_array($this->name, $listed, true) ? $this->info($this->name) : null;

        if (null === $info) {
            return new IndexStatus($this->name, false, others: $others);
        }

        $lastFailure = self::field(self::field($info, 'Index Errors'), 'last indexing error');
        $buildFailure = self::buildFailure($info);

        return new IndexStatus(
            $this->name,
            true,
            $this->differences($info),
            // a build the server stopped reads no further
            null === $buildFailure && 0 !== self::number(self::field($info, 'indexing')),
            (float) self::number(self::field($info, 'percent_indexed')),
            (int) self::number(self::field($info, 'num_docs')),
            (int) self::number(self::field($info, 'hash_indexing_failures')),
            // the words only: a session's key, and so its id, stays out
            \is_string($lastFailure) && 'N/A' !== $lastFailure ? preg_replace('/\{[^}]*\}/', '{…}', $lastFailure) : null,
            $others,
            $buildFailure,
        );
    }

    /**
     * A query part that matches a tag field holding one of the values,
     * exactly as written: "@user_id:".SessionIndex::tag($id).
     *
     * @throws \InvalidArgumentException without a value, and for a value that is empty, is not UTF-8 or holds a control
     *                                   character other than tab, line feed, vertical tab, form feed and carriage return,
     *                                   which no tag query matches
     */
    public static function tag(#[\SensitiveParameter] string ...$values): string
    {
        if ([] === $values) {
            throw new \InvalidArgumentException('A tag query needs at least one value.');
        }

        $escaped = [];

        foreach ($values as $value) {
            if ('' === $value || !mb_check_encoding($value, 'UTF-8')) {
                throw new \InvalidArgumentException('A tag value must be a non-empty UTF-8 string.');
            }

            if (1 === preg_match(self::UNMATCHABLE, $value)) {
                throw new \InvalidArgumentException('A tag value with a control character other than tab, line feed, vertical tab, form feed and carriage return cannot be matched.');
            }

            $escaped[] = self::escape($value);
        }

        return '{'.implode(' | ', $escaped).'}';
    }

    /**
     * A query part that matches a text field holding every word of the value,
     * in any order and case: "@name:".SessionIndex::text($words). It splits
     * the value into words as the server splits a stored text, and writes
     * their ASCII letters in lower case.
     *
     * @throws \InvalidArgumentException for a value that is not UTF-8 or holds no word
     */
    public static function text(#[\SensitiveParameter] string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException('A text value must be a UTF-8 string.');
        }

        // the server lowers the words of a stored text, but reads a word of
        // the query such as "1E5" or "INF" as a number, which matches none;
        // lowered, it is a word. strtolower() leaves other bytes, and the
        // server lowers non-ASCII letters itself
        $words = array_map(static fn (string $word): string => self::escape(strtolower($word)), self::words($value));

        if ([] === $words) {
            throw new \InvalidArgumentException('A text value must hold a word: it holds only spaces, punctuation or control characters.');
        }

        return '('.implode(' ', $words).')';
    }

    /**
     * A query part that matches a numeric field from $min to $max, both
     * included; null leaves that end open: "@last_used:".SessionIndex::range($since, null).
     *
     * @throws \InvalidArgumentException for INF or NAN
     */
    public static function range(int|float|null $min, int|float|null $max): string
    {
        return '['.(null === $min ? '-inf' : self::numberText($min)).' '.(null === $max ? '+inf' : self::numberText($max)).']';
    }

    /**
     * The total the server found, and what it answered for the page.
     *
     * @param list<string> $options
     *
     * @return array{int, list<mixed>}
     */
    private function find(#[\SensitiveParameter] string $query, array $options): array
    {
        if ('' === trim($query)) {
            throw new \InvalidArgumentException('A query must not be empty; "*" finds every session.');
        }

        $arguments = [$this->name, $query, ...$options, 'DIALECT', self::DIALECT];
        // one bound for the whole call, however often the index is made and
        // waited for again
        $deadline = hrtime(true) + self::BUILD_WAIT_MS * 1_000_000;
        $makings = 0;
        // a search answers only from an index that has read every key: one
        // being built finds part of the sessions, and nothing says so
        $checked = $this->awaitIndex($deadline, $makings, true);

        while (true) {
            [$reply, $failure, $error] = $this->send('FT.SEARCH', ...$arguments);

            if (null === $failure) {
                break;
            }

            if (!self::isMissing($error)) {
                throw $failure;
            }

            // taken away since it was found built, or a user that may not ask
            // about it: made again, waited for, and searched once more
            $this->make($makings, $failure);

            if ($checked) {
                $this->awaitIndex($deadline, $makings);
            }
        }

        if (!\is_array($reply) || !array_is_list($reply) || !\is_int($reply[0] ?? null)) {
            throw self::unreadable('FT.SEARCH', $reply);
        }

        return [$reply[0], \array_slice($reply, 1)];
    }

    /**
     * Makes the index a search found missing, by these fields' definition and
     * dropping nothing; one that another request made meanwhile counts as
     * made. Counts the search's makings: past the bound, an index that keeps
     * going missing fails the search.
     *
     * @param StoreException $missing the failure that found it missing: hidden from traces, as its own trace holds
     *                                the arguments of the search's callers
     *
     * @throws StoreException past the bound, when the user may not make it, and when the server did not
     */
    private function make(int &$makings, #[\SensitiveParameter] StoreException $missing): void
    {
        if (++$makings > self::MAKINGS) {
            throw new StoreException(\sprintf('The session index "%s" went missing again after the search had made it, by a flush say: try again later.', $this->name), 0, $missing);
        }

        [, $failure, $error] = $this->send('FT.CREATE', $this->name, ...$this->definition);

        // the server's code opens its reply, while a refusal quotes the
        // user's name further on
        if (null === $failure || str_starts_with($error, 'SEARCH_INDEX_EXISTS ')) {
            return;
        }

        $why = match (true) {
            self::isRefused($error) => \sprintf('this Redis user may not make it: run the command %s, or SessionIndex::create(), as the user that loads the function library', self::CREATE_COMMAND),
            // the command would fail the same way
            str_starts_with($error, 'OOM ') => \sprintf('Redis is out of memory, so it did not make it (%s): once the server has room, the next search makes it', $error),
            default => \sprintf('Redis did not make it: %s', $error),
        };

        throw new StoreException(\sprintf('The session index "%s" is missing, and %s.', $this->name, $why), 0, $failure->getPrevious());
    }

    /**
     * Waits until the server has read every key of database 0 there was when
     * the index was made, until the search's deadline, asking every fifty
     * milliseconds; makes the index where it is missing, within the search's
     * bound. A user that may not ask, for the command or for the index's
     * keys, is not asked again: when that is the search's first question, it
     * neither checks nor waits.
     *
     * @return bool whether it checked
     *
     * @throws IndexNotReadyException when the build is not done by the deadline, or the server stopped it
     * @throws StoreException         when the index was made otherwise, cannot be made or keeps going missing, and when
     *                                FT.INFO failed or its reply does not say how far the build got
     */
    private function awaitIndex(int $deadline, int &$makings, bool $first = false): bool
    {
        while (true) {
            [$info, $failure, $error] = $this->send('FT.INFO', $this->name);

            if ($first && null !== $failure && self::isRefused($error)) {
                return false;
            }

            $first = false;

            // never made, or taken away, by a flush say
            if (null !== $failure && self::isMissing($error)) {
                $this->make($makings, $failure);

                continue;
            }

            if (null !== $failure) {
                throw $failure;
            }

            if (!\is_array($info)) {
                throw self::unreadable('FT.INFO', $info);
            }

            $progress = $this->progress($info);

            if (null === $progress) {
                return true;
            }

            $left = $deadline - hrtime(true);

            if ($left <= 0) {
                throw new IndexNotReadyException($this->name, $progress[0], $progress[1]);
            }

            usleep(min(self::BUILD_POLL_MS * 1_000, intdiv($left, 1_000)));
        }
    }

    /**
     * How far the server got with the index FT.INFO describes while it reads
     * the keys, as the share it read and the sessions it found; null once it
     * has read them all.
     *
     * @param array<mixed> $info
     *
     * @return array{float, int}|null
     *
     * @throws IndexNotReadyException when the server stopped the build
     * @throws StoreException         when the index of this name was made otherwise, and when the reply does not say
     *                                how far the build got
     */
    private function progress(#[\SensitiveParameter] array $info): ?array
    {
        $differences = $this->differences($info);

        // an index of this name over other keys or fields answers for them,
        // and nothing would say so
        if ([] !== $differences) {
            throw new StoreException(\sprintf('The session index "%s" was made otherwise: %s. No search reads it until the command %s, or SessionIndex::create(), run as the user that loads the function library, makes it anew.', $this->name, implode('; ', $differences), self::CREATE_COMMAND));
        }

        // on a cluster, the number of shards still reading: only a whole 0
        // says the build is done, and any number above 0 that it goes on
        $indexing = self::field($info, 'indexing');
        $done = 0 === $indexing || '0' === $indexing;
        $reading = (\is_int($indexing) || (\is_string($indexing) && is_numeric($indexing))) && $indexing > 0;

        if (!$done && !$reading) {
            throw self::unreadable('FT.INFO', $info);
        }

        $stopped = self::buildFailure($info);
        $indexed = (float) self::number(self::field($info, 'percent_indexed'));
        $sessions = (int) self::number(self::field($info, 'num_docs'));

        // the server reads no further, out of memory say
        if (null !== $stopped) {
            throw new IndexNotReadyException($this->name, $indexed, $sessions, $stopped);
        }

        return $done ? null : [$indexed, $sessions];
    }

    /**
     * @return list<string>
     */
    private function page(int $limit, int $offset, ?string $sortBy, bool $ascending): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('A page holds at least one hit, %d given.', $limit));
        }

        if ($offset < 0) {
            throw new \InvalidArgumentException(\sprintf('The offset of a page must not be negative, %d given.', $offset));
        }

        $sort = [];

        if (null !== $sortBy) {
            if (!isset($this->schema[$sortBy])) {
                throw new \InvalidArgumentException(\sprintf('The session index has no field "%s" to sort by; it has "%s".', $sortBy, implode('", "', array_keys($this->schema))));
            }

            $sort = ['SORTBY', $sortBy, $ascending ? 'ASC' : 'DESC'];
        }

        return [...$sort, 'LIMIT', (string) $offset, (string) $limit];
    }

    private function hit(#[\SensitiveParameter] string $id, bool $moving, #[\SensitiveParameter] mixed $values): SessionHit
    {
        $attributes = [];
        $created = null;
        $lastUsed = null;

        if (\is_array($values)) {
            $values = array_values($values);

            for ($i = 0, $count = \count($values); $i + 1 < $count; $i += 2) {
                $json = $values[$i + 1];

                if (!\is_string($json)) {
                    continue;
                }

                if ($this->attributesPath === $values[$i]) {
                    $attributes = $this->attributes($json);
                } elseif ($this->createdPath === $values[$i]) {
                    $created = self::time($json);
                } elseif ($this->lastUsedPath === $values[$i]) {
                    $lastUsed = self::time($json);
                }
            }
        }

        return new SessionHit($id, $attributes, $created, $lastUsed, $moving);
    }

    /**
     * @return array<string|int, mixed>
     */
    private function attributes(#[\SensitiveParameter] string $json): array
    {
        try {
            $attributes = $this->store->decodeValue($json);
        } catch (\JsonException) {
            throw self::unreadable('FT.SEARCH', $json);
        }

        // as RealtimeAttributeBag::all() answers anything but a map
        return \is_array($attributes) ? $attributes : [];
    }

    /**
     * The names of the indexes there are that this one's name or those made
     * from other fields could have, whatever keys they index.
     *
     * @return list<string>
     */
    private function listed(): array
    {
        $reply = $this->command('FT._LIST');

        if (!\is_array($reply)) {
            throw self::unreadable('FT._LIST', $reply);
        }

        $pattern = '/^'.preg_quote($this->base, '/').':[0-9a-f]{12}\z/';

        return array_values(array_filter($reply, static fn (mixed $name): bool => \is_string($name) && 1 === preg_match($pattern, $name)));
    }

    /**
     * Those of the names listed, other than this index's own, that index the
     * JSON documents of this store's prefix and no other keys: the indexes
     * made from other fields. An index of the name over other keys is
     * another application's, and so is one whose keys the user may not read,
     * which the server does not show it. A user that may not run FT.INFO at
     * all is refused, not taken to see no index.
     *
     * @param list<string> $listed
     *
     * @return list<string>
     */
    private function others(array $listed): array
    {
        $others = [];

        foreach ($listed as $name) {
            if ($name === $this->name) {
                continue;
            }

            [$info, $failure, $error] = $this->send('FT.INFO', $name);

            // dropped since it was listed, or over keys this user may not read
            if (null !== $failure && (self::isMissing($error) || self::isUnreadable($error))) {
                continue;
            }

            if (null !== $failure) {
                throw $failure;
            }

            $definition = self::field($info, 'index_definition');

            if ('JSON' === self::field($definition, 'key_type') && [$this->store->documentKeyPrefix()] === self::field($definition, 'prefixes')) {
                $others[] = $name;
            }
        }

        return $others;
    }

    /**
     * What the server says of the index of that name; null when there is
     * none, as when another deploy dropped it after it was listed.
     *
     * @return array<mixed>|null
     */
    private function info(string $name): ?array
    {
        [$reply, $failure, $error] = $this->send('FT.INFO', $name);

        if (null !== $failure && self::isMissing($error)) {
            return null;
        }

        if (null !== $failure) {
            throw $failure;
        }

        if (!\is_array($reply)) {
            throw self::unreadable('FT.INFO', $reply);
        }

        return $reply;
    }

    /**
     * How the index FT.INFO describes differs from the one these fields make:
     * every setting and option FT.INFO shows is compared, and one this
     * package does not set, known or not, is a difference. Parsing only: a
     * search runs it on every reply.
     *
     * @param array<mixed> $info
     *
     * @return list<string>
     */
    private function differences(#[\SensitiveParameter] array $info): array
    {
        $differences = [];
        $definition = self::pairs(self::field($info, 'index_definition'));

        if ('JSON' !== ($definition['key_type'] ?? null)) {
            $differences[] = 'it indexes other keys than JSON documents';
        }

        if ([$this->store->documentKeyPrefix()] !== ($definition['prefixes'] ?? null)) {
            $differences[] = 'it indexes other keys than this prefix\'s sessions';
        }

        if (\array_key_exists('filter', $definition)) {
            $differences[] = 'it leaves out keys by a filter';
        }

        // the rest only as FT.CREATE shows its defaults, or not at all, as it
        // shows no LANGUAGE but one set otherwise
        foreach (array_diff_key($definition, ['key_type' => true, 'prefixes' => true, 'filter' => true]) as $setting => $value) {
            if ((self::DEFAULTS[$setting] ?? null) !== $value) {
                $differences[] = 'it has '.self::option(self::OPTIONS[$setting] ?? $setting);
            }
        }

        foreach ((array) self::field($info, 'index_options') as $option) {
            $differences[] = 'it has '.self::option($option);
        }

        if ([] !== self::field($info, 'stopwords_list')) {
            $differences[] = 'it leaves out stop words';
        }

        $live = [];

        foreach (\is_array($attributes = self::field($info, 'attributes')) ? $attributes : [] as $attribute) {
            $alias = self::field($attribute, 'attribute');

            if (\is_string($alias) && \is_array($attribute)) {
                $live[$alias] = $attribute;
            }
        }

        foreach ($this->schema as $alias => $field) {
            array_push($differences, ...(isset($live[$alias]) ? $this->fieldDifferences($alias, $live[$alias]) : [\sprintf('it has no field "%s"', $alias)]));
        }

        foreach (array_diff_key($live, $this->schema) as $alias => $attribute) {
            $differences[] = \sprintf('it has a field "%s" not configured', $alias);
        }

        return $differences;
    }

    /**
     * How a field FT.INFO describes differs from the configured one of that
     * name: its value, type and every option shown after the type.
     *
     * @param array<mixed> $attribute
     *
     * @return list<string>
     */
    private function fieldDifferences(string $alias, #[\SensitiveParameter] array $attribute): array
    {
        $differences = [];
        $field = $this->schema[$alias];
        $type = strtoupper($field['type']);
        // after the identifier, the name and the type, each with its value
        $options = self::fieldOptions(\array_slice(array_values($attribute), 6));
        $sortable = isset($options['SORTABLE']);

        if ($field['path'] !== self::field($attribute, 'identifier')) {
            $differences[] = \sprintf('its field "%s" reads another value', $alias);
        }

        if ($field['sortable'] !== $sortable) {
            $differences[] = \sprintf('its field "%s" is %s', $alias, $field['sortable'] ? 'not sortable' : 'sortable');
        }

        if ($type !== self::field($attribute, 'type')) {
            $differences[] = \sprintf('its field "%s" is no %s field', $alias, $field['type']);

            return $differences;
        }

        // the options FT.CREATE gives the field here, as FT.INFO shows them:
        // a JSON field sortable as stored, a tag split nowhere, a text of
        // weight 1
        $expected = match ($type) {
            'TAG' => ['SEPARATOR' => '', 'CASESENSITIVE' => true],
            'TEXT' => ['WEIGHT' => '1', 'NOSTEM' => true],
            default => [],
        } + ($field['sortable'] ? ['SORTABLE' => true, 'UNF' => true] : []);

        foreach (array_keys($expected + $options) as $name) {
            // sortable or not is said above, and UNF only goes with it
            if (($expected[$name] ?? null) === ($options[$name] ?? null) || 'SORTABLE' === $name || ('UNF' === $name && $field['sortable'] !== $sortable)) {
                continue;
            }

            $differences[] = \sprintf('its field "%s" ', $alias).match ($name) {
                'CASESENSITIVE' => 'matches regardless of case',
                'NOSTEM' => 'matches word stems',
                'SEPARATOR' => 'splits its values at a separator',
                'WEIGHT' => 'weighs its words otherwise',
                'NOINDEX' => 'is not searchable',
                default => (isset($options[$name]) ? 'has ' : 'lacks ').self::option($name),
            };
        }

        return $differences;
    }

    private function dropIndex(string $name): bool
    {
        // without DD: the sessions stay, but under an index made TEMPORARY
        [, $failure, $error] = $this->send('FT.DROPINDEX', $name);

        // another deploy dropped it in the meantime
        if (null !== $failure && self::isMissing($error)) {
            return false;
        }

        if (null !== $failure) {
            throw $failure;
        }

        return true;
    }

    /**
     * Sends a command of the search module and answers its reply as the
     * server wrote it: a status reply as its text, not as true.
     *
     * @throws StoreException when the server refused it or did not answer
     */
    private function command(string $command, #[\SensitiveParameter] string ...$arguments): mixed
    {
        [$reply, $failure] = $this->send($command, ...$arguments);

        if (null !== $failure) {
            throw $failure;
        }

        return $reply;
    }

    /**
     * Sends a command of the search module: its reply as command() answers
     * it, the failure to throw when the server refused it or did not answer,
     * and the server's or the client's words for that failure.
     *
     * @return array{mixed, StoreException|null, string}
     */
    private function send(string $command, #[\SensitiveParameter] string ...$arguments): array
    {
        $this->checkDatabase();

        $error = null;
        $previous = null;
        $reply = null;
        $literal = $this->redis->getOption(\Redis::OPT_REPLY_LITERAL);

        try {
            $this->redis->setOption(\Redis::OPT_REPLY_LITERAL, true);
            $this->redis->clearLastError();

            // a cluster routes the command by the index's name; each node
            // answers for the whole index
            $reply = $this->redis instanceof \RedisCluster
                ? $this->redis->rawCommand($this->name, $command, ...$arguments)
                : $this->redis->rawCommand($command, ...$arguments);

            if (false === $reply) {
                $error = $this->redis->getLastError() ?? 'no reply';
            }
        } catch (\RedisException|\RedisClusterException $e) {
            $error = $e->getMessage();
            // the client's own frame holds the arguments, the query among
            // them; the copy chained in its place is made here, in frames
            // whose arguments are hidden
            $previous = new ($e::class)($error, $e->getCode());
            // an answer that did not come in time could come later and be
            // read as the next command's
            ConnectionGuard::closeIfUnanswered($this->redis, $e);
        } finally {
            $this->redis->setOption(\Redis::OPT_REPLY_LITERAL, $literal);
        }

        if (null === $error) {
            return [$reply, null, ''];
        }

        return [null, new StoreException(\sprintf('Redis did not run "%s" on the session index "%s": %s', $command, $this->name, $error), 0, $previous), $error];
    }

    private function checkDatabase(): void
    {
        if (!$this->redis instanceof \Redis) {
            return;
        }

        $database = $this->redis->getDbNum();

        // a search from another database would read database 0's sessions
        if ($database > 0) {
            throw new StoreException(\sprintf('The session index works on database 0 only, as RediSearch indexes no other; the store uses database %d.', $database));
        }
    }

    /**
     * Whether the server answered that there is no index of the name, as
     * Redis 8.10 and 8.12 answer it, on a cluster too: its code opens the
     * reply, while a refusal quotes the user's name, which may hold it.
     */
    private static function isMissing(string $error): bool
    {
        return str_starts_with($error, 'SEARCH_INDEX_NOT_FOUND ');
    }

    /**
     * Whether the server refused the command to the user, for the command
     * itself or for the keys it reaches: its code opens the reply.
     */
    private static function isRefused(string $error): bool
    {
        return str_starts_with($error, 'NOPERM ');
    }

    /**
     * Whether the server refused to show an index over keys the user may not
     * read. A command the user may not run at all is refused otherwise: "has
     * no permissions to run the 'FT.INFO' command".
     */
    private static function isUnreadable(string $error): bool
    {
        return str_starts_with($error, 'NOPERM ') && str_contains($error, 'permissions to query the index');
    }

    /**
     * The server's words for why it stopped reading the keys there were
     * before it had read them all; null when it did not stop.
     *
     * @param array<mixed> $info
     */
    private static function buildFailure(#[\SensitiveParameter] array $info): ?string
    {
        $status = self::field(self::field($info, 'Index Errors'), 'background indexing status');

        return \is_string($status) && 'OK' !== $status ? $status : null;
    }

    /**
     * The words of a text as the server splits a stored one: a backslash
     * makes the character after it part of a word, and control characters
     * are dropped.
     *
     * @return list<string>
     */
    private static function words(string $value): array
    {
        $words = [];
        $word = '';

        for ($i = 0, $length = \strlen($value); $i < $length; ++$i) {
            $character = $value[$i];

            if ('\\' === $character) {
                $character = $value[++$i] ?? '';
            } elseif (str_contains(self::SEPARATORS, $character)) {
                if ('' !== $word) {
                    $words[] = $word;
                }

                $word = '';

                continue;
            }

            if ('' !== $character && \ord($character) >= 0x20 && 0x7F !== \ord($character)) {
                $word .= $character;
            }
        }

        if ('' !== $word) {
            $words[] = $word;
        }

        return $words;
    }

    private static function escape(string $value): string
    {
        return (string) preg_replace(self::SPECIAL, '\\\\$0', $value);
    }

    /**
     * The shortest text that reads back as the same number.
     */
    private static function numberText(int|float $number): string
    {
        if (\is_int($number)) {
            return (string) $number;
        }

        if (!is_finite($number)) {
            throw new \InvalidArgumentException('A range takes finite numbers; null leaves an end open.');
        }

        for ($precision = 15; $precision < 17; ++$precision) {
            $text = \sprintf('%.'.$precision.'g', $number);

            if ((float) $text === $number) {
                return $text;
            }
        }

        return \sprintf('%.17g', $number);
    }

    private static function time(string $json): ?int
    {
        return 1 === preg_match('/^\d{1,18}\z/', $json) ? (int) $json : null;
    }

    private static function number(#[\SensitiveParameter] mixed $value): int|float
    {
        return \is_int($value) || \is_float($value) ? $value : (\is_string($value) && is_numeric($value) ? +$value : 0);
    }

    /**
     * A RESP2 map, a flat list of names and values, by name; '' names what
     * is no name.
     *
     * @return array<string, mixed>
     */
    private static function pairs(#[\SensitiveParameter] mixed $flat): array
    {
        $pairs = [];
        $flat = \is_array($flat) ? array_values($flat) : [];

        for ($i = 0; $i + 1 < \count($flat); $i += 2) {
            $pairs[\is_string($flat[$i]) ? $flat[$i] : ''] = $flat[$i + 1];
        }

        return $pairs;
    }

    /**
     * The options FT.INFO lists after a field's type, by name: the value of
     * one that takes a value, true for a flag; '' names what is no name.
     *
     * @param list<mixed> $tokens
     *
     * @return array<string, mixed>
     */
    private static function fieldOptions(#[\SensitiveParameter] array $tokens): array
    {
        $options = [];

        for ($i = 0, $count = \count($tokens); $i < $count; ++$i) {
            $name = \is_string($tokens[$i]) ? strtoupper($tokens[$i]) : '';
            $options[$name] = \in_array($name, self::VALUED, true) ? ($tokens[++$i] ?? null) : true;
        }

        return $options;
    }

    /**
     * An option FT.INFO names, for a message: by its name when it reads as
     * one, never by a value someone else wrote into the index.
     */
    private static function option(#[\SensitiveParameter] mixed $name): string
    {
        return \is_string($name) && 1 === preg_match('/^[A-Za-z_]{1,32}\z/', $name) ? 'the option '.strtoupper($name) : 'an option this package does not set';
    }

    /**
     * A value of a RESP2 map, a flat list of names and values.
     */
    private static function field(#[\SensitiveParameter] mixed $flat, string $name): mixed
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

    private static function unreadable(string $command, #[\SensitiveParameter] mixed $reply): StoreException
    {
        return new StoreException(\sprintf('The reply of "%s" cannot be read: %s', $command, get_debug_type($reply)));
    }
}
