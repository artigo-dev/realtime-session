<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Bundle\DependencyInjection;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Puts the bundle's session layer in place of the framework's, once every
 * extension is loaded, so the order of the bundles plays no part.
 *
 * Runs before the optimization passes: before the kernel.reset and
 * kernel.event_subscriber tags are collected, and before the aliases are
 * resolved.
 *
 * @internal
 */
final class RealtimeSessionPass implements CompilerPassInterface
{
    /**
     * The storage factories framework.session sets up by itself, which this
     * bundle's takes the place of: the native one, and the mock one under
     * framework.test.
     */
    private const REPLACED_STORAGE_FACTORIES = ['session.storage.factory.native', 'session.storage.factory.mock_file', 'realtime_session.storage_factory'];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('realtime_session.store')) {
            return;
        }

        $options = $container->hasParameter('session.storage.options') ? $container->getParameter('session.storage.options') : null;
        $options = \is_array($options) ? $options : null;
        $store = $container->getDefinition('realtime_session.store');

        if (null === $store->getArgument('$lifetime')) {
            $store->setArgument('$lifetime', $options['gc_maxlifetime'] ?? 1440);
        }

        // framework.session is off: the store and the commands stay
        if (null === $options || !$container->has('session.factory')) {
            $container->removeDefinition('realtime_session.storage_factory');
            $container->removeDefinition('realtime_session.session_factory');
            $container->removeDefinition('realtime_session.session_listener');

            return;
        }

        self::refuseNativeSettings($container);

        $container->getDefinition('realtime_session.storage_factory')
            ->setArgument('$name', $options['name'] ?? 'PHPSESSID')
            ->setArgument('$cookieLifetime', $options['cookie_lifetime'] ?? 0);

        // framework.session's cookie_samesite set to null leaves the option
        // out, which means no SameSite attribute
        $container->getDefinition('realtime_session.session_listener')
            ->setArgument('$sessionOptions', $options + ['cookie_samesite' => '']);

        $container->setAlias('session.storage.factory', 'realtime_session.storage_factory');
        $container->setAlias('session.factory', 'realtime_session.session_factory');
        // replaces Symfony's listener, which calls PHP's session functions
        $container->setAlias('session_listener', 'realtime_session.session_listener');
        // under framework.test, Symfony's listener of the same kind; it
        // would subscribe by its own tag
        $container->removeDefinition('test.session.listener');
        // clears PHP's session handler, which holds no session here
        $container->removeDefinition('console.command.session_clear');
    }

    /**
     * @throws InvalidConfigurationException when framework.session sets up a native handler or another storage
     */
    private static function refuseNativeSettings(ContainerBuilder $container): void
    {
        $storageFactory = $container->hasAlias('session.storage.factory') ? (string) $container->getAlias('session.storage.factory') : null;

        if (null === $storageFactory || !\in_array($storageFactory, self::REPLACED_STORAGE_FACTORIES, true)) {
            throw new InvalidConfigurationException(\sprintf('The realtime_session bundle stores the session, so "framework.session.storage_factory_id" must be left unset, "%s" given.', $storageFactory ?? 'a service'));
        }

        $handler = $container->hasAlias('session.handler') ? (string) $container->getAlias('session.handler') : null;
        $savePath = $container->hasParameter('session.save_path') ? $container->getParameter('session.save_path') : null;

        if ('session.handler.native' !== $handler || null !== $savePath) {
            throw new InvalidConfigurationException('The realtime_session bundle stores the session in Redis, so "framework.session.handler_id" and "framework.session.save_path", which set up PHP\'s session handler, must be left unset; the server is "realtime_session.dsn" or "realtime_session.client".');
        }
    }
}
