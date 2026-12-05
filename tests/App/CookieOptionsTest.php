<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Tests\EventListener\Clock;
use Artigo\Session\Tests\HttpFoundationClock;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The cookie and the session's lifetime follow framework.session; the
 * classes a stored object may come back as follow realtime_session.
 */
final class CookieOptionsTest extends AppTestCase
{
    protected function tearDown(): void
    {
        Clock::$now = HttpFoundationClock::$now = null;

        parent::tearDown();
    }

    public function testTheCookieFollowsFrameworkSession(): void
    {
        $browser = $this->client('custom');
        // the second the listener sets the expiry by and HttpFoundation counts
        // Max-Age from, far from the wall clock, so a line that took the time
        // from elsewhere does not match
        Clock::$now = HttpFoundationClock::$now = 2_000_000_000;

        $browser->request('GET', '/session/write?name=seen&value=yes');

        $cookies = self::sessionCookies($browser, 'CUSTOMSESS');
        self::assertCount(1, $cookies);
        $id = self::capture('/^CUSTOMSESS=([0-9A-Za-z]{32}); expires=Wed, 18 May 2033 04:33:20 GMT; Max-Age=3600; path=\/; domain=localhost; secure$/', $cookies[0]);
        $ttl = $this->redis->ttl($this->documentKey($id));
        self::assertIsInt($ttl);
        self::assertGreaterThan(600, $ttl, 'framework.session.gc_maxlifetime');
        self::assertLessThanOrEqual(900, $ttl);
    }

    public function testASecureCookieFollowsTheSchemeByDefault(): void
    {
        $browser = $this->client();

        $browser->request('GET', 'http://localhost/session/write?name=seen&value=yes');
        $plain = self::sessionCookies($browser);
        $browser->getCookieJar()->clear();
        $browser->request('GET', 'https://localhost/session/write?name=seen&value=yes');
        $secure = self::sessionCookies($browser);

        self::assertCount(1, $plain);
        self::assertStringEndsWith('; path=/; httponly; samesite=lax', $plain[0]);
        self::assertCount(1, $secure);
        self::assertStringEndsWith('; path=/; secure; httponly; samesite=lax', $secure[0]);

        foreach ([$plain[0], $secure[0]] as $line) {
            self::assertSame('yes', $this->attributes(self::capture('/^RTSESSID=([0-9A-Za-z]{32});/', $line))['seen'] ?? null);
        }
    }

    public function testSameSiteNoneIsSent(): void
    {
        $browser = $this->client('test', ['framework' => ['session' => ['cookie_samesite' => 'none', 'cookie_secure' => true]]]);

        $browser->request('GET', '/session/write?name=seen&value=yes');

        $cookies = self::sessionCookies($browser);
        self::assertCount(1, $cookies);
        self::assertStringEndsWith('; path=/; secure; httponly; samesite=none', $cookies[0]);
        self::assertSame('yes', $this->attributes(self::capture('/^RTSESSID=([0-9A-Za-z]{32});/', $cookies[0]))['seen'] ?? null);
    }

    public function testTheErrorOfAFailedLoginComesBackUnderOtherOptions(): void
    {
        $browser = $this->client('custom');
        $browser->request('GET', '/login');

        $browser->request('POST', '/login', ['_username' => 'alice', '_password' => 'wrong', '_csrf_token' => self::formToken((string) $browser->getResponse()->getContent())]);
        $browser->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString("\nerror: Invalid credentials.\n", (string) $browser->getResponse()->getContent());
        $id = $this->sessionId($browser, 'CUSTOMSESS');
        self::assertNotNull($id);
        self::assertArrayNotHasKey('_security.last_error', $this->attributes($id), 'shown, so removed');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function errorsThatDoNotRebuild(): iterable
    {
        yield 'a message that is no text' => ['$["_sf2_attributes"]["_security.last_error"]["message"]', '["Invalid credentials."]'];
        yield 'a field the class does not have' => ['$["_sf2_attributes"]["_security.last_error"]["token"]', '"forged"'];
        yield 'a class outside the family' => ['$["_sf2_attributes"]["_security.last_error"]["__class"]', '"Symfony\\\\Component\\\\Security\\\\Core\\\\Exception\\\\AccessDeniedException"'];
        yield 'a class that is not there' => ['$["_sf2_attributes"]["_security.last_error"]["__class"]', '"App\\\\Security\\\\GoneException"'];
        yield 'text in place of the error' => ['$["_sf2_attributes"]["_security.last_error"]', '"Invalid credentials."'];
        yield 'a list in place of the error' => ['$["_sf2_attributes"]["_security.last_error"]', '[1,2]'];
        yield 'translation data holding a list' => ['$["_sf2_attributes"]["_security.last_error"]', '{"__class":"Symfony\\\\Component\\\\Security\\\\Core\\\\Exception\\\\CustomUserMessageAuthenticationException","message":"m","code":0,"messageKey":"Hi %x%","messageData":{"%x%":[1]}}'];
        yield 'translation data holding a map' => ['$["_sf2_attributes"]["_security.last_error"]', '{"__class":"Symfony\\\\Component\\\\Security\\\\Core\\\\Exception\\\\CustomUserMessageAuthenticationException","message":"m","code":0,"messageKey":"Hi %x%","messageData":{"%x%":{"a":1}}}'];
    }

    /**
     * A stored error that is not rebuilt reads back as what is stored, which
     * Symfony's login page takes nothing but an error or null for: the bag
     * answers no error for it there. The page shows none, and Symfony
     * removes the value as it reads it.
     */
    #[DataProvider('errorsThatDoNotRebuild')]
    public function testAStoredErrorThatDoesNotRebuildReadsAsNoError(string $path, string $json): void
    {
        $browser = $this->client();
        $browser->request('GET', '/login');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        $browser->request('POST', '/login', ['_username' => 'alice', '_password' => 'wrong', '_csrf_token' => self::formToken((string) $browser->getResponse()->getContent())]);
        self::assertIsArray($this->attributes($id)['_security.last_error'] ?? null, 'stored as a map');
        self::assertTrue($this->redis->rawCommand('JSON.SET', $this->documentKey($id), $path, $json));

        $browser->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString("\nlast username: alice\nerror: none\n", (string) $browser->getResponse()->getContent());
        self::assertSame('', $this->logged($browser), 'nothing failed');
        self::assertArrayNotHasKey('_security.last_error', $this->attributes($id), 'read once and removed');
    }

    /**
     * @param array<string, array<mixed>> $overrides
     */
    private function client(string $variant = 'test', array $overrides = []): KernelBrowser
    {
        return static::createClient(['environment' => $variant, 'debug' => true, 'overrides' => $overrides]);
    }

    private function logged(KernelBrowser $browser): string
    {
        $logger = $browser->getContainer()->get('logger');
        self::assertInstanceOf(MemoryLogger::class, $logger);

        return implode("\n", $logger->messages('critical'));
    }
}
