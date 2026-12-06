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
 * Records every raw command the store sends, and every subscribe() as a
 * SUBSCRIBE, and runs $before ahead of each, for a test that has something
 * happen just before a command. $rewrite changes a raw command's arguments
 * before it is sent, $answer its reply before the caller reads it.
 */
final class SpyRedis extends \Redis
{
    /**
     * @var list<list<mixed>>
     */
    public array $commands = [];

    /**
     * @var (\Closure(string, mixed...): void)|null
     */
    public ?\Closure $before = null;

    /**
     * @var (\Closure(string, list<mixed>): list<mixed>)|null
     */
    public ?\Closure $rewrite = null;

    /**
     * @var (\Closure(string, mixed): mixed)|null
     */
    public ?\Closure $answer = null;

    public function rawCommand(string $command, mixed ...$args): mixed
    {
        $this->commands[] = [$command, ...array_values($args)];

        if (null !== $this->before) {
            ($this->before)($command, ...$args);
        }

        if (null !== $this->rewrite) {
            $args = ($this->rewrite)($command, array_values($args));
        }

        $reply = parent::rawCommand($command, ...$args);

        return null === $this->answer ? $reply : ($this->answer)($command, $reply);
    }

    /**
     * @param array<string> $channels
     */
    public function subscribe(array $channels, callable $cb): bool
    {
        $this->commands[] = ['SUBSCRIBE', ...array_values($channels)];

        if (null !== $this->before) {
            ($this->before)('SUBSCRIBE', ...array_values($channels));
        }

        return parent::subscribe($channels, $cb);
    }

    /**
     * The function calls sent, each as [function, keys, arguments].
     *
     * @return list<array{string, list<string>, list<string>}>
     */
    public function functionCalls(): array
    {
        $calls = [];

        foreach ($this->commands as $command) {
            if (!\in_array($command[0], ['FCALL', 'FCALL_RO'], true)) {
                continue;
            }

            $strings = array_map(static fn (mixed $part): string => \is_string($part) ? $part : '', $command);
            $count = (int) $strings[2];
            $calls[] = [$strings[1], \array_slice($strings, 3, $count), \array_slice($strings, 3 + $count)];
        }

        return $calls;
    }
}
