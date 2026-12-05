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
 * The store could not do what it was asked, or cannot tell whether it did:
 * Redis answered with an error or something no function of the store
 * answers, the function library could not be loaded, or a lock could not
 * be taken in time.
 */
class StoreException extends \RuntimeException
{
}
