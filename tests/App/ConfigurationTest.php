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
use Artigo\Session\Search\IndexField;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;

/**
 * The configurations the bundle refuses when the container is built, and
 * those the docs show, which it takes.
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
        yield 'an index without fields' => [
            ['realtime_session' => ['index' => ['enabled' => true]]],
            'The path "realtime_session.index.fields" must name at least one field when the index is enabled.',
        ];
        yield 'an index field without a path' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['type' => 'tag']]]]],
            'The field "realtime_session.index.fields.user" needs a "path"; only "created" and "last_used" read the session\'s metadata.',
        ];
        yield 'a time of the metadata as text' => [
            ['realtime_session' => ['index' => ['fields' => ['created' => ['type' => 'text']]]]],
            'The field "realtime_session.index.fields.created" holds a time in seconds: its type is numeric, "text" given.',
        ];
        yield 'an index field name a query cannot write' => [
            ['realtime_session' => ['index' => ['fields' => ['user-id' => ['path' => 'user_id']]]]],
            'The name of the field "realtime_session.index.fields.user-id" must be a letter followed by up to 63 letters, digits or underscores.',
        ];
        yield 'an index field path that is a map' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ['a' => 'b']]]]]],
            'The "path" of the field "realtime_session.index.fields.user" must be an attribute\'s name or a non-empty list of keys.',
        ];
        yield 'an empty index field path' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => '']]]]],
            'The "path" of the field "realtime_session.index.fields.user" must be an attribute\'s name or a non-empty list of keys.',
        ];
        yield 'an index field path with a key that is a boolean' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ['profile', true]]]]]],
            'The "path" of the field "realtime_session.index.fields.user" must be an attribute\'s name or a non-empty list of keys.',
        ];
        yield 'an index field path with a key that is a float' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ['profile', 1.5]]]]]],
            'The "path" of the field "realtime_session.index.fields.user" must be an attribute\'s name or a non-empty list of keys.',
        ];
        yield 'an index field path of a number' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => 42]]]]],
            'The "path" of the field "realtime_session.index.fields.user" must be an attribute\'s name or a non-empty list of keys.',
        ];
        yield 'an index field type there is not' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => 'user_id', 'type' => 'geo']]]]],
            'The value "geo" is not allowed for path "realtime_session.index.fields.user.type"',
        ];
        yield 'an index field path beginning with a space' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ' user_id']]]]],
            'The "path" of the field "realtime_session.index.fields.user" is refused: A key in the path of an index field must not begin with a space.',
        ];
        yield 'an index field path that is not UTF-8' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ['profile', "\xff"]]]]]],
            'The "path" of the field "realtime_session.index.fields.user" is refused: Every key in the path of an index field must be a non-empty UTF-8 string.',
        ];
        yield 'an empty key in an index field path' => [
            ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ['profile', '']]]]]],
            'The "path" of the field "realtime_session.index.fields.user" is refused: Every key in the path of an index field must be a non-empty UTF-8 string.',
        ];

        foreach (['a line feed' => "\n", 'a carriage return' => "\r", 'a NUL' => "\0"] as $what => $character) {
            yield 'an index field path with '.$what => [
                ['realtime_session' => ['index' => ['fields' => ['user' => ['path' => ['profile', 'user'.$character.'id']]]]]],
                'The "path" of the field "realtime_session.index.fields.user" is refused: A key in the path of an index field must not hold a line feed, a carriage return or a NUL.',
            ];
        }

        yield 'an index name with a space' => [
            ['realtime_session' => ['index' => ['name' => 'shop sessions', 'fields' => ['user' => ['path' => 'user_id']]]]],
            'The path "realtime_session.index.name" is refused: The name of the session index must be a UTF-8 string without spaces or control characters.',
        ];
        yield 'an index name that is no string' => [
            ['realtime_session' => ['index' => ['name' => true, 'fields' => ['user' => ['path' => 'user_id']]]]],
            'The path "realtime_session.index.name" is refused: The name of the session index must be a UTF-8 string without spaces or control characters.',
        ];

        // a name of the index's own does not help
        foreach (['a line feed' => "\n", 'a carriage return' => "\r", 'a NUL' => "\0"] as $what => $character) {
            yield 'a prefix with '.$what.' beside an index' => [
                ['realtime_session' => ['prefix' => 'shop'.$character.'x', 'index' => ['name' => 'shop', 'fields' => ['user' => ['path' => 'user_id']]]]],
                'The path "realtime_session.prefix" is refused: The session index cannot serve a store whose prefix holds a line feed, a carriage return or a NUL.',
            ];
        }

        yield 'a prefix the index takes no name from' => [
            ['realtime_session' => ['prefix' => 'my shop', 'index' => ['fields' => ['user' => ['path' => 'user_id']]]]],
            'The path "realtime_session.prefix" makes the session index\'s name, which is refused: The name of the session index must be a UTF-8 string without spaces or control characters. Set "realtime_session.index.name" to name it otherwise.',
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
     * A prefix the index takes no name from is taken beside an index of a
     * name of its own, and a prefix the index refuses is taken without one.
     */
    public function testAPrefixTheIndexCannotNameItselfByIsTakenOtherwise(): void
    {
        $named = (new Kernel('test', true, ['realtime_session' => ['prefix' => 'my shop', 'index' => ['name' => 'shop', 'fields' => ['user' => ['path' => 'user_id']]]]]))->processedContainer();
        self::assertSame(['my shop', 'shop'], [$named->getDefinition('realtime_session.store')->getArgument('prefix'), $named->getDefinition('realtime_session.index')->getArgument(2)]);

        $plain = (new Kernel('test', true, ['realtime_session' => ['prefix' => "shop\nx"]]))->processedContainer();
        self::assertSame("shop\nx", $plain->getDefinition('realtime_session.store')->getArgument('prefix'));
        self::assertFalse($plain->hasDefinition('realtime_session.index'));
    }

    /**
     * A key of digits in a path, an integer as YAML and PHP read it, is the
     * key of a map, as IndexField takes it.
     */
    public function testAnIntegerKeyInAFieldPathIsTaken(): void
    {
        $container = (new Kernel('test', true, ['realtime_session' => ['index' => ['fields' => ['shoes' => ['path' => ['cart', 7]]]]]]))->processedContainer();

        self::assertSame(['shoes' => ['tag', [['cart', '7'], false]]], self::indexFields($container));
    }

    /**
     * The configuration docs/configuration.md shows, read from the file: the
     * bundle takes it as written, each name one it knows and each value its
     * default, and its index field is the one its comments describe. "dsn" and "client" are left
     * to the test application, as one of them must be set.
     */
    public function testTheConfigurationOfTheDocsIsTheBundlesOwn(): void
    {
        $config = self::docYaml('docs/configuration.md', 'Configuration');
        self::assertSame(['realtime_session'], array_keys($config));
        $documented = $config['realtime_session'];
        self::assertIsArray($documented);
        self::assertArrayHasKey('dsn', $documented);
        self::assertArrayHasKey('client', $documented);
        self::assertSame([null, null], [$documented['dsn'], $documented['client']]);

        // the block as written, its nulls kept, read by the bundle's own
        // tree: a name the bundle does not know is refused
        $extension = (new RealtimeSessionBundle())->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);
        $processor = new Processor();
        $server = ['dsn' => 'redis://127.0.0.1:1'];
        $asWritten = self::byKey($processor->processConfiguration($configuration, [$server + $documented]));
        $byDefault = self::byKey($processor->processConfiguration($configuration, [$server + ['index' => $documented['index'] ?? null]]));
        self::assertSame($byDefault, $asWritten, 'every value is the default');

        unset($documented['dsn'], $documented['client']);
        self::assertIsArray($documented['index'] ?? null);

        // a null leaves the test application's value out, for the default;
        // what the docs leave unset is left unset
        $unset = ['prefix' => null, 'lifetime' => null, 'lock' => null];
        $taken = (new Kernel('test', true, ['realtime_session' => $documented + $unset]))->processedContainer();
        $defaults = (new Kernel('test', true, ['realtime_session' => ['index' => $documented['index']] + $unset]))->processedContainer();

        $store = $taken->getDefinition('realtime_session.store');
        $default = $defaults->getDefinition('realtime_session.store');

        foreach (['prefix', 'lifetime', 'lockTtlMs', 'lockWaitMs'] as $argument) {
            self::assertSame($default->getArgument($argument), $store->getArgument($argument), $argument.' as the default');
        }

        self::assertSame(['session', 5_000, 10_000], [$store->getArgument('prefix'), $store->getArgument('lockTtlMs'), $store->getArgument('lockWaitMs')]);
        self::assertSame(['user_id' => ['tag', ['user_id', false]], 'last_used' => ['lastUsed', [true]]], self::indexFields($taken));
        self::assertNull($taken->getDefinition('realtime_session.index')->getArgument(2));
    }

    /**
     * The fields docs/search.md shows under "Fields", read from the file:
     * the bundle takes them, each as its comment describes it.
     */
    public function testTheFieldsOfTheSearchDocsAreTaken(): void
    {
        $config = self::docYaml('docs/search.md', 'Fields');
        self::assertSame(['realtime_session'], array_keys($config));
        $documented = $config['realtime_session'];
        self::assertIsArray($documented);
        self::assertSame(['index'], array_keys($documented));

        $container = (new Kernel('test', true, ['realtime_session' => $documented]))->processedContainer();

        self::assertSame([
            'user_id' => ['tag', ['user_id', false]],
            'name' => ['text', [['profile', 'name'], false]],
            'amount' => ['numeric', [['price', 'amount'], true]],
            'created' => ['created', [false]],
            'last_used' => ['lastUsed', [true]],
        ], self::indexFields($container));
        self::assertNull($container->getDefinition('realtime_session.index')->getArgument(2));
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

    /**
     * A processed configuration with its keys sorted at every level: the
     * processor puts the values given before the defaults it adds.
     *
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    private static function byKey(array $config): array
    {
        ksort($config);

        return array_map(static fn (mixed $value): mixed => \is_array($value) ? self::byKey($value) : $value, $config);
    }

    /**
     * Each field of the index service: the IndexField factory that makes it
     * and the arguments it takes.
     *
     * @return array<string, array{string, array<mixed>}>
     */
    private static function indexFields(ContainerBuilder $container): array
    {
        $fields = $container->getDefinition('realtime_session.index')->getArgument(1);
        self::assertIsArray($fields);
        $made = [];

        foreach ($fields as $name => $field) {
            self::assertInstanceOf(Definition::class, $field);
            $factory = $field->getFactory();
            self::assertIsArray($factory);
            self::assertSame(IndexField::class, $factory[0]);
            self::assertIsString($factory[1]);
            $made[(string) $name] = [$factory[1], $field->getArguments()];
        }

        return $made;
    }

    /**
     * The YAML block of a section of a doc. It reads the part of YAML the
     * docs write, maps by indentation and in braces, lists in brackets and
     * plain or single-quoted scalars, and fails on anything else rather than
     * read it otherwise.
     *
     * @return array<string, mixed>
     */
    private static function docYaml(string $file, string $section): array
    {
        $doc = str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__, 2).'/'.$file));
        $found = preg_match('/^## '.preg_quote($section, '/').'\n.*?^```yaml\n(.*?)^```$/ms', $doc, $block);
        self::assertSame(1, $found, $file.' has the section and its configuration');
        $lines = [];

        foreach (explode("\n", $block[1]) as $line) {
            $text = trim($line);

            // a comment says what a value is for, and holds none
            if ('' !== $text && !str_starts_with($text, '#')) {
                $lines[] = [\strlen($line) - \strlen(ltrim($line, ' ')), $text];
            }
        }

        $at = 0;
        $read = self::yamlMap($lines, $at, 0);
        self::assertCount($at, $lines, 'every line is read');

        return $read;
    }

    /**
     * The map of the lines from $at on that are indented by $indent.
     *
     * @param list<array{int, string}> $lines
     *
     * @return array<string, mixed>
     */
    private static function yamlMap(array $lines, int &$at, int $indent): array
    {
        $map = [];

        while (isset($lines[$at]) && $lines[$at][0] >= $indent) {
            [$depth, $text] = $lines[$at];
            self::assertSame($indent, $depth, 'indented as its map: '.$text);

            if (1 !== preg_match('/^([A-Za-z_][A-Za-z0-9_]*):(?: (.+))?$/', $text, $entry)) {
                self::fail('a key and its value: '.$text);
            }

            ++$at;
            $map[$entry[1]] = isset($entry[2]) ? self::yamlValue($entry[2]) : self::yamlMap($lines, $at, $indent + 4);
        }

        return $map;
    }

    private static function yamlValue(string $text): mixed
    {
        if (str_starts_with($text, '{') || str_starts_with($text, '[')) {
            self::assertSame(str_starts_with($text, '{') ? '}' : ']', substr($text, -1), 'a closed brace: '.$text);
            $inner = trim(substr($text, 1, -1));
            $items = [];
            $item = '';
            $depth = 0;

            // the items at the top, split at their commas
            foreach ('' === $inner ? [] : str_split($inner.',') as $character) {
                $depth += match ($character) {
                    '{', '[' => 1,
                    '}', ']' => -1,
                    default => 0,
                };

                if (',' === $character && 0 === $depth) {
                    $items[] = trim($item);
                    $item = '';
                } else {
                    $item .= $character;
                }
            }

            if (str_starts_with($text, '[')) {
                return array_map(self::yamlValue(...), $items);
            }

            $map = [];

            foreach ($items as $pair) {
                if (1 !== preg_match('/^([A-Za-z_][A-Za-z0-9_]*): (.+)$/', $pair, $entry)) {
                    self::fail('a key and its value: '.$pair);
                }

                $map[$entry[1]] = self::yamlValue($entry[2]);
            }

            return $map;
        }

        return match (true) {
            '~' === $text, 'null' === $text => null,
            'true' === $text => true,
            'false' === $text => false,
            1 === preg_match('/^-?[0-9]+\z/', $text) => (int) $text,
            1 === preg_match("/^'((?:[^']|'')*)'\\z/", $text, $quoted) => str_replace("''", "'", $quoted[1]),
            1 === preg_match('/^[A-Za-z_][A-Za-z0-9_.\-]*\z/', $text) => $text,
            default => self::fail('a value this test does not read: '.$text),
        };
    }
}
