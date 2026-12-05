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
 * A date of an application without a way of its own to be stored: it is
 * stored as the date it extends.
 */
final class LocalDate extends \DateTimeImmutable
{
}
