<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

/**
 * No PHP session function is called and $_SESSION is never touched: whole
 * request cycles run in a process where every session_* function is
 * disabled, and the source holds no call to one.
 */
final class NoNativeSessionTest extends SessionTestCase
{
    private const SESSION_FUNCTIONS = [
        'session_abort',
        'session_cache_expire',
        'session_cache_limiter',
        'session_commit',
        'session_create_id',
        'session_decode',
        'session_destroy',
        'session_encode',
        'session_gc',
        'session_get_cookie_params',
        'session_id',
        'session_module_name',
        'session_name',
        'session_regenerate_id',
        'session_register_shutdown',
        'session_reset',
        'session_save_path',
        'session_set_cookie_params',
        'session_set_save_handler',
        'session_start',
        'session_status',
        'session_unset',
        'session_write_close',
    ];

    /**
     * The setting that disables every session function: those named above and
     * whatever this PHP's session extension has besides.
     */
    public static function disabledFunctions(): string
    {
        $functions = self::SESSION_FUNCTIONS;

        foreach (\extension_loaded('session') ? (get_extension_funcs('session') ?: []) : [] as $function) {
            $functions[] = strtolower($function);
        }

        $functions = array_values(array_unique($functions));
        sort($functions);

        return implode(',', $functions);
    }

    public function testRequestCyclesRunWithEverySessionFunctionDisabled(): void
    {
        // the clocks of the fixture stand at a second far from the wall
        // clock, so a line that took the time from elsewhere does not match
        $process = SessionProcess::run(__DIR__.'/Fixtures/kernel.php', ['disable_functions' => self::disabledFunctions()], [$this->prefix, '2000000000']);
        $result = $process->result();

        self::assertFalse($result['sessionStart'], 'the session functions were disabled');
        self::assertFalse($result['sessionVariable'], '$_SESSION was never set');

        $id = $result['firstId'];
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{32}$/', $id);
        self::assertIsArray($result['first']);
        self::assertCount(1, $result['first']);
        self::assertIsString($result['first'][0]);
        self::assertSame('PHPSESSID='.$id.'; expires=Wed, 18 May 2033 03:43:20 GMT; Max-Age=600; path=/; secure; httponly; samesite=lax', $result['first'][0]);

        self::assertSame([
            'user' => 'first-user',
            'flashes' => ['notice' => ['Welcome.']],
            'visits' => 2,
            'all' => ['_security.main.target_path', 'user', 'visits', 'seen'],
        ], $result['second']);
        self::assertIsArray($result['secondCookies']);
        self::assertCount(1, $result['secondCookies']);
        self::assertIsString($result['secondCookies'][0]);
        self::assertStringStartsWith('PHPSESSID=deleted;', $result['secondCookies'][0]);
        self::assertSame('1', $this->mark($id), 'the logout ended the id');
    }

    public function testTheSourceCallsNoSessionFunction(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__).'/src', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }

            foreach (\PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
                $text = strtolower($token->text);

                if ($token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED]) && str_starts_with(ltrim($text, '\\'), 'session_')) {
                    $found[] = $file->getFilename().':'.$token->line.' '.$token->text;
                }

                if ($token->is(\T_VARIABLE) && '$_session' === $text) {
                    $found[] = $file->getFilename().':'.$token->line.' '.$token->text;
                }
            }
        }

        self::assertSame([], $found);
    }
}
