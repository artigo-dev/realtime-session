<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\SessionProcess;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Drives the test application against the Redis server of REDIS_DSN, under a
 * key prefix of each test's own, which the test deletes at its end; nothing
 * is flushed.
 *
 * The helpers that read Redis follow the key layout the store documents:
 * <prefix>:{<id>} for the document, :ended for the mark, :lock:<path> for a
 * lock; attributes sit under "_sf2_attributes", flashes under
 * "_symfony_flashes".
 */
abstract class AppTestCase extends WebTestCase
{
    protected const COOKIE = 'RTSESSID';

    protected \Redis $redis;

    protected string $prefix;

    /**
     * @var list<SessionProcess>
     */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->redis = Connection::open();
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
        self::setEnvironment('RS_APP_PREFIX', $this->prefix);
        self::setEnvironment('RS_APP_DSN', Connection::dsn());
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }

        $this->processes = [];
        parent::tearDown();

        if (isset($this->redis)) {
            Connection::sweep($this->redis, $this->prefix.':*');
        }
    }

    /**
     * @param array<mixed> $options
     */
    protected static function createKernel(array $options = []): Kernel
    {
        $environment = $options['environment'] ?? 'test';
        $overrides = $options['overrides'] ?? [];

        /** @var array<string, array<mixed>> $overrides */
        $overrides = \is_array($overrides) ? $overrides : [];

        return new Kernel(\is_string($environment) ? $environment : 'test', (bool) ($options['debug'] ?? true), $overrides);
    }

    protected static function setEnvironment(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    protected function browser(string $variant = 'test', bool $debug = true): KernelBrowser
    {
        return static::createClient(['environment' => $variant, 'debug' => $debug]);
    }

    /**
     * Signs in through the login form; answers the session id after it.
     */
    protected function login(KernelBrowser $browser, string $user = 'alice', ?string $password = null, string $base = ''): ?string
    {
        $browser->request('GET', $base.'/login');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        $browser->request('POST', $base.'/login', [
            '_username' => $user,
            '_password' => $password ?? Kernel::USERS[$user],
            '_csrf_token' => self::formToken((string) $browser->getResponse()->getContent()),
        ]);

        return $this->sessionId($browser);
    }

    protected static function formToken(string $page): string
    {
        return html_entity_decode(self::capture('/name="_csrf_token" value="([^"]*)"/', $page));
    }

    /**
     * What the first group of the pattern matches; fails the test when the
     * pattern does not match.
     */
    protected static function capture(string $pattern, string $subject): string
    {
        if (1 !== preg_match($pattern, $subject, $match) || !isset($match[1])) {
            self::fail(\sprintf('"%s" does not match %s.', $subject, $pattern));
        }

        return $match[1];
    }

    /**
     * A JSON object, as an array; fails the test for anything else.
     *
     * @return array<array-key, mixed>
     */
    protected static function decode(mixed $json): array
    {
        $decoded = \is_string($json) ? json_decode($json, true) : null;
        self::assertIsArray($decoded, 'a JSON object');

        return $decoded;
    }

    /**
     * Makes the browser send this id as its only cookie. The cookie of a
     * response is kept under the host's domain, so one set by hand beside it
     * would not replace it.
     */
    protected static function sendId(KernelBrowser $browser, string $id): void
    {
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set(new Cookie(self::COOKIE, $id));
    }

    protected function sessionId(KernelBrowser $browser, string $name = self::COOKIE): ?string
    {
        return $browser->getCookieJar()->get($name)?->getValue();
    }

    /**
     * The Set-Cookie lines of the last response, for the cookie of the
     * session.
     *
     * @return list<string>
     */
    protected static function sessionCookies(KernelBrowser $browser, string $name = self::COOKIE): array
    {
        $lines = [];

        foreach ($browser->getResponse()->headers->all('set-cookie') as $line) {
            if (\is_string($line) && str_starts_with($line, $name.'=')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    protected function documentKey(string $id): string
    {
        return $this->prefix.':{'.$id.'}';
    }

    protected function markKey(string $id): string
    {
        return $this->documentKey($id).':ended';
    }

    /**
     * @param list<string> $path
     */
    protected function lockKey(string $id, array $path): string
    {
        return $this->documentKey($id).':lock:'.json_encode($path, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * The document as stored, null when there is none.
     *
     * @return array<array-key, mixed>|null
     */
    protected function document(string $id): ?array
    {
        $raw = $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$');

        if (!\is_string($raw)) {
            return null;
        }

        $matches = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        $document = \is_array($matches) ? ($matches[0] ?? null) : null;

        return \is_array($document) ? $document : null;
    }

    /**
     * The attributes as stored, [] without a document.
     *
     * @return array<array-key, mixed>
     */
    protected function attributes(string $id): array
    {
        $attributes = $this->document($id)['_sf2_attributes'] ?? [];

        return \is_array($attributes) ? $attributes : [];
    }

    /**
     * What the mark of an ended id holds: the id that replaced it, or the
     * store's word for none; null for an id that is not ended.
     */
    protected function mark(string $id): ?string
    {
        $mark = $this->redis->get($this->markKey($id));

        return \is_string($mark) ? $mark : null;
    }

    /**
     * Every key under the test's prefix.
     *
     * @return list<string>
     */
    protected function keys(): array
    {
        $keys = [];
        $cursor = null;

        do {
            $found = $this->redis->scan($cursor, $this->prefix.':*', 500);

            foreach (\is_array($found) ? $found : [] as $key) {
                $keys[] = $key;
            }
        } while ($cursor > 0);

        sort($keys);

        return $keys;
    }

    /**
     * Starts a request of the same browser in a process of its own; see
     * Fixtures/request.php.
     */
    protected function request(string $environment, string $method, string $uri, ?string $id, string $go = ''): SessionProcess
    {
        $cookie = null === $id ? '' : self::COOKIE.'='.$id;

        return $this->processes[] = SessionProcess::run(__DIR__.'/Fixtures/request.php', [], [$environment, '0', $method, $uri, $cookie, $go]);
    }

    /**
     * Compiles the container of a variant, and the router's cache with a
     * first request, ahead of the processes that use them, so they do not
     * write those files at the same time.
     */
    protected static function warm(string $environment, bool $debug = false): void
    {
        $kernel = new Kernel($environment, $debug);
        $request = Request::create('/public');
        $kernel->terminate($request, $kernel->handle($request));
        $kernel->shutdown();
    }

    protected function go(string $name): string
    {
        return $this->prefix.':go:'.$name;
    }
}
