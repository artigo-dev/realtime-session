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
 * An id change too slow to finish: another request undid it meanwhile, or
 * its second step came too late to be sent. The session is back on its old
 * id, not ended, and the new id never takes it; a change to another new id
 * may be tried.
 */
final class SlowIdChangeException extends StoreException
{
}
