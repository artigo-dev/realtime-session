<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * The configurations the bundle refuses, when the container is built.
 */
final class ConfigurationTest extends AppTestCase
{
    /**
     * @return iterable<string, array{array<string, array<mixed>>, string}>
     */
    public static function refused(): iterable
    {
        yield 'a native session handler' => [
            ['framework' => ['session' => ['handler_id' => 'session.handler.native_file']]],
            '"framework.session.handler_id" and "framework.session.save_path", which set up PHP\'s session handler, must be left unset',
        ];
        yield 'a save path, which sets up the file handler' => [
            ['framework' => ['session' => ['save_path' => '%kernel.cache_dir%/sessions']]],
            '"framework.session.handler_id" and "framework.session.save_path", which set up PHP\'s session handler, must be left unset',
        ];
        yield 'a handler by DSN' => [
            ['framework' => ['session' => ['handler_id' => 'redis://127.0.0.1:6395']]],
            '"framework.session.handler_id" and "framework.session.save_path", which set up PHP\'s session handler, must be left unset',
        ];
        yield 'another storage' => [
            ['framework' => ['session' => ['storage_factory_id' => 'session.storage.factory.php_bridge']]],
            '"framework.session.storage_factory_id" must be left unset, "session.storage.factory.php_bridge" given',
        ];
        yield 'both a DSN and a client' => [
            ['realtime_session' => ['client' => 'some_redis']],
            'Set either "dsn" or "client".',
        ];
        yield 'neither a DSN nor a client' => [
            ['realtime_session' => ['dsn' => null]],
            'Set either "dsn" or "client".',
        ];
        yield 'braces in the prefix' => [
            ['realtime_session' => ['prefix' => 'app:{x}']],
            '"prefix" must be a string without braces, "app:{x}" given.',
        ];
        yield 'an empty prefix' => [
            ['realtime_session' => ['prefix' => '']],
            'The path "realtime_session.prefix" cannot contain an empty value.',
        ];
        yield 'a list of allowed classes, an option there is not' => [
            ['realtime_session' => ['allowed_classes' => [\DateTimeImmutable::class]]],
            'Unrecognized option "allowed_classes" under "realtime_session"',
        ];
        yield 'a lock that never lives' => [
            ['realtime_session' => ['lock' => ['lifetime' => 0]]],
            'The value 0 is too small for path "realtime_session.lock.lifetime"',
        ];
        yield 'a session that never lives' => [
            ['realtime_session' => ['lifetime' => 0]],
            'The value 0 is too small for path "realtime_session.lifetime"',
        ];
    }

    /**
     * @param array<string, array<mixed>> $overrides
     */
    #[DataProvider('refused')]
    public function testTheConfigurationIsRefused(array $overrides, string $message): void
    {
        $kernel = new Kernel('test', true, $overrides);

        try {
            $kernel->processedContainer();
            self::fail('The configuration was taken.');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * A trace keeps the arguments of each call where the configuration asks
     * for them: the bundle's configuration, which holds the DSNs, is left out.
     */
    public function testNoTraceOfARefusalCarriesThePassword(): void
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $kernel = new Kernel('test', true, ['realtime_session' => ['dsn' => 'redis://app:do-not-show@127.0.0.1:9', 'prefix' => '']]);

        try {
            $kernel->processedContainer();
            self::fail('The configuration was taken.');
        } catch (InvalidConfigurationException $e) {
            $frames = array_filter($e->getTrace(), static fn (array $frame): bool => 'loadExtension' === $frame['function']);
            self::assertNotSame([], $frames, 'the bundle refused it');

            foreach ($frames as $frame) {
                self::assertArrayHasKey('args', $frame, 'the trace keeps the arguments');
                self::assertStringNotContainsString('do-not-show', print_r($frame['args'][0] ?? null, true));
            }
        } finally {
            ini_set('zend.exception_ignore_args', false === $ignoreArgs ? '1' : $ignoreArgs);
        }
    }
}
