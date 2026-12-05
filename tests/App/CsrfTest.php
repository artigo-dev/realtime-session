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
 * CSRF tokens through Symfony's token manager: each one under a key of its
 * own, whatever its id holds, and none for the ids checked without the
 * session.
 */
final class CsrfTest extends AppTestCase
{
    private const IDS = ['plain', 'a/b/c', 'back\\slash', 'it\'s "quoted"', ' leading space', 'ünï cödé'];

    public function testEachTokenIsStoredUnderAKeyOfItsOwnAndChecksOut(): void
    {
        $browser = $this->browser();
        $tokens = [];

        foreach (self::IDS as $id) {
            $browser->request('GET', '/csrf?'.http_build_query(['id' => $id]));
            self::assertResponseIsSuccessful();
            $tokens[$id] = (string) $browser->getResponse()->getContent();
            self::assertNotSame('', $tokens[$id]);
        }

        $sessionId = $this->sessionId($browser);
        self::assertNotNull($sessionId);
        $attributes = $this->attributes($sessionId);
        $keys = array_map(static fn (string $id): string => '_csrf/'.$id, self::IDS);
        self::assertEqualsCanonicalizing($keys, array_keys($attributes), 'one key per token, none split at a slash');

        foreach ($keys as $key) {
            self::assertIsString($attributes[$key]);
            self::assertNotSame('', $attributes[$key]);
        }

        foreach (self::IDS as $id) {
            $browser->request('POST', '/csrf/check', ['id' => $id, 'token' => $tokens[$id]]);
            self::assertSame('valid', $browser->getResponse()->getContent(), $id);
        }

        $browser->request('POST', '/csrf/check', ['id' => 'a/b/c', 'token' => $tokens['plain']]);
        self::assertSame('invalid', $browser->getResponse()->getContent(), 'a token checks out for its own id only');

        // a second page asks for the same token again
        $browser->request('GET', '/csrf?id=plain');
        self::assertSame($attributes, $this->attributes($sessionId), 'the stored tokens are kept');
    }

    /**
     * A name that begins with a space is refused: RedisJSON would drop the
     * space in the path. The names Symfony makes for its tokens begin with
     * "_csrf/", so an id that begins with a space is stored all the same.
     */
    public function testAnAttributeNameThatBeginsWithASpaceIsRefused(): void
    {
        $browser = $this->browser();

        $browser->request('GET', '/session/write?'.http_build_query(['name' => ' padded', 'value' => 'x']));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('refused: A segment of a path must not begin with a space, " padded" given.', $browser->getResponse()->getContent());
        self::assertSame([], self::sessionCookies($browser));
        self::assertSame([], $this->keys(), 'nothing was written');
    }

    public function testATokenCheckedWithoutTheSessionLeavesThePagePublic(): void
    {
        $browser = $this->browser();

        $browser->request('GET', '/newsletter');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('name="_token" value="', (string) $browser->getResponse()->getContent());
        self::assertSame('max-age=60, public', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame([], $browser->getResponse()->headers->all('set-cookie'));
        self::assertSame([], $this->keys());

        // with a session the page does not read either
        $browser->request('GET', '/session/write?name=seen&value=yes');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        $before = $this->document($id);

        $browser->request('GET', '/newsletter');

        self::assertSame('max-age=60, public', $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame([], $browser->getResponse()->headers->all('set-cookie'));
        self::assertSame($before, $this->document($id));
    }
}
