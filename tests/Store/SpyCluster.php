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
 * SpyRedis for a cluster: records every raw command, runs $before ahead of
 * each, and lets $answer change its reply before the caller reads it.
 */
final class SpyCluster extends \RedisCluster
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
     * @var (\Closure(string, mixed): mixed)|null
     */
    public ?\Closure $answer = null;

    /**
     * @param array<mixed>|string $key_or_address
     */
    public function rawCommand(array|string $key_or_address, string $command, mixed ...$args): mixed
    {
        $this->commands[] = [$command, ...array_values($args)];

        if (null !== $this->before) {
            ($this->before)($command, ...$args);
        }

        $reply = parent::rawCommand($key_or_address, $command, ...$args);

        return null === $this->answer ? $reply : ($this->answer)($command, $reply);
    }
}
