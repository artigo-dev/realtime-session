<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A response that used the session is made private, as Symfony's listener
 * does; one that did not is left as the controller made it. A route declared
 * stateless that uses the session fails in debug and is logged otherwise.
 */
final class CacheHeadersTest extends AppTestCase
{
    public function testAResponseThatUsedTheSessionIsPrivate(): void
    {
        $browser = $this->browser();
        $id = $this->startSession($browser);

        $browser->request('GET', '/session/read');

        self::assertSame('seen: "yes"', $browser->getResponse()->getContent());
        self::assertSame('max-age=0, must-revalidate, private', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertTrue($browser->getResponse()->headers->has('Expires'));
        self::assertSame([], self::sessionCookies($browser), 'the cookie holds the id already');
        self::assertSame('yes', $this->attributes($id)['seen'] ?? null);
    }

    public function testAResponseThatDidNotUseTheSessionIsLeftAsItIs(): void
    {
        $browser = $this->browser();
        $id = $this->startSession($browser);
        $before = $this->document($id);

        $browser->request('GET', '/public');

        self::assertSame('max-age=60, public', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($browser->getResponse()->headers->has('Expires'));
        self::assertSame([], $browser->getResponse()->headers->all('set-cookie'));
        self::assertSame($before, $this->document($id), 'the session was not read or touched');
    }

    /**
     * The firewall reads the token through the usage counter, as with
     * Symfony's session: only a page that uses the token is private.
     */
    public function testReadingTheTokenCountsOnlyWhenThePageUsesIt(): void
    {
        $browser = $this->browser();
        $id = $this->login($browser);
        self::assertNotNull($id);

        $browser->request('GET', '/eager/page');

        self::assertSame('eager', $browser->getResponse()->getContent());
        self::assertSame('max-age=60, public', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame([], self::sessionCookies($browser));

        $browser->request('GET', '/home');

        self::assertSame('user: alice', $browser->getResponse()->getContent());
        self::assertSame('max-age=0, must-revalidate, private', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertIsString($this->attributes($id)['_security_main'] ?? null);
    }

    public function testTheHeaderThatTurnsOffTheCacheHeadersIsHonouredAndRemoved(): void
    {
        $browser = $this->browser();
        $id = $this->startSession($browser);
        $before = $this->document($id);

        $browser->request('GET', '/session/no-auto-cache');

        self::assertSame('seen: "yes"', $browser->getResponse()->getContent());
        self::assertSame('max-age=60, public', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($browser->getResponse()->headers->has('Symfony-Session-NoAutoCacheControl'));
        $this->assertReadNotWritten($before, $id);
    }

    public function testAStatelessRouteThatUsesTheSessionFailsInDebug(): void
    {
        $browser = $this->browser();
        $id = $this->startSession($browser);
        $before = $this->document($id);

        $browser->request('GET', '/stateless');

        self::assertResponseStatusCodeSame(500);
        self::assertStringContainsString('Session was used while the request was declared stateless.', $this->logged($browser, 'critical'));
        $this->assertReadNotWritten($before, $id);
    }

    public function testAStatelessRouteThatUsesTheSessionIsLoggedWithoutDebug(): void
    {
        $browser = $this->browser('test', false);
        $id = $this->startSession($browser);

        $browser->request('GET', '/stateless');

        self::assertResponseIsSuccessful();
        self::assertSame('seen: "yes"', $browser->getResponse()->getContent());
        self::assertSame('max-age=0, must-revalidate, private', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('Session was used while the request was declared stateless.', $this->logged($browser, 'warning'));
        self::assertSame('yes', $this->attributes($id)['seen'] ?? null);
    }

    public function testAStatelessFirewallLeavesTheSessionAlone(): void
    {
        $browser = $this->browser();

        $browser->request('GET', '/api/whoami', server: ['PHP_AUTH_USER' => 'bob', 'PHP_AUTH_PW' => Kernel::USERS['bob']]);

        self::assertSame('api user: bob', $browser->getResponse()->getContent());
        self::assertSame([], $browser->getResponse()->headers->all('set-cookie'));
        self::assertSame([], $this->keys());
    }

    private function startSession(KernelBrowser $browser): string
    {
        $browser->request('GET', '/session/write?name=seen&value=yes');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);

        return $id;
    }

    /**
     * The document as it was, but for the time it was last used, which a
     * read refreshes in Unix seconds: the same second, or a later one when a
     * second turned between the two requests.
     *
     * @param array<array-key, mixed>|null $before
     */
    private function assertReadNotWritten(?array $before, string $id): void
    {
        $after = $this->document($id);
        self::assertIsArray($before);
        self::assertIsArray($after);
        $meta = $before['_meta'] ?? null;
        $metaAfter = $after['_meta'] ?? null;
        self::assertIsArray($meta);
        self::assertIsArray($metaAfter);
        $used = $meta['u'] ?? null;
        $usedAfter = $metaAfter['u'] ?? null;
        self::assertIsInt($used);
        self::assertIsInt($usedAfter);
        self::assertGreaterThanOrEqual($used, $usedAfter, 'last used');
        $metaAfter['u'] = $used;
        $after['_meta'] = $metaAfter;
        self::assertSame($before, $after, 'read, not written');
    }

    private function logged(KernelBrowser $browser, string $level): string
    {
        $logger = $browser->getContainer()->get('logger');
        self::assertInstanceOf(MemoryLogger::class, $logger);

        return implode("\n", $logger->messages($level));
    }
}
