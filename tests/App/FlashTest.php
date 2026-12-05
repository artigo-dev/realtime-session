<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

/**
 * Flash messages: shown once, on the page after the redirect, and none lost
 * when two requests add some at the same time.
 */
final class FlashTest extends AppTestCase
{
    public function testAFlashIsShownOnceOnThePageAfterTheRedirect(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/session/write?name=seen&value=yes');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);

        $browser->request('GET', '/flash/add?message=saved');

        self::assertResponseRedirects('/flash/show');
        self::assertSame(['notice' => ['saved']], $this->flashes($id));

        $browser->followRedirect();

        self::assertSame('["saved"]', $browser->getResponse()->getContent());
        self::assertSame([], $this->flashes($id)['notice'] ?? [], 'shown, so gone');
        self::assertSame('yes', $this->attributes($id)['seen'] ?? null);

        $browser->request('GET', '/flash/show');

        self::assertSame('[]', $browser->getResponse()->getContent());
    }

    public function testTwoRequestsAddingAtTheSameTimeLoseNoMessage(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/session/write?name=seen&value=yes');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::warm('prod');

        $first = $this->request('prod', 'GET', '/flash/add?message=one&count=40', $id, $this->go('flash'));
        $second = $this->request('prod', 'GET', '/flash/add?message=two&count=40', $id, $this->go('flash'));
        $this->redis->set($this->go('flash'), '1');

        foreach ([$first->result(), $second->result()] as $result) {
            self::assertSame(302, $result['status'], (string) json_encode($result['errors'] ?? null));
            self::assertSame([], $result['cookies']);
        }

        $stored = $this->flashes($id)['notice'] ?? null;
        self::assertIsArray($stored);
        self::assertCount(80, $stored, 'every message is kept');
        $expected = static fn (string $name): array => array_map(static fn (int $i): string => $name.'-'.$i, range(1, 40));
        self::assertSame($expected('one'), array_values(array_filter($stored, static fn (mixed $message): bool => \is_string($message) && str_starts_with($message, 'one-'))), 'in the order of their request');
        self::assertSame($expected('two'), array_values(array_filter($stored, static fn (mixed $message): bool => \is_string($message) && str_starts_with($message, 'two-'))));

        $browser->request('GET', '/flash/show');

        self::assertSame($stored, self::decode($browser->getResponse()->getContent()));
    }

    /**
     * The flashes as stored, by type.
     *
     * @return array<array-key, mixed>
     */
    private function flashes(string $id): array
    {
        $flashes = $this->document($id)['_symfony_flashes'] ?? [];

        return \is_array($flashes) ? $flashes : [];
    }
}
