<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;

/**
 * What makes the store run on a Redis Cluster, checked on one server: every
 * call names only keys of one session, which share its hash slot, and the
 * functions touch no key they were not given.
 */
final class KeySlotTest extends StoreTestCase
{
    public function testTheSlotIsComputedAsTheClusterComputesIt(): void
    {
        // the check value of CRC16/XMODEM, and the examples of CLUSTER KEYSLOT
        self::assertSame(0x31C3, KeySlot::crc16('123456789'));
        self::assertSame(11058, KeySlot::of('somekey'));
        self::assertSame(2515, KeySlot::of('foo{hash_tag}'));
        self::assertSame(2515, KeySlot::of('bar{hash_tag}'));

        self::assertSame('foo{}{bar}', KeySlot::hashed('foo{}{bar}'));
        self::assertSame('{bar', KeySlot::hashed('foo{{bar}}zap'));
        self::assertSame('bar', KeySlot::hashed('foo{bar}{zap}'));
    }

    public function testEveryCallNamesOnlyKeysOfOneSession(): void
    {
        $id = self::id();
        $newId = self::id();
        $copyId = self::id();
        $stranded = self::id();
        $target = self::id();
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy);
        // braces in a segment come after the tag and leave it alone
        $path = ['{x}', 'y}', '{'];

        $store->touch($id);
        $store->set($id, $path, 1);
        $store->get($id, $path);
        $store->has($id, $path);
        $store->getMany($id, [$path, ['other']]);
        $store->all($id);
        $store->increment($id, $path);
        $store->append($id, ['l'], 'x');
        $store->take($id, ['l']);
        $store->lock($id, $path);
        $store->set($id, $path, 2);
        $store->lock($id, []);
        $store->release($id, []);
        $store->lock($id, ['a']);
        $store->releaseAll();
        $store->remove($id, $path);
        $store->copy($id, $copyId);
        $store->rename($id, $newId);
        $store->end($id);
        $store->set($stranded, ['a'], 1);
        $this->strand($stranded, $target);
        $store->touch($stranded);

        $ids = [$id, $newId, $copyId, $stranded, $target];
        $called = [];

        foreach ($spy->functionCalls() as [$function, $keys]) {
            $called[$function] = true;
            $tags = array_values(array_unique(array_map(KeySlot::hashed(...), $keys)));

            self::assertCount(1, $tags, $function.' names keys of one session');
            self::assertContains($tags[0], $ids, $function);
        }

        $all = ['append', 'arrive', 'end', 'increment', 'leave', 'lock', 'moved', 'read', 'release', 'remove', 'restore', 'set', 'shut', 'snapshot', 'take', 'touch'];
        $called = array_keys($called);
        sort($called);
        self::assertSame(array_map(static fn (string $function): string => RedisJsonSessionStore::libraryName().'_'.$function, $all), $called, 'every function was looked at');

