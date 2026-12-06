<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Bundle;

use Artigo\Session\Bundle\Command\CreateIndexCommand;
use Artigo\Session\Bundle\Command\DropIndexCommand;
use Artigo\Session\Bundle\Command\IndexStatusCommand;
use Artigo\Session\Bundle\Command\LoadFunctionsCommand;
use Artigo\Session\Bundle\Command\PruneFunctionsCommand;
use Artigo\Session\Bundle\DependencyInjection\RealtimeSessionPass;
use Artigo\Session\Bundle\Redis\RedisConnector;
use Artigo\Session\Converter\AuthenticationExceptionConverter;
use Artigo\Session\ConverterInterface;
use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionStoreInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;

use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Serves the Symfony session from Redis through this package, in place of
 * the framework's session storage, factory and listener; no PHP session
 * function is called. The cookie is configured under framework.session, the
 * store under realtime_session.
 */
final class RealtimeSessionBundle extends AbstractBundle
{
    /**
     * The tag of the converters the store is given, highest priority first.
     * A service that implements ConverterInterface gets it by
     * autoconfiguration.
     */
    public const CONVERTER_TAG = 'realtime_session.converter';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => \is_array($config) && (null === ($config['dsn'] ?? null)) === (null === ($config['client'] ?? null)))
                ->thenInvalid('Set either "dsn" or "client".')
            ->end()
            ->children()
                ->scalarNode('dsn')
                    ->info('The Redis server: redis://[[user:]password@]host[:port][/database], or the seeds of a cluster: redis://host:port,host:port?cluster=1')
                    ->defaultNull()
                ->end()
                ->scalarNode('client')
                    ->info('The id of a \Redis or \RedisCluster service without a key prefix, in place of "dsn"')
                    ->defaultNull()
                ->end()
                ->scalarNode('subscriber_dsn')
                    ->info('The server a waiter listens on for a lock\'s release, on a connection of its own; by default the server of "dsn", the first seed of a cluster; with "client" and none, waiters poll the lock')
                    ->defaultNull()
                ->end()
                ->scalarNode('prefix')
                    ->info('The prefix of every key, without braces')
                    ->defaultValue('session')
                    // an empty one is refused when the extension loads, since
                    // cannotBeEmpty() would refuse an environment variable here
                    ->validate()
                        // the braces around the id make every key of a session hash to one slot
                        ->ifTrue(static fn (mixed $prefix): bool => !\is_string($prefix) || false !== strpbrk($prefix, '{}'))
                        ->thenInvalid('"prefix" must be a string without braces, %s given.')
                    ->end()
                ->end()
                ->integerNode('lifetime')
                    ->info('Seconds a session lives after its last write or touch; by default framework.session.gc_maxlifetime, else 1440')
                    ->defaultNull()
                    ->min(1)
                ->end()
                ->arrayNode('lock')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('lifetime')
                            ->info('Milliseconds a value lock lives when its holder never gives it back')
                            ->defaultValue(5_000)
                            ->min(1)
                        ->end()
                        ->integerNode('wait')
                            ->info('Milliseconds a request waits at most for another one\'s lock; getLocked() throws when it is still held then')
                            ->defaultValue(10_000)
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('logger_channel')
                    ->info('The Monolog channel the store and the storage log to; by default the "logger" service')
                    ->defaultNull()
                ->end()
                ->arrayNode('index')
                    ->info('A RediSearch index of the sessions, to find them by the values they hold; made by the first search when it is missing, if the Redis user may, and before traffic by realtime-session:index:create')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('name')
                            ->info('What the index\'s name begins with, unique on the server; by default "<prefix>:index"')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('fields')
                            ->info('The fields a query reads, by the names it calls them: an attribute\'s value by its "path", or "created" and "last_used" without one')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->arrayPrototype()
                                ->children()
                                    ->variableNode('path')
                                        ->info('An attribute\'s name, or a list of keys from an attribute down to a value inside it')
                                        ->defaultNull()
                                    ->end()
                                    ->enumNode('type')
                                        ->info('tag: matched whole and case-sensitively; text: by its words; numeric: by range. By default tag, and numeric for "created" and "last_used"')
                                        ->values([IndexField::TAG, IndexField::TEXT, IndexField::NUMERIC])
                                        ->defaultNull()
                                    ->end()
                                    ->booleanNode('sortable')
                                        ->info('Keeps the value for sorting by it')
                                        ->defaultFalse()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{dsn: ?string, client: ?string, subscriber_dsn: ?string, prefix: string, lifetime: ?int, lock: array{lifetime: int, wait: int}, logger_channel: ?string, index: array{enabled: bool, name: scalar|null, fields: array<string, array{path: mixed, type: ?string, sortable: bool}>}} $config the DSNs carry passwords
     */
    public function loadExtension(#[\SensitiveParameter] array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ('' === $config['prefix']) {
            throw new InvalidConfigurationException('The path "realtime_session.prefix" cannot contain an empty value.');
        }

        $services = $container->services();

        if (null !== $config['dsn']) {
            $services->set('realtime_session.client', \Redis::class)
                ->factory([RedisConnector::class, 'connect'])
                ->args([$config['dsn']]);
        } else {
            $services->alias('realtime_session.client', (string) $config['client']);
        }

        $subscriberDsn = $config['subscriber_dsn'] ?? $config['dsn'];

        if (null !== $subscriberDsn) {
            // opens a new connection for each wait, which closes it
            $services->set('realtime_session.subscriber_factory', \Closure::class)
                ->factory([RedisConnector::class, 'subscriberFactory'])
                ->args([$subscriberDsn]);
        }

        $store = $services->set('realtime_session.store', RedisJsonSessionStore::class)
            // a store is one holder of locks, so every storage gets its own
            ->share(false)
            ->args([
                '$redis' => service('realtime_session.client'),
                '$prefix' => $config['prefix'],
                // set from framework.session when null
                '$lifetime' => $config['lifetime'],
                '$lockTtlMs' => $config['lock']['lifetime'],
                '$lockWaitMs' => $config['lock']['wait'],
                '$subscriberFactory' => null === $subscriberDsn ? null : service('realtime_session.subscriber_factory'),
                '$logger' => service('logger')->nullOnInvalid(),
                '$converters' => tagged_iterator(self::CONVERTER_TAG),
            ]);
        $services->alias(SessionStoreInterface::class, 'realtime_session.store');

        // every service that implements the interface is a converter, with or
        // without autowiring
        $builder->registerForAutoconfiguration(ConverterInterface::class)->addTag(self::CONVERTER_TAG);

        // the error a failed login leaves in the session; after the
        // application's own converters, so one of those may replace it
        if (class_exists(AuthenticationException::class)) {
            $services->set('realtime_session.converter.authentication_exception', AuthenticationExceptionConverter::class)
                ->tag(self::CONVERTER_TAG, ['priority' => -100]);
        }

        $storageFactory = $services->set('realtime_session.storage_factory', RealtimeSessionStorageFactory::class)
            ->args([
                '$store' => service_closure('realtime_session.store'),
                // both set from framework.session
                '$name' => 'PHPSESSID',
                '$cookieLifetime' => 0,
                '$logger' => service('logger')->nullOnInvalid(),
            ]);

        if (null !== $config['logger_channel']) {
            $store->tag('monolog.logger', ['channel' => $config['logger_channel']]);
            $storageFactory->tag('monolog.logger', ['channel' => $config['logger_channel']]);
        }

        $services->set('realtime_session.session_factory', RealtimeSessionFactory::class)
            ->args([
                service('request_stack'),
                service('session.storage.factory'),
                [service('session_listener'), 'onSessionUsage'],
            ]);

        $services->set('realtime_session.session_listener', RealtimeSessionListener::class)
            ->args([
                '$container' => service_locator([
                    'session_factory' => service('session.factory')->ignoreOnInvalid(),
                    'logger' => service('logger')->ignoreOnInvalid(),
                    'session_collector' => service('data_collector.request.session_collector')->ignoreOnInvalid(),
                    'request_stack' => service('request_stack')->ignoreOnInvalid(),
                ]),
                '$debug' => param('kernel.debug'),
                // set from framework.session
                '$sessionOptions' => [],
            ])
            ->tag('kernel.event_subscriber')
            ->tag('kernel.reset', ['method' => 'reset']);

        if (class_exists(Command::class)) {
            $services->set('realtime_session.command.load_functions', LoadFunctionsCommand::class)
                ->args([service_closure('realtime_session.store')])
                ->tag('console.command');
            $services->set('realtime_session.command.prune_functions', PruneFunctionsCommand::class)
                ->args([service_closure('realtime_session.store')])
                ->tag('console.command');
        }

        if ($config['index']['enabled']) {
            self::loadIndex($config['index'], $config['prefix'], $services);
        }
    }

    /**
     * The index and its commands, there only when the index is enabled.
     *
     * @param array{name: scalar|null, fields: array<string, array{path: mixed, type: ?string, sortable: bool}>} $config
     * @param string                                                                                             $prefix the store's
     */
    private static function loadIndex(array $config, string $prefix, ServicesConfigurator $services): void
    {
        if ([] === $config['fields']) {
            throw new InvalidConfigurationException('The path "realtime_session.index.fields" must name at least one field when the index is enabled.');
        }

        // each refused here rather than when the index is first used
        try {
            SessionIndex::checkPrefix($prefix);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidConfigurationException(\sprintf('The path "realtime_session.prefix" is refused: %s', $e->getMessage()), 0, $e);
        }

        $indexName = $config['name'];

        if (null !== $indexName) {
            try {
                // a value of another type as an empty one
                SessionIndex::checkName(\is_string($indexName) ? $indexName : '');
            } catch (\InvalidArgumentException $e) {
                throw new InvalidConfigurationException(\sprintf('The path "realtime_session.index.name" is refused: %s', $e->getMessage()), 0, $e);
            }
        } else {
            try {
                // the name the index takes from the prefix without one
                SessionIndex::checkName($prefix.':index');
            } catch (\InvalidArgumentException $e) {
                throw new InvalidConfigurationException(\sprintf('The path "realtime_session.prefix" makes the session index\'s name, which is refused: %s Set "realtime_session.index.name" to name it otherwise.', $e->getMessage()), 0, $e);
            }
        }

        $fields = [];

        foreach ($config['fields'] as $name => $field) {
            $name = (string) $name;
            $at = \sprintf('realtime_session.index.fields.%s', $name);

            if (1 !== preg_match(SessionIndex::FIELD_NAME, $name)) {
                throw new InvalidConfigurationException(\sprintf('The name of the field "%s" must be a letter followed by up to 63 letters, digits or underscores.', $at));
            }

            if (null === $field['path']) {
                $factory = match ($name) {
                    IndexField::CREATED => 'created',
                    IndexField::LAST_USED => 'lastUsed',
                    default => throw new InvalidConfigurationException(\sprintf('The field "%s" needs a "path"; only "created" and "last_used" read the session\'s metadata.', $at)),
                };

                if (null !== $field['type'] && IndexField::NUMERIC !== $field['type']) {
                    throw new InvalidConfigurationException(\sprintf('The field "%s" holds a time in seconds: its type is numeric, "%s" given.', $at, $field['type']));
                }

                $arguments = [$field['sortable']];
            } else {
                $factory = $field['type'] ?? IndexField::TAG;
                $path = self::indexPath($field['path'], $at);
                $arguments = [$path, $field['sortable']];
            }

            $fields[$name] = inline_service(IndexField::class)
                ->factory([IndexField::class, $factory])
                ->args($arguments);
        }

        $services->set('realtime_session.index', SessionIndex::class)
            ->args([
                '$store' => service('realtime_session.store'),
                '$fields' => $fields,
                '$name' => $indexName,
            ]);
        $services->alias(SessionIndex::class, 'realtime_session.index');

        if (class_exists(Command::class)) {
            foreach (['create' => CreateIndexCommand::class, 'drop' => DropIndexCommand::class, 'status' => IndexStatusCommand::class] as $name => $class) {
                $services->set('realtime_session.command.index_'.$name, $class)
                    ->args([service_closure('realtime_session.index')])
                    ->tag('console.command');
            }
        }
    }

    /**
     * A field's path as IndexField takes it, refused here rather than when
     * the index is first used.
     *
     * @return string|list<string>
     */
    private static function indexPath(mixed $path, string $at): string|array
    {
        $refused = \sprintf('The "path" of the field "%s" must be an attribute\'s name or a non-empty list of keys.', $at);

        if (\is_array($path) && array_is_list($path) && [] !== $path) {
            $segments = [];

            foreach ($path as $segment) {
                if (!\is_string($segment) && !\is_int($segment)) {
                    throw new InvalidConfigurationException($refused);
                }

                $segments[] = (string) $segment;
            }

            $path = $segments;
        } elseif (!\is_string($path) || '' === $path) {
            throw new InvalidConfigurationException($refused);
        }

        try {
            // the checks of every path, from the configuration or not
            IndexField::tag($path);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidConfigurationException(\sprintf('The "path" of the field "%s" is refused: %s', $at, $e->getMessage()), 0, $e);
        }

        return $path;
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // ahead of the passes that collect the tags of the listener
        $container->addCompilerPass(new RealtimeSessionPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 0);
    }
}
