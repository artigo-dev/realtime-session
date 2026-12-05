<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Psr\Log\AbstractLogger;

/**
 * Keeps every line logged, for the tests to read.
 */
final class MemoryLogger extends AbstractLogger
{
    /**
     * @var list<array{level: string, message: string}>
     */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => \is_string($level) ? $level : get_debug_type($level), 'message' => (string) $message];
    }

    /**
     * The messages logged at the level.
     *
     * @return list<string>
     */
    public function messages(string $level): array
    {
        return array_values(array_map(static fn (array $record): string => $record['message'], array_filter($this->records, static fn (array $record): bool => $record['level'] === $level)));
    }
}
