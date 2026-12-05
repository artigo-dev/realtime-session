<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * The application on a Redis Cluster, through a \RedisCluster client the
 * bundle opens from the seeds of REDIS_CLUSTER_DSN. Skipped without them.
 */
#[Group('cluster')]
final class ClusterAppTest extends AppTestCase
{
    private \RedisCluster $cluster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = Connection::openCluster();
        self::setEnvironment('RS_APP_CLUSTER_DSN', 'redis://'.implode(',', Connection::clusterSeeds()).'?cluster=1');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (isset($this->cluster)) {
            Connection::sweep($this->cluster, $this->prefix.':*');
        }
    }

    public function testALoginAWriteAndALogoutOnACluster(): void
    {
        $browser = $this->browser('cluster');
        $browser->request('GET', '/login');
        $before = $this->sessionId($browser);
        self::assertNotNull($before);
        self::assertIsString($this->clusterAttributes($before)['_csrf/authenticate'] ?? null);

        $after = $this->login($browser);

        self::assertNotNull($after);
        self::assertNotSame($before, $after);
        self::assertNull($this->clusterDocument($before));
        self::assertSame($after, $this->cluster->get($this->markKey($before)));
        self::assertIsString($this->clusterAttributes($after)['_security_main'] ?? null);

        $browser->request('GET', '/session/write?name=seen&value=yes');
        $browser->request('GET', '/flash/add?message=saved');
        $browser->followRedirect();
        self::assertSame('["saved"]', $browser->getResponse()->getContent());
        $browser->request('GET', '/home');
        self::assertSame('user: alice', $browser->getResponse()->getContent());
        self::assertSame('yes', $this->clusterAttributes($after)['seen'] ?? null);

        // each session's keys sit on the slot of its id
        foreach ([$before, $after] as $id) {
            $slot = $this->slot('{'.$id.'}');
            $keys = $this->clusterKeys($id);
            self::assertNotSame([], $keys);

            foreach ($keys as $key) {
                self::assertSame($slot, $this->slot($key), $key);
            }
        }

        $browser->request('GET', '/logout');

        self::assertStringStartsWith(self::COOKIE.'=deleted;', self::sessionCookies($browser)[0] ?? '');
        self::assertNull($this->clusterDocument($after));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->cluster->get($this->markKey($after)));
        $browser->request('GET', '/home');
        self::assertSame('user: anonymous', $browser->getResponse()->getContent());
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function clusterDocument(string $id): ?array
    {
        $key = $this->documentKey($id);
        $raw = $this->cluster->rawCommand($key, 'JSON.GET', $key, '$');

        if (!\is_string($raw)) {
            return null;
        }

        $matches = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        $document = \is_array($matches) ? ($matches[0] ?? null) : null;

        return \is_array($document) ? $document : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function clusterAttributes(string $id): array
    {
        $attributes = $this->clusterDocument($id)['_sf2_attributes'] ?? [];

        return \is_array($attributes) ? $attributes : [];
    }

    /**
     * The keys of one session, found on whichever master holds them.
     *
     * @return list<string>
     */
    private function clusterKeys(string $id): array
    {
        $found = [];

        foreach ($this->cluster->_masters() as $master) {
            if (!\is_array($master) && !\is_string($master)) {
                continue;
            }

            $cursor = null;

            do {
                $keys = $this->cluster->scan($cursor, $master, $this->documentKey($id).'*', 500);

                foreach (\is_array($keys) ? $keys : [] as $key) {
                    if (\is_string($key)) {
                        $found[] = $key;
                    }
                }
            } while ($cursor > 0);
        }

        return $found;
    }

    private function slot(string $key): int
    {
        $slot = $this->cluster->rawCommand($key, 'CLUSTER', 'KEYSLOT', $key);
        self::assertIsInt($slot);

        return $slot;
    }
}
