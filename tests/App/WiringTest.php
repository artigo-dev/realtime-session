<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Bundle\RealtimeSessionBundle;
use Artigo\Session\Bundle\Redis\RedisConnector;
use Artigo\Session\Converter\AuthenticationExceptionConverter;
use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\UnstorableValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The bundle puts its session layer in place of the framework's, with the
 * framework's test mode on and off, and whichever bundle is registered
 * first.
 */
final class WiringTest extends AppTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function variants(): iterable
    {
        yield 'framework.test on' => ['test'];
        yield 'framework.test off' => ['prod'];
        yield 'bundle registered first' => ['first'];
    }

    #[DataProvider('variants')]
    public function testTheFrameworksSessionServicesNameTheBundles(string $variant): void
    {
        $container = (new Kernel($variant, true))->processedContainer();

        self::assertSame('realtime_session.session_factory', (string) $container->getAlias('session.factory'));
        self::assertSame('realtime_session.storage_factory', (string) $container->getAlias('session.storage.factory'));
        self::assertSame('realtime_session.session_listener', (string) $container->getAlias('session_listener'));
        self::assertFalse($container->has('test.session.listener'), 'Symfony\'s listener of the test mode is gone');
        self::assertFalse($container->has('console.command.session_clear'), 'there is no PHP session to clear');

        $listener = $container->getDefinition('realtime_session.session_listener');
        self::assertSame(RealtimeSessionListener::class, $listener->getClass());
        self::assertTrue($listener->hasTag('kernel.event_subscriber'));
        self::assertSame([['method' => 'reset']], $listener->getTag('kernel.reset'), 'a worker gives back the locks of a request');
        self::assertArrayHasKey('realtime_session.session_listener', $container->findTaggedServiceIds('kernel.reset'));

        foreach (array_keys($container->findTaggedServiceIds('kernel.event_subscriber')) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
            self::assertFalse(\is_string($class) && is_a($class, AbstractSessionListener::class, true), $id.' is one of Symfony\'s session listeners');
        }

        $factory = $container->getDefinition('realtime_session.session_factory');
        self::assertSame(RealtimeSessionFactory::class, $factory->getClass());
        $reporter = $factory->getArgument(2);
        self::assertIsArray($reporter);
        self::assertInstanceOf(Reference::class, $reporter[0]);
        self::assertSame('realtime_session.session_listener', (string) $reporter[0]);
        self::assertSame('onSessionUsage', $reporter[1]);

        $storageFactory = $container->getDefinition('realtime_session.storage_factory');
        self::assertSame(RealtimeSessionStorageFactory::class, $storageFactory->getClass());
        self::assertSame('RTSESSID', self::argument($storageFactory, '$name', 1));
        self::assertFalse($container->getDefinition('realtime_session.store')->isShared(), 'a store for each storage');

        $options = self::argument($listener, '$sessionOptions', 2);
        self::assertIsArray($options);
        self::assertSame('RTSESSID', $options['name'] ?? null);
        self::assertSame('auto', $options['cookie_secure'] ?? null);
        self::assertSame('lax', $options['cookie_samesite'] ?? null);
        self::assertTrue($options['cookie_httponly'] ?? null);
    }

    #[DataProvider('variants')]
    public function testOnlyTheBundlesListenerHandlesTheSession(string $variant): void
    {
        $kernel = new Kernel($variant, false);
        $kernel->boot();

        try {
            $dispatcher = $kernel->getContainer()->get('event_dispatcher');
            self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

            foreach ([KernelEvents::REQUEST => 128, KernelEvents::RESPONSE => -1000] as $event => $priority) {
                $ours = [];

                foreach ($dispatcher->getListeners($event) as $listener) {
                    $object = \is_array($listener) ? $listener[0] : $listener;
                    self::assertNotInstanceOf(AbstractSessionListener::class, $object, 'Symfony\'s listener is not subscribed');

                    if ($object instanceof RealtimeSessionListener) {
                        $ours[] = $dispatcher->getListenerPriority($event, $listener);
                    }
                }

                self::assertSame([$priority], $ours, $event);
            }
        } finally {
            $kernel->shutdown();
        }
    }

    public function testEverySessionHasAStoreOfItsOwn(): void
    {
        self::bootKernel();
        $factory = self::getContainer()->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $factory);

        $first = $factory->createSession();
        $second = $factory->createSession();

        self::assertInstanceOf(RealtimeSession::class, $first);
        self::assertInstanceOf(RealtimeSession::class, $second);
        self::assertNotSame($first->getStorage(), $second->getStorage());
        self::assertNotSame($first->getStorage()->getStore(), $second->getStorage()->getStore(), 'one holder of locks per session');
        self::assertSame($first->getStorage()->getStore(), $first->getStorage()->getStore());
    }

    public function testTheStoreLivesAsLongAsConfigured(): void
    {
        self::assertSame(600, self::storeLifetime(new Kernel('test', true)), 'realtime_session.lifetime');
        self::assertSame(900, self::storeLifetime(new Kernel('custom', true)), 'framework.session.gc_maxlifetime');
        self::assertSame(1440, self::storeLifetime(new Kernel('test', true, ['realtime_session' => ['lifetime' => null]])), 'PHP\'s default');
    }

    public function testTheStoreTakesItsSettings(): void
    {
        $container = (new Kernel('prod', true, ['realtime_session' => [
            'prefix' => 'app-sessions',
            'lock' => ['lifetime' => 1_234, 'wait' => 567],
            'logger_channel' => 'session',
            'subscriber_dsn' => 'redis://subscriber.test:6390',
        ]]))->processedContainer();

        $store = $container->getDefinition('realtime_session.store');
        self::assertSame('app-sessions', self::argument($store, '$prefix', 1));
        self::assertSame(1_234, self::argument($store, '$lockTtlMs', 4));
        self::assertSame(567, self::argument($store, '$lockWaitMs', 5));

        self::assertSubscriberFactory($container, 'redis://subscriber.test:6390');

        foreach (['realtime_session.store', 'realtime_session.storage_factory'] as $id) {
            self::assertSame([['channel' => 'session']], $container->getDefinition($id)->getTag('monolog.logger'), $id);
        }
    }

    /**
     * The application's converters come first, so one of them may take the
     * classes of the bundle's own.
     */
    #[DataProvider('variants')]
    public function testTheStoreIsGivenEveryConverterTheBundlesLast(string $variant): void
    {
        $container = (new Kernel($variant, true))->processedContainer();

        $converters = self::argument($container->getDefinition('realtime_session.store'), '$converters', 8);
        self::assertInstanceOf(IteratorArgument::class, $converters);
        self::assertSame(
            [IntervalConverter::class, 'realtime_session.converter.authentication_exception'],
            array_map(static fn (mixed $converter): string => $converter instanceof Reference ? (string) $converter : get_debug_type($converter), $converters->getValues()),
        );
        self::assertTrue($container->getDefinition(IntervalConverter::class)->hasTag(RealtimeSessionBundle::CONVERTER_TAG), 'by autoconfiguration');
        self::assertSame(AuthenticationExceptionConverter::class, $container->getDefinition('realtime_session.converter.authentication_exception')->getClass());
    }

    public function testAConverterOfTheApplicationServesTheStore(): void
    {
        self::bootKernel();
        $store = self::getContainer()->get('realtime_session.store');
        self::assertInstanceOf(RedisJsonSessionStore::class, $store);
        $id = bin2hex(random_bytes(16));

        $store->set($id, ['wait'], new \DateInterval('PT90M'));
        $store->set($id, ['ago'], (new \DateTimeImmutable('2026-07-08'))->diff(new \DateTimeImmutable('2026-07-06 21:00')));

        self::assertSame(['__class' => \DateInterval::class, 'spec' => 'P0Y0M0DT0H90M0S', 'invert' => false], $this->document($id)['wait'] ?? null);
        self::assertSame(['__class' => \DateInterval::class, 'spec' => 'P0Y0M1DT3H0M0S', 'invert' => true], $this->document($id)['ago'] ?? null);
        $read = $store->get($id, ['wait']);
        self::assertInstanceOf(\DateInterval::class, $read);
        self::assertSame(90, $read->i);
        $ago = $store->get($id, ['ago']);
        self::assertInstanceOf(\DateInterval::class, $ago);
        self::assertSame(['1', '3', 1], [$ago->format('%d'), $ago->format('%h'), $ago->invert]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function intervalsBelowZero(): iterable
    {
        yield 'minus three days' => ['-3 days'];
        yield 'a day ago' => ['1 day ago'];
    }

    /**
     * An interval with a field below zero has no spec: the converter refuses
     * it, so the write fails rather than store what would not read back.
     */
    #[DataProvider('intervalsBelowZero')]
    public function testAnIntervalWithAFieldBelowZeroIsRefused(string $text): void
    {
        self::bootKernel();
        $store = self::getContainer()->get('realtime_session.store');
        self::assertInstanceOf(RedisJsonSessionStore::class, $store);
        $id = bin2hex(random_bytes(16));
        $interval = \DateInterval::createFromDateString($text);
        self::assertInstanceOf(\DateInterval::class, $interval);

        try {
            $store->set($id, ['wait'], $interval);
            self::fail('the interval was stored');
        } catch (UnstorableValueException $e) {
            self::assertStringContainsString('has a field below zero', $e->getMessage());
        }

        self::assertNull($this->document($id));
    }

    /**
     * The converter the README shows is the one tested here.
     */
    public function testTheReadmesConverterIsTheOneTested(): void
    {
        $readme = str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__, 2).'/docs/values.md'));
        $class = strstr(str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/IntervalConverter.php')), 'final class IntervalConverter');
        self::assertIsString($class);

        self::assertStringContainsString("use Artigo\\Session\\ConverterInterface;\n\n".$class."```\n", $readme);
    }

    public function testWaitersListenOnTheServerOfTheDsnByDefault(): void
    {
        $container = (new Kernel('prod', true, ['realtime_session' => ['dsn' => 'redis://sessions.test:6390']]))->processedContainer();

        self::assertSubscriberFactory($container, 'redis://sessions.test:6390');
        self::assertSame(['redis://sessions.test:6390'], $container->getDefinition('realtime_session.client')->getArguments());
    }

    public function testTheMetadataBagReportsTheCookieLifetime(): void
    {
        self::bootKernel(['environment' => 'custom']);
        $factory = self::getContainer()->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $factory);

        self::assertSame(3_600, $factory->createSession()->getMetadataBag()->getLifetime(), 'framework.session.cookie_lifetime');
    }

    public function testAClientServiceServesTheSessionAndItsWaitersPoll(): void
    {
        $overrides = ['realtime_session' => ['dsn' => null, 'client' => 'app.redis']];
        $container = (new Kernel('prod', true, $overrides))->processedContainer();

        self::assertSame('app.redis', (string) $container->getAlias('realtime_session.client'));
        self::assertNull(self::argument($container->getDefinition('realtime_session.store'), '$subscriberFactory', 6), 'no server to listen on');
        self::assertFalse($container->has('realtime_session.subscriber_factory'));

        $kernel = new Kernel('prod', false, $overrides);

        try {
            $request = Request::create('/session/write?name=seen&value=yes');
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
        } finally {
            $kernel->shutdown();
        }

        $id = null;

        foreach ($response->headers->getCookies() as $cookie) {
            $id = self::COOKIE === $cookie->getName() ? $cookie->getValue() : $id;
        }

        self::assertIsString($id);
        self::assertSame('yes', $this->attributes($id)['seen'] ?? null, 'written through the client');
    }

    public function testWithoutFrameworkSessionTheStoreStaysAndTheSessionLayerGoes(): void
    {
        $container = (new Kernel('prod', true, [
            'framework' => ['session' => ['enabled' => false]],
            'security' => ['firewalls' => ['main' => ['stateless' => true]]],
        ]))->processedContainer();

        self::assertFalse($container->has('session.factory'));
        self::assertFalse($container->has('realtime_session.session_listener'));
        self::assertFalse($container->has('realtime_session.storage_factory'));
        self::assertTrue($container->hasDefinition('realtime_session.store'));
        self::assertTrue($container->hasDefinition('realtime_session.command.prune_functions'));
    }

    public function testTheConsoleHasTheFunctionCommandsAndNoSessionClear(): void
    {
        $application = new Application(new Kernel('prod', false));

        self::assertTrue($application->has('realtime-session:functions:load'));
        self::assertTrue($application->has('realtime-session:functions:prune'));
        self::assertFalse($application->has('session:clear'));
    }

    /**
     * The store is given a factory that opens a connection to the DSN for
     * each wait, rather than one connection for all of them.
     */
    private static function assertSubscriberFactory(ContainerBuilder $container, string $dsn): void
    {
        $subscriber = self::argument($container->getDefinition('realtime_session.store'), '$subscriberFactory', 6);
        self::assertInstanceOf(Reference::class, $subscriber);
        self::assertSame('realtime_session.subscriber_factory', (string) $subscriber);
        $factory = $container->getDefinition('realtime_session.subscriber_factory');
        self::assertSame(\Closure::class, $factory->getClass());
        self::assertSame([RedisConnector::class, 'subscriberFactory'], $factory->getFactory());
        self::assertSame([$dsn], $factory->getArguments(), 'waiters listen on the server named for them');
        self::assertFalse($container->has('realtime_session.subscriber'), 'no connection kept for every wait');
    }

    /**
     * An argument as configured ("$name"), as the compiler names it for a
     * call by name ("name"), or by its position.
     */
    private static function argument(Definition $definition, string $name, int $position): mixed
    {
        $arguments = $definition->getArguments();

        foreach ([$name, ltrim($name, '$'), $position] as $key) {
            if (\array_key_exists($key, $arguments)) {
                return $arguments[$key];
            }
        }

        return null;
    }

    private static function storeLifetime(Kernel $kernel): mixed
    {
        $container = $kernel->processedContainer();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        return self::argument($container->getDefinition('realtime_session.store'), '$lifetime', 2);
    }
}
