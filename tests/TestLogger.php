<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Psr\Log\AbstractLogger;

/**
 * A logger that keeps every record, with its placeholders filled in, and
 * its context.
 */
final class TestLogger extends AbstractLogger
{
    /**
     * @var list<array{level: string, message: string, context: array<array-key, mixed>}>
     */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $replace = [];

        foreach ($context as $key => $value) {
            if (\is_scalar($value)) {
                $replace['{'.$key.'}'] = (string) $value;
            }
        }

        $this->records[] = ['level' => \is_string($level) ? $level : get_debug_type($level), 'message' => strtr((string) $message, $replace), 'context' => $context];
    }

    /**
     * The messages logged at the level.
     *
     * @return list<string>
     */
    public function messages(string $level): array
    {
        $messages = [];

        foreach ($this->records as $record) {
            if ($level === $record['level']) {
                $messages[] = $record['message'];
            }
        }

        return $messages;
    }
}
