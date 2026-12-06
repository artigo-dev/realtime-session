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
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\SpyRedis;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authentication\ExposeSecurityLevel;

/**
 * The application the functional tests drive: the framework, security and
 * this bundle, with a form login, a user checker that locks one user out,
 * and a stateless firewall.
 *
 * The environment names a variant:
 *
 *     test      framework.test on, as WebTestCase runs it
 *     prod      framework.test off, as a server runs it
 *     profiler  test, with Twig and the web profiler
 *     custom    test, with other cookie options, a logger channel and the
 *               store lifetime taken from framework.session
 *     cluster   test, on the cluster of REDIS_CLUSTER_DSN
 *     first     test, with this bundle registered before the framework's
 *     held      test, with a lock lifetime of HELD_LOCK_MS, on the client
 *               "app.spy_redis", which a test can hold up before a command
 *     index     test, with the session index and the listener that writes
 *               the user's identifier at login, as the README configures them
 *
 * The Redis server and the key prefix come from the environment variables
 * RS_APP_DSN and RS_APP_PREFIX, so each test has keys of its own; the
 * service "app.redis" is a client of the same server, for a configuration by
 * client id, and "app.spy_redis" one that records and can hold up what it
 * sends, on the server of REDIS_DSN, the same one. The
 * container is compiled once per variant and run, into RS_APP_CACHE_DIR.
 * $overrides adds configuration of its own, for the tests of the bundle's
 * configuration, compiled apart.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public const USERS = ['alice' => 'alice-password', 'bob' => 'bob-password', TenantUserChecker::LOCKED => 'carol-password'];

    /**
     * The lock lifetime of the held variant, in milliseconds.
     */
    public const HELD_LOCK_MS = 300;

    /**
     * The index the README configures under "Finding sessions".
     */
    public const README_INDEX = ['fields' => ['user_id' => ['path' => 'user_id'], 'last_used' => ['sortable' => true]]];

    /**
     * @param array<string, array<mixed>> $overrides configuration per extension, merged over the variant's; a null
     *                                               leaves a key out
     */
    public function __construct(
        string $environment,
        bool $debug,
        private readonly array $overrides = [],
    ) {
        parent::__construct($environment, $debug);
    }

    public function registerBundles(): iterable
    {
        $bundles = [new FrameworkBundle(), new SecurityBundle()];

        if ('profiler' === $this->environment) {
            $bundles[] = new TwigBundle();
            $bundles[] = new WebProfilerBundle();
        }

        return 'first' === $this->environment ? [new RealtimeSessionBundle(), ...$bundles] : [...$bundles, new RealtimeSessionBundle()];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        $variant = $this->environment.($this->debug ? '-debug' : '');

        if ([] !== $this->overrides) {
            $variant .= '-'.substr(sha1(serialize($this->overrides)), 0, 12);
        }

        return self::varDir().'/'.$variant;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getShareDir(): string
    {
        return $this->getCacheDir().'/share';
    }

    public function getLogDir(): string
    {
        return self::varDir().'/log';
    }

    /**
     * The container as the compiler passes leave it before services are
     * removed or inlined, so its definitions, aliases and tags can be read.
     */
    public function processedContainer(): ContainerBuilder
    {
        $this->initializeBundles();
        $container = $this->buildContainer();
        $passes = $container->getCompilerPassConfig();
        $passes->setRemovingPasses([]);
        $passes->setAfterRemovingPasses([]);
        $container->compile();

        return $container;
    }

    /**
     * Where the compiled containers of this run go.
     */
    public static function varDir(): string
    {
        $dir = getenv('RS_APP_CACHE_DIR');

        if (!\is_string($dir) || '' === $dir) {
            throw new \LogicException('RS_APP_CACHE_DIR is not set; tests/bootstrap.php sets it.');
        }

        return $dir;
    }

    private function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        $config = $this->variantConfig();

        foreach ($this->overrides as $extension => $override) {
            $config[$extension] = self::merge($config[$extension] ?? [], $override);
        }

        foreach ($config as $extension => $values) {
            $container->extension($extension, $values);
        }

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        $services->load('Artigo\\Session\\Tests\\App\\Controller\\', __DIR__.'/Controller/');
        $services->set(LockOnTerminateListener::class);
        $services->set(TenantUserChecker::class);
        // a converter of the application, without a tag of its own
        $services->set(IntervalConverter::class);
        // a logger the tests read; the framework adds its own only when
        // there is none
        $services->set('logger', MemoryLogger::class)->public();
        // a client of the application's own, for realtime_session.client
        $services->set('app.redis', \Redis::class)
            ->autowire(false)
            ->factory([RedisConnector::class, 'connect'])
            ->args(['%env(RS_APP_DSN)%']);
        // a client a test reaches, to hold up a request before a command
        $services->set('app.spy_redis', SpyRedis::class)
            ->public()
            ->autowire(false)
            ->factory([Connection::class, 'connect'])
            ->args([inline_service(SpyRedis::class)->autowire(false)]);

        if ('index' === $this->environment) {
            $services->set(StoreUserId::class);
        }
    }

    /**
     * Merges an override into a variant's configuration; a null in the
     * override leaves the key out.
     *
     * @param array<mixed> $config
     * @param array<mixed> $override
     *
     * @return array<mixed>
     */
    private static function merge(array $config, array $override): array
    {
        foreach ($override as $key => $value) {
            if (null === $value) {
                unset($config[$key]);
            } elseif (\is_array($value) && \is_array($config[$key] ?? null)) {
                $config[$key] = self::merge($config[$key], $value);
            } else {
                $config[$key] = $value;
            }
        }

        return $config;
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/Controller/', 'attribute');

        if ('profiler' === $this->environment) {
            $routes->import('@WebProfilerBundle/Resources/config/routing/profiler.php')->prefix('/_profiler');
        }
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function variantConfig(): array
    {
        $users = [];

        foreach (self::USERS as $name => $password) {
            $users[$name] = ['password' => $password, 'roles' => ['ROLE_USER']];
        }

        $config = [
            'framework' => [
                'secret' => 'not-a-secret',
                'test' => 'prod' !== $this->environment,
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'router' => ['utf8' => true],
                'session' => [
                    'enabled' => true,
                    'name' => 'RTSESSID',
                ],
                'csrf_protection' => [
                    'enabled' => true,
                    // tokens of these ids are checked against the request's
                    // origin, without the session
                    'stateless_token_ids' => ['newsletter'],
                ],
                'profiler' => ['enabled' => 'profiler' === $this->environment, 'collect' => true],
            ],
            'security' => [
                // an account status error reaches the login page as it is
                'expose_security_errors' => ExposeSecurityLevel::AccountStatus,
                'password_hashers' => [InMemoryUser::class => 'plaintext'],
                'providers' => ['users' => ['memory' => ['users' => $users]]],
                'firewalls' => [
                    'api' => ['pattern' => '^/api/', 'stateless' => true, 'provider' => 'users', 'http_basic' => []],
                    // shares the main firewall's token, and reads it on every
                    // request
                    'eager' => ['pattern' => '^/eager/', 'lazy' => false, 'context' => 'main', 'provider' => 'users'],
                    'main' => [
                        'lazy' => true,
                        'context' => 'main',
                        'provider' => 'users',
                        'user_checker' => TenantUserChecker::class,
                        'form_login' => ['login_path' => 'login', 'check_path' => 'login', 'enable_csrf' => true, 'default_target_path' => '/home'],
                        'logout' => ['path' => 'logout', 'target' => '/home'],
                    ],
                ],
                'access_control' => [['path' => '^/private', 'roles' => 'ROLE_USER']],
            ],
            'realtime_session' => [
                'dsn' => '%env(RS_APP_DSN)%',
                'prefix' => '%env(RS_APP_PREFIX)%',
                'lifetime' => 600,
                'lock' => ['lifetime' => 3_000, 'wait' => 6_000],
            ],
        ];

        if ('profiler' === $this->environment) {
            $config['twig'] = ['strict_variables' => true];
            $config['web_profiler'] = ['toolbar' => false];
        }

        if ('custom' === $this->environment) {
            $config['framework']['session'] = [
                'enabled' => true,
                'name' => 'CUSTOMSESS',
                'cookie_lifetime' => 3_600,
                'cookie_path' => '/',
                'cookie_domain' => 'localhost',
                'cookie_secure' => true,
                'cookie_httponly' => false,
                'cookie_samesite' => null,
                'gc_maxlifetime' => 900,
            ];
            unset($config['realtime_session']['lifetime']);
            $config['realtime_session']['logger_channel'] = 'session';
        }

        if ('cluster' === $this->environment) {
            $config['realtime_session']['dsn'] = '%env(RS_APP_CLUSTER_DSN)%';
        }

        if ('held' === $this->environment) {
            unset($config['realtime_session']['dsn']);
            $config['realtime_session']['client'] = 'app.spy_redis';
            $config['realtime_session']['lock'] = ['lifetime' => self::HELD_LOCK_MS, 'wait' => 2 * self::HELD_LOCK_MS];
        }

        if ('index' === $this->environment) {
            $config['realtime_session']['index'] = self::README_INDEX;
        }

        return $config;
    }
}
