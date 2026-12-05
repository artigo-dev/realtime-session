<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

require dirname(__DIR__).'/vendor/autoload.php';

// The fixed clocks of the tests take the place of time() in the session
// listener's namespace and in HttpFoundation's. A call keeps the function it
// found the first time it ran, so they are declared before any test runs.
require_once __DIR__.'/EventListener/Clock.php';
require_once __DIR__.'/HttpFoundationClock.php';

// The containers the test application compiles go to a directory of this run,
// which the processes it starts share, and which goes away at its end; a
// container left by an earlier run would hide a change of the bundle.
if (!is_string(getenv('RS_APP_CACHE_DIR'))) {
    $cacheDir = dirname(__DIR__).'/var/cache/run-'.getmypid().'-'.bin2hex(random_bytes(4));
    putenv('RS_APP_CACHE_DIR='.$cacheDir);
    $_ENV['RS_APP_CACHE_DIR'] = $_SERVER['RS_APP_CACHE_DIR'] = $cacheDir;

    register_shutdown_function(static function () use ($cacheDir): void {
        if (!is_dir($cacheDir)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        }

        @rmdir($cacheDir);
    });
}
