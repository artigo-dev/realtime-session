<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Search;

use Artigo\Session\Search\IndexStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * When an index is ready: it exists as configured and has read every
 * session there was.
 */
final class IndexStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{IndexStatus, bool}>
     */
    public static function states(): iterable
    {
        yield 'as configured and read' => [new IndexStatus('i', true, sessions: 3), true];
        yield 'missing' => [new IndexStatus('i', false), false];
        yield 'made otherwise' => [new IndexStatus('i', true, ['it has no field "name"']), false];
        yield 'still reading' => [new IndexStatus('i', true, building: true, indexed: 0.5), false];
        yield 'stopped by the server' => [new IndexStatus('i', true, buildFailure: 'OOM failure'), false];
        yield 'with indexes of other fields beside it' => [new IndexStatus('i', true, others: ['i:0123456789ab']), true];
        yield 'with sessions left out' => [new IndexStatus('i', true, failures: 2, lastFailure: 'Invalid JSON type'), true];
    }

    #[DataProvider('states')]
    public function testAnIndexIsReadyOnlyAsConfiguredAndFullyRead(IndexStatus $status, bool $ready): void
    {
        self::assertSame($ready, $status->isReady());
    }
}
