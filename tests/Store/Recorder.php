<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Tests\Journal;

/**
 * A class that notes each of its methods PHP or a store could run, for the
 * planted documents that name it: none of them may run on read. It has the
 * methods of StorableInterface without implementing it.
 */
final class Recorder
{
    public mixed $x = null;

    public function __construct()
    {
        Journal::note('Recorder::__construct');
    }

    public function __wakeup(): void
    {
        Journal::note('Recorder::__wakeup');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        Journal::note('Recorder::__unserialize');
    }

    public function __destruct()
    {
        Journal::note('Recorder::__destruct');
    }

    /**
     * @param array<mixed> $properties
     */
    public static function __set_state(array $properties): self
    {
        Journal::note('Recorder::__set_state');

        return new self();
    }

    /**
     * @return array<mixed>
     */
    public function toSession(): array
    {
        Journal::note('Recorder::toSession');

        return [];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromSession(array $data): self
    {
        Journal::note('Recorder::fromSession');

        return new self();
    }
}
