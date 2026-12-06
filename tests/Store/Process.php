<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Tests\Connection;

/**
 * A fixture running as a process of its own: a second client of the same
 * session. Windows has no fork, so a second client is a second PHP.
 *
 * Its output goes to files rather than pipes, which are read once it ended:
 * a pipe nobody reads while the process runs can fill and stall it.
 */
final class Process
{
    /**
     * @param resource $handle
     */
    private function __construct(
        private $handle,
        private readonly string $out,
        private readonly string $err,
    ) {
    }

    /**
     * Starts Fixtures/client.php with the arguments, without opcache, so a
     * changed source is what runs.
     */
    public static function client(string ...$arguments): self
    {
        return self::start([], array_values($arguments));
    }

    /**
     * The same fixture as a client of the server of REDIS_ADMIN_DSN.
     */
    public static function adminClient(string ...$arguments): self
    {
        return self::start(['REDIS_DSN' => (string) getenv('REDIS_ADMIN_DSN')], array_values($arguments));
    }

    /**
     * The same fixture as a client of the cluster of REDIS_CLUSTER_DSN.
     */
    public static function clusterClient(string ...$arguments): self
    {
        return self::start(['RS_FIXTURE_CLIENT' => 'cluster'], array_values($arguments));
    }

    /**
     * @param array<string, string> $environment
     * @param list<string>          $arguments
     */
    private static function start(array $environment, array $arguments): self
    {
        $out = (string) tempnam(sys_get_temp_dir(), 'rs-out');
        $err = (string) tempnam(sys_get_temp_dir(), 'rs-err');
        $command = [\PHP_BINARY, '-d', 'opcache.enable_cli=0', __DIR__.'/Fixtures/client.php', ...$arguments];
        $environment += ['RS_FIXTURE_CLIENT' => 'single', 'REDIS_DSN' => Connection::dsn()] + getenv();
        $handle = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, null, $environment);

        if (!\is_resource($handle)) {
            throw new \RuntimeException('The fixture could not be started.');
        }

        fclose($pipes[0]);

        return new self($handle, $out, $err);
    }

    /**
     * Waits for the process to end and answers the JSON line it printed.
     *
     * @return array<string, mixed>
     */
    public function result(float $timeout = 30.0): array
    {
        // the monotonic clock: a step of the wall clock cuts no wait short
        $deadline = hrtime(true) + (int) ($timeout * 1e9);

        while (proc_get_status($this->handle)['running']) {
            if (hrtime(true) > $deadline) {
                $this->stop();

                throw new \RuntimeException('The fixture did not end in time.');
            }

            usleep(10_000);
        }

        proc_close($this->handle);
        $output = trim((string) file_get_contents($this->out));
        $errors = trim((string) file_get_contents($this->err));
        @unlink($this->out);
        @unlink($this->err);

        $result = json_decode($output, true);

        if (!\is_array($result)) {
            throw new \RuntimeException(\sprintf('The fixture printed "%s", errors: "%s".', $output, $errors));
        }

        $decoded = [];

        foreach ($result as $key => $value) {
            $decoded[(string) $key] = $value;
        }

        return $decoded;
    }

    public function stop(): void
    {
        if (\is_resource($this->handle)) {
            if (proc_get_status($this->handle)['running']) {
                proc_terminate($this->handle);
            }

            proc_close($this->handle);
        }

        @unlink($this->out);
        @unlink($this->err);
    }
}
