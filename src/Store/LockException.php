<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Store;

/**
 * A lock could not be taken within the store's wait, or a write was made
 * under a lock the store no longer held: the lock's lifetime ran out before
 * the write, and another holder may have written since. Nothing was written.
 */
final class LockException extends StoreException
{
}
