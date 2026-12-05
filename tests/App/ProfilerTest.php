<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\DataCollector\RequestDataCollector;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\VarDumper\Cloner\Data;

/**
 * The web profiler, in debug: the request collector shows where the session
 * was used, and from Symfony 8.3 on its values; its reading does not count
 * as a use of the session.
 */
final class ProfilerTest extends AppTestCase
{
    /**
     * The firewall that reads the token on every request starts the session
     * without using it; the collector then reads the session too.
     */
    public function testTheCollectorsReadingIsNoUseOfTheSession(): void
    {
        $browser = $this->browser('profiler');
        self::assertNotNull($this->login($browser));

        $browser->enableProfiler();
        $browser->request('GET', '/eager/page');

        self::assertSame('max-age=60, public', $browser->getResponse()->headers->get('Cache-Control'), 'the collector\'s reading is no use');
        self::assertSame([], self::usages(self::collector($browser)));
    }

    public function testTheCollectorRecordsAUseOfTheSession(): void
    {
        $browser = $this->browser('profiler');
        $browser->request('GET', '/session/write?name=seen&value=yes');

        $browser->enableProfiler();
        $browser->request('GET', '/session/read');

        self::assertSame('max-age=0, must-revalidate, private', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertNotSame([], self::usages(self::collector($browser)), 'where the session was used');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::assertSame(['seen' => 'yes'], $this->attributes($id), 'what Redis holds');
    }

    /**
     * The collector reads the session's values before the session listener
     * saves it from Symfony 8.3 on; Symfony 8.2's reads them after, and
     * shows none.
     */
    #[Group('symfony-8.3')]
    public function testTheCollectorShowsTheSessionsValues(): void
    {
        // the version installed, read when the test runs
        if (version_compare((string) InstalledVersions::getVersion('symfony/http-kernel'), '8.3.0.0-dev', '<')) {
            self::markTestSkipped('The profiler shows the session\'s values from Symfony 8.3 on.');
        }

        $browser = $this->browser('profiler');
        $id = $this->login($browser);
        self::assertNotNull($id);
        $browser->enableProfiler();
        $browser->request('GET', '/eager/page');

        $stored = $this->attributes($id);
        self::assertArrayHasKey('_security_main', $stored);
        self::assertEqualsCanonicalizing(array_keys($stored), array_keys(self::collectedAttributes(self::collector($browser))), 'what Redis holds');

        $browser->request('GET', '/session/write?name=seen&value=yes');
        $browser->enableProfiler();
        $browser->request('GET', '/session/read');

        self::assertSame('yes', self::collectedAttributes(self::collector($browser))['seen'] ?? null);
    }

    public function testTheProfilerPageOpens(): void
    {
        $browser = $this->browser('profiler');
        $browser->request('GET', '/session/write?name=seen&value=yes');
        $browser->enableProfiler();
        $browser->request('GET', '/session/read');
        $token = $browser->getResponse()->headers->get('X-Debug-Token');
        self::assertIsString($token);

        $browser->request('GET', '/_profiler/'.$token.'?panel=request');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Session Attributes', (string) $browser->getResponse()->getContent());
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::assertSame([$this->documentKey($id)], $this->keys(), 'the profiler wrote no session of its own');
    }

    private static function collector(KernelBrowser $browser): RequestDataCollector
    {
        $profile = $browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('request');
        self::assertInstanceOf(RequestDataCollector::class, $collector);

        return $collector;
    }

    /**
     * @return array<mixed>
     */
    private static function collectedAttributes(RequestDataCollector $collector): array
    {
        return array_map(static fn (mixed $value): mixed => $value instanceof Data ? $value->getValue(true) : $value, $collector->getSessionAttributes());
    }

    /**
     * @return array<mixed>
     */
    private static function usages(RequestDataCollector $collector): array
    {
        $usages = $collector->getSessionUsages();

        return $usages instanceof Data ? (array) $usages->getValue(true) : $usages;
    }
}
