<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

/**
 * A MONITOR connection to one server, which shows the keys the library's
 * functions touch while they run. MONITOR lists each command a function runs
 * as sent by "lua", right after the FCALL that ran it: a function runs whole,
 * so nothing comes in between.
 *
 * phpredis has no MONITOR, so this speaks RESP on a socket of its own.
 */
final class Monitor
{
    /**
     * @param resource $socket
     */
    private function __construct(
        private $socket,
    ) {
    }

    public static function open(string $host, int $port, ?string $user = null, ?string $password = null): self
    {
        $socket = stream_socket_client(\sprintf('tcp://%s:%d', $host, $port), $code, $message, 2.0);

        if (false === $socket) {
            throw new \RuntimeException(\sprintf('No MONITOR connection to %s:%d: %s', $host, $port, $message));
        }

        stream_set_timeout($socket, 10);
        $monitor = new self($socket);

        if (null !== $password) {
            $monitor->send(null !== $user ? ['AUTH', $user, $password] : ['AUTH', $password]);
        }

        $monitor->send(['MONITOR']);

        return $monitor;
    }

    /**
     * The commands the server saw until one carried $sentinel, each as its
     * source ('lua' for one a function ran, else 'client') and arguments.
     *
     * @return list<array{string, list<string>}>
     */
    public function until(string $sentinel): array
    {
        $commands = [];

        while (true) {
            $line = fgets($this->socket);

            if (false === $line) {
                throw new \RuntimeException('MONITOR ended before the sentinel came.');
            }

            // +<time> [<db> <client address, or lua>] "<argument>" ...
            if (1 !== preg_match('/^\+\d+\.\d+ \[\d+ ([^\]]+)\] (.*)$/', rtrim($line, "\r\n"), $match)) {
                continue;
            }

            $arguments = self::arguments($match[2]);

            if ('ECHO' === strtoupper($arguments[0] ?? '') && $sentinel === ($arguments[1] ?? null)) {
                return $commands;
            }

            $commands[] = ['lua' === $match[1] ? 'lua' : 'client', $arguments];
        }
    }

    public function close(): void
    {
        fclose($this->socket);
    }

    /**
     * Holds every command a function ran against the keys its FCALL gave it.
     *
     * @param list<array{string, list<string>}> $commands as until() answers them
     * @param \Redis                            $server   the monitored server, which names the keys of a command (COMMAND GETKEYS)
     *
     * @return array{calls: array<string, int>, checked: int, outside: list<string>} the calls per function, the commands checked,
     *                                                                               and each command that touched a key it was not given
     */
    public static function audit(array $commands, \Redis $server): array
    {
        $calls = [];
        $checked = 0;
        $outside = [];
        $function = null;
        $given = [];

        foreach ($commands as [$source, $arguments]) {
            if ('lua' !== $source) {
                $name = strtoupper($arguments[0] ?? '');
                $function = \in_array($name, ['FCALL', 'FCALL_RO'], true) ? ($arguments[1] ?? '') : null;

                if (null !== $function) {
                    $given = \array_slice($arguments, 3, (int) ($arguments[2] ?? 0));
                    $calls[$function] = ($calls[$function] ?? 0) + 1;
                }

                continue;
            }

            if (null === $function) {
                $outside[] = \sprintf('%s ran outside a function call', $arguments[0] ?? '?');

                continue;
            }

            ++$checked;

            foreach (self::keys($server, $arguments) as $key) {
                if (!\in_array($key, $given, true)) {
                    $outside[] = \sprintf('%s: %s touched %s', $function, $arguments[0] ?? '?', json_encode($key));
                }
            }
        }

        return ['calls' => $calls, 'checked' => $checked, 'outside' => $outside];
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private static function keys(\Redis $server, array $arguments): array
    {
        $server->clearLastError();
        $keys = $server->rawCommand('COMMAND', 'GETKEYS', ...$arguments);

        if (\is_array($keys)) {
            return array_values(array_filter($keys, \is_string(...)));
        }

        $error = (string) $server->getLastError();
        $server->clearLastError();

        // TIME and PUBLISH name no key; any other refusal is no answer
        if (!str_contains($error, 'no key arguments')) {
            throw new \RuntimeException(\sprintf('The keys of %s are unknown: %s', $arguments[0] ?? '?', $error));
        }

        return [];
    }

    /**
     * Each argument of a MONITOR line, unquoted.
     *
     * @return list<string>
     */
    private static function arguments(string $text): array
    {
        $arguments = [];
        $length = \strlen($text);
        $i = 0;

        while ($i < $length) {
            if ('"' !== $text[$i]) {
                ++$i;

                continue;
            }

            $value = '';
            ++$i;

            while ($i < $length && '"' !== $text[$i]) {
                if ('\\' !== $text[$i]) {
                    $value .= $text[$i++];

                    continue;
                }

                $next = $text[$i + 1] ?? '';

                // the escapes of sdscatrepr()
                if ('x' === $next) {
                    $value .= \chr(0xFF & (int) hexdec(substr($text, $i + 2, 2)));
                    $i += 4;

                    continue;
                }

                $value .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'a' => "\x07",
                    'b' => "\x08",
                    default => $next,
                };
                $i += 2;
            }

            ++$i;
            $arguments[] = $value;
        }

        return $arguments;
    }

    /**
     * @param list<string> $command
     */
    private function send(array $command): void
    {
        $payload = '*'.\count($command)."\r\n";

        foreach ($command as $part) {
            $payload .= '$'.\strlen($part)."\r\n".$part."\r\n";
        }

        fwrite($this->socket, $payload);
        $reply = fgets($this->socket);

        if (!\is_string($reply) || !str_starts_with($reply, '+')) {
            throw new \RuntimeException(\sprintf('%s was refused: %s', $command[0], trim((string) $reply)));
        }
    }
}
