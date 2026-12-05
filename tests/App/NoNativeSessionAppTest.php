<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Tests\NoNativeSessionTest;
use Artigo\Session\Tests\SessionProcess;

/**
 * The application runs with every PHP session function disabled: a login, a
 * page, a flash message and a logout through the kernel, in a process where
 * calling one would be a fatal error.
 */
final class NoNativeSessionAppTest extends AppTestCase
{
    public function testAVisitRunsWithEverySessionFunctionDisabled(): void
    {
        $process = SessionProcess::run(__DIR__.'/Fixtures/browse.php', ['disable_functions' => NoNativeSessionTest::disabledFunctions()], ['prod', '0']);
        $result = $process->result(60.0);

        self::assertFalse($result['sessionStart'], 'the session functions were disabled');
        self::assertFalse($result['sessionVariable'], '$_SESSION was never set');
        self::assertIsArray($result['steps']);
        $steps = array_map(static fn (mixed $step): array => \is_array($step) ? $step : [], $result['steps']);
        self::assertCount(7, $steps);

        [$loginPage, $login, $home, $add, $show, $logout, $after] = $steps;
        self::assertSame(200, $loginPage['status']);
        self::assertSame(302, $login['status']);
        self::assertSame('redirect to http://localhost/home', $login['body']);
        self::assertIsArray($login['cookies']);
        self::assertCount(1, $login['cookies']);
        self::assertIsString($login['cookies'][0]);
        $id = self::capture('/^RTSESSID=([0-9A-Za-z]{32}); path=\/; httponly; samesite=lax$/', $login['cookies'][0]);
        self::assertSame('user: alice', $home['body']);
        self::assertSame('redirect to /flash/show', $add['body']);
        self::assertSame('["saved"]', $show['body']);
        self::assertIsArray($logout['cookies']);
        self::assertIsString($logout['cookies'][0] ?? null);
        self::assertStringStartsWith('RTSESSID=deleted;', $logout['cookies'][0]);
        self::assertSame('user: anonymous', $after['body']);

        self::assertNull($this->document($id));
        self::assertSame('1', $this->mark($id), 'the logout ended the id');
    }
}
