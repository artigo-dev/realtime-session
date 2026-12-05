<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session;

use Artigo\Session\Attribute\RealtimeAttributeBag;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;

/**
 * Builds a RealtimeSession on a storage made for the main request, as
 * Symfony's SessionFactory builds a Session.
 */
final class RealtimeSessionFactory implements SessionFactoryInterface
{
    private readonly ?\Closure $usageReporter;

    /**
     * @param SessionStorageFactoryInterface                                $storageFactory      makes a RealtimeSessionStorage
     * @param (\Closure(RealtimeSessionStorage): RealtimeAttributeBag)|null $attributeBagFactory a bag on the given storage, for a storage key of the
     *                                                                                           application's own
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly SessionStorageFactoryInterface $storageFactory,
        ?callable $usageReporter = null,
        private readonly ?\Closure $attributeBagFactory = null,
    ) {
        $this->usageReporter = null === $usageReporter ? null : $usageReporter(...);
    }

    /**
     * @throws \LogicException when the storage factory made another kind of storage
     */
    public function createSession(): RealtimeSession
    {
        $storage = $this->storageFactory->createStorage($this->requestStack->getMainRequest());

        if (!$storage instanceof RealtimeSessionStorage) {
            throw new \LogicException(\sprintf('A "%s" needs a "%s", "%s" given.', self::class, RealtimeSessionStorage::class, get_debug_type($storage)));
        }

        return new RealtimeSession($storage, null === $this->attributeBagFactory ? null : ($this->attributeBagFactory)($storage), null, $this->usageReporter);
    }
}
