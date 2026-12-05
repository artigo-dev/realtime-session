<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Storage;

use Artigo\Session\Store\SessionStoreInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;

/**
 * Makes a storage per request, so that no id, state or lock of one request
 * reaches the next one.
 *
 * A store object is one holder of locks. Given a closure, each storage gets
 * a store of its own from it, so a long-running process never hands one
 * request's store, and the locks it holds, to the next.
 */
final class RealtimeSessionStorageFactory implements SessionStorageFactoryInterface
{
    /**
     * @param SessionStoreInterface|\Closure $store          the store, or a closure that makes one per storage; it is
     *                                                       checked to return a store, since a container builds it
     * @param string                         $name           the name of the session cookie
     * @param int                            $cookieLifetime the cookie lifetime the metadata bag reports, in seconds;
     *                                                       the cookie itself takes the listener's cookie_lifetime
     *                                                       option, so give both the same value
     */
    public function __construct(
        private readonly SessionStoreInterface|\Closure $store,
        private readonly string $name = 'PHPSESSID',
        private readonly int $cookieLifetime = 0,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @throws \LogicException when the closure made no store
     */
    public function createStorage(?Request $request): RealtimeSessionStorage
    {
        $store = $this->store instanceof \Closure ? ($this->store)() : $this->store;

        if (!$store instanceof SessionStoreInterface) {
            throw new \LogicException(\sprintf('The store closure must return a "%s", "%s" given.', SessionStoreInterface::class, get_debug_type($store)));
        }

        return new RealtimeSessionStorage($store, $this->name, new RealtimeMetadataBag('_sf2_meta', $this->cookieLifetime), $this->logger);
    }
}
