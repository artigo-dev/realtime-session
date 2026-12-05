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
 * What a session id stands for at the moment the store was asked.
 */
enum SessionState: string
{
    /**
     * At least one top-level key other than the metadata key holds something:
     * a scalar, a null, or an object or a list that is not empty. What lies
     * below the top level is not looked into: {bag: {a: {}}} is live.
     */
    case Live = 'live';

    /**
     * There is no document, or every top-level key other than the metadata
     * key holds an empty object or an empty list, as a session whose values
     * were all removed or taken leaves it.
     */
    case Empty = 'empty';

    /**
     * The id was ended (a logout, or the session moved to another id) less
     * than the mark's lifetime ago, or the store asked had seen its document
     * and it is gone: nothing is read from it or written to it.
     */
    case Ended = 'ended';
}