        foreach ($spy->commands as $command) {
            if (\in_array($command[0], ['SET', 'PTTL', 'EXISTS'], true)) {
                $key = $command[1] ?? null;
                self::assertIsString($key);
                self::assertContains(KeySlot::hashed($key), $ids, 'a lock is a key of its session');
            }
        }
    }

    public function testEveryKeyTheStoreWritesCarriesTheTagOfItsSession(): void
    {
        $id = self::id();
        $other = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->lock($id, ['{x}', 'y']);
        $store->set($other, ['b'], 2);
        $store->lock($other, []);
        $store->rename($other, $newId);
        $store->end(self::id());

        $cursor = null;
        $keys = [];

        do {
            $found = $this->redis->scan($cursor, $this->prefix.':*', 100);
            $keys = [...$keys, ...(\is_array($found) ? $found : [])];
        } while ($cursor > 0);

        self::assertNotEmpty($keys);

        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^'.preg_quote($this->prefix, '/').':\{[0-9a-f]{32}\}(?::ended|:moving|:lock:\[.*\])?$/', $key);
        }
    }

    /**
     * What the server saw each function run, held against the keys its call
     * gave it: the source check below cannot follow a key through a helper
     * it does not know.
     */
    public function testAtRunTimeEveryFunctionTouchesOnlyTheKeysItIsGiven(): void
    {
        $monitor = $this->monitor();
        $store = $this->store(lockTtlMs: 300);
        $id = self::id();
        $newId = self::id();
        $copyId = self::id();
        $last = self::id();
        $stranded = self::id();

        try {
            $store->touch($id);
            $store->set($id, ['a', 'b'], 1);
            $store->touch($id);
            $store->increment($id, ['n']);
            $store->append($id, ['l'], 'x', 1);
            $store->append($id, ['l'], 'y', 1);
            $store->take($id, ['l']);
            $store->remove($id, ['a', 'b']);
            $store->getMany($id, [['a'], ['n']]);
            $store->has($id, ['a']);
            $store->all($id);
            // another holder's lock: found, waited for, then written past
            $this->plantLock($id, ['a'], 150);
            $store->get($id, ['a']);
            $this->plantLock($id, ['a'], 150);
            $store->set($id, ['a', 'c'], 2);
            $store->lock($id, ['a', 'd']);
            $store->set($id, ['a', 'd'], 3);
            $store->lock($id, ['z']);
            $store->release($id, ['z']);
            $store->copy($id, $copyId);
            $store->rename($id, $newId);
            $store->set($id, ['late'], 1);
            $store->rename($newId, $last);
            $this->store()->end($id);
            $store->touch($id);
            $store->set($stranded, ['a'], 1);
            $this->strand($stranded, self::id());
            $store->touch($stranded);

            $sentinel = bin2hex(random_bytes(8));
            $this->redis->rawCommand('ECHO', $sentinel);
            $commands = $monitor->until($sentinel);
        } finally {
            $monitor->close();
        }

        $audit = Monitor::audit($commands, $this->redis);

        self::assertSame([], $audit['outside']);
        self::assertGreaterThan(50, $audit['checked'], 'the commands of the functions were seen');
        $called = array_keys($audit['calls']);
        sort($called);
        self::assertSame(array_map(static fn (string $function): string => RedisJsonSessionStore::libraryName().'_'.$function, ['append', 'arrive', 'end', 'increment', 'leave', 'lock', 'moved', 'read', 'release', 'remove', 'restore', 'set', 'shut', 'snapshot', 'take', 'touch']), $called, 'every function ran');
    }

    public function testTheFunctionsTouchOnlyTheKeysTheyAreGiven(): void
    {
        $code = file_get_contents(\dirname(__DIR__, 2).'/src/Store/Resources/functions.lua');
        self::assertIsString($code);

        preg_match_all("/redis\\.p?call\\('([A-Z.]+)'(?:,\\s*([^,)]+))?/", $code, $calls, \PREG_SET_ORDER);
        self::assertNotEmpty($calls);

        foreach ($calls as $call) {
            $command = $call[1];
            $first = trim($call[2] ?? '');

            match ($command) {
                'TIME' => self::assertSame('', $first),
                // a channel is no key: PUBLISH goes to every node of a cluster;
                // the capture stops at the parenthesis of channel(key)
                'PUBLISH' => self::assertSame('channel(key', $first),
                default => self::assertMatchesRegularExpression('/^(keys\[[^\]]+\]|key)$/', $first, $call[0]),
            };
        }

        // every helper that takes a key is one of these, and is given one of
        // KEYS or the key its own caller was given; channel() is the last check
        $checked = ['release_own', 'shape', 'blocked_level', 'json_set', 'ensure_document', 'ensure_parents', 'filled'];
        preg_match_all('/local function (\w+)\(key\b/', $code, $takers);
        self::assertSame([], array_values(array_diff($takers[1], [...$checked, 'channel'])), 'a helper that takes a key is checked below');

        preg_match_all('/(?<!function )\b('.implode('|', $checked).')\(([^,)]+)/', $code, $helpers, \PREG_SET_ORDER);
        self::assertNotEmpty($helpers);

        foreach ($helpers as $helper) {
            self::assertMatchesRegularExpression('/^(keys\[[^\]]+\]|key)$/', trim($helper[2]), $helper[0]);
        }

        // channel() cuts the prefix from the lock's key and hashes the key; it
        // builds no key of its own
        self::assertSame(1, preg_match('/local function channel\(key\)\s+local tag = string\.find\(key, \':\{\', 1, true\)\s+return CHANNEL \.\. string\.sub\(key, 1, tag - 1\) \.\. \':\' \.\. redis\.sha1hex\(key\)\s+end/', $code));
    }

    /**
     * The first step of an id change, with its mark aged past a lock's
     * lifetime: a change that stopped there, which a touch of the id undoes.
     */
    private function strand(string $id, string $newId): void
    {
        $reply = $this->fcall('leave', [$this->documentKey($id), $this->markKey($id), $this->documentKey($id).':moving'], [(string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), $newId, '0', '240000']);
        self::assertIsArray($reply);
        self::assertSame('left', $reply[0] ?? null);
        self::assertTrue($this->redis->pexpire($this->markKey($id), (RedisJsonSessionStore::ENDED_SECONDS - 60) * 1000));
    }
}
