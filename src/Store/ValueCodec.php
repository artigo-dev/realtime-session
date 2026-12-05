<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Store;

use Artigo\Session\ConverterInterface;
use Artigo\Session\StorableInterface;

/**
 * Turns a PHP value into what a session document holds, and back.
 *
 * Scalars, lists and maps are JSON. An object is a map of its fields under
 * the key "__class", which holds its class name:
 *
 *     {"__class": "App\\Money", "amount": 100, "currency": "EUR"}
 *     {"__class": "DateTimeImmutable", "time": "2026-07-06T12:00:00.000000+02:00", "timezone": "Europe/Vienna"}
 *     {"__class": "App\\Suit", "case": "Hearts"}
 *
 * An object is stored through StorableInterface, else through the converter
 * of its class, else as a date or an enum case. On read a map with "__class"
 * is rebuilt, innermost first, only when the name is a string naming a class
 * that one of those rebuilds, and the rebuild returns an object of that class
 * without throwing, or for a converter an object of another class the same
 * converter handles; otherwise it reads back as the map it is stored as. An
 * anonymous class a converter handles is stored under the name of its parent
 * when the same converter handles that one.
 *
 * Three kinds are stored as data, one way, without a class name, and read
 * back as that data: a stdClass as the array of its properties, an
 * ArrayObject as the array of its entries, and a JsonSerializable object as
 * what jsonSerialize() returns, or as the array of its public properties
 * when that is the object itself, as json_encode() writes it. Such an array
 * is stored as any other: a JSON list when it is empty or its keys are 0, 1,
 * ..., else a JSON object. The values inside follow the same rules. Any
 * other object is refused.
 *
 * "__class" marks objects only: a key or path segment of underscores, at
 * least two, followed by "class" gets one more underscore when written and
 * loses it when read, so an application's own "__class" is stored as
 * "___class". That is one to one, and a value read and written back is
 * stored as it was.
 *
 * JSON cannot hold a string that is not UTF-8 or a float such as INF. Such a
 * value is a leaf, a string that begins with LEAF_MARKER and its type:
 *
 *     s:<base64 of the bytes>    a string; also one that begins with the marker
 *     d:INF, d:-INF, d:NAN       a float
 *
 * A leaf of any other shape reads back as the string it is, and builds
 * nothing. A map with a key that is not UTF-8, which a JSON object cannot
 * hold, is refused. Nothing is ever unserialized: unserialize() builds enum
 * cases, and asks the autoloader for their names, even with allowed_classes
 * set to false.
 *
 * @internal
 */
final class ValueCodec
{
    /**
     * The key of a map that names the class of the object it stores.
     */
    public const CLASS_KEY = '__class';

    private const LEAF_STRING = 's:';

    private const LEAF_FLOAT = 'd:';

    /**
     * A date's time: ISO 8601 with microseconds, the year expanded past 9999
     * and before 1.
     */
    private const DATE_FORMAT = 'x-m-d\TH:i:s.uP';

    /**
     * A class name as PHP spells one, without a leading backslash. A stored
     * name of any other shape never reaches an autoloader, so it cannot name
     * a path.
     */
    private const CLASS_NAME = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)*+\z/';

    private const STORABLE = 'storable';

    private const CONVERTED = 'converted';

    private const DATE = 'date';

    private const ENUM = 'enum';

    /**
     * The converter of exactly a class, by its lower-case name.
     *
     * @var array<string, ConverterInterface>
     */
    private array $exact = [];

    /**
     * The converter of a class and its subclasses, by its lower-case name.
     *
     * @var array<string, ConverterInterface>
     */
    private array $bases = [];

    /**
     * The converter found for a class, false for none.
     *
     * @var array<string, ConverterInterface|false>
     */
    private array $converters = [];

    /**
     * How a stored name is rebuilt, false when it is not.
     *
     * @var array<string, self::STORABLE|self::CONVERTED|self::DATE|self::ENUM|false>
     */
    private array $kinds = [];

    /**
     * @param iterable<mixed> $converters
     *
     * @throws \InvalidArgumentException for anything but converters, and for classes they name in a way no class is named
     */
    public function __construct(iterable $converters = [])
    {
        foreach ($converters as $converter) {
            if (!$converter instanceof ConverterInterface) {
                throw new \InvalidArgumentException(\sprintf('A converter must implement "%s", "%s" given.', ConverterInterface::class, get_debug_type($converter)));
            }

            foreach ($converter->getClasses() as $class => $subclasses) {
                // a key PHP made an integer is no class name either
                $class = (string) $class;

                if (1 !== preg_match(self::CLASS_NAME, $class)) {
                    throw new \InvalidArgumentException(\sprintf('The converter "%s" must name classes as PHP spells them, "%s" given.', $converter::class, $class));
                }

                $key = strtolower($class);
                $this->exact[$key] ??= $converter;

                if ($subclasses) {
                    $this->bases[$key] ??= $converter;
                }
            }
        }
    }

    /**
     * Whether a key or a path segment is one of those escaped: underscores,
     * at least two, then "class".
     */
    public static function isClassKey(string $key): bool
    {
        return str_ends_with($key, self::CLASS_KEY) && strspn($key, '_') === \strlen($key) - 5;
    }

    /**
     * A key or a path segment as the document holds it.
     */
    public static function escape(int|string $key): int|string
    {
        return \is_string($key) && self::isClassKey($key) ? '_'.$key : $key;
    }

    /**
     * A key of the document as it was written; "__class" itself stays.
     */
    public static function unescape(int|string $key): int|string
    {
        return \is_string($key) && self::CLASS_KEY !== $key && self::isClassKey($key) ? substr($key, 1) : $key;
    }

    /**
     * What the document holds for the value.
     *
     * @param list<string> $path where the value is written, for the messages
     *
     * @throws UnstorableValueException  for an object it cannot store, for one whose data uses "__class", and for a
     *                                   map with a key that is not UTF-8
     * @throws \InvalidArgumentException for a resource, and for a value nested past the document's limit
     */
    public function encode(mixed $value, array $path): mixed
    {
        return $this->encodeValue($value, $path, 0);
    }

    /**
     * The PHP value of what the document holds. Never throws: what it cannot
     * rebuild comes back as it is stored.
     */
    public function decode(mixed $value): mixed
    {
        if (\is_string($value)) {
            return str_starts_with($value, RedisJsonSessionStore::LEAF_MARKER) ? $this->decodeLeaf($value) : $value;
        }

        return \is_array($value) ? $this->decodeMap($value) : $value;
    }

    /**
     * The top-level values of a document by their names. The document itself
     * is never an object, whatever keys it has.
     *
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    public function decodeDocument(array $document): array
    {
        $values = [];

        foreach ($document as $key => $value) {
            $values[self::unescape($key)] = $this->decode($value);
        }

        return $values;
    }

    /**
     * @param list<string> $path
     */
    private function encodeValue(mixed $value, array $path, int $level): mixed
    {
        if (null === $value || \is_bool($value) || \is_int($value)) {
            return $value;
        }

        if (\is_string($value)) {
            // a string that begins with the marker is a leaf too, so a leaf read was written as one
            return mb_check_encoding($value, 'UTF-8') && !str_starts_with($value, RedisJsonSessionStore::LEAF_MARKER)
                ? $value
                : RedisJsonSessionStore::LEAF_MARKER.self::LEAF_STRING.base64_encode($value);
        }

        if (\is_float($value)) {
            return is_finite($value) ? $value : RedisJsonSessionStore::LEAF_MARKER.self::LEAF_FLOAT.(is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'));
        }

        if (!\is_array($value) && !\is_object($value)) {
            throw new \InvalidArgumentException(\sprintf('A value of type "%s" cannot be stored.', get_debug_type($value)));
        }

        // bounds the walk, through a reference to itself say; the store
        // checks the exact depth once the value is encoded
        if ($level > RedisJsonSessionStore::MAX_DEPTH) {
            throw new \InvalidArgumentException(\sprintf('The write would nest more than %d levels deep; a document holds %d.', RedisJsonSessionStore::MAX_DEPTH + 1, RedisJsonSessionStore::MAX_DEPTH));
        }

        if (\is_array($value)) {
            return $this->encodeMap($value, $path, $level, null);
        }

        return $this->encodeObject($value, $path, $level);
    }

    /**
     * A list or a map, with the class name first for an object.
     *
     * @param array<mixed> $map
     * @param list<string> $path
     *
     * @return array<mixed>
     *
     * @throws UnstorableValueException for a key that is not UTF-8
     */
    private function encodeMap(array $map, array $path, int $level, ?string $class): array
    {
        $encoded = null === $class ? [] : [self::CLASS_KEY => $class];

        foreach ($map as $key => $entry) {
            // checked before the value below it is encoded
            if (\is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                throw UnstorableValueException::forKey($path, $key);
            }

            $encoded[self::escape($key)] = $this->encodeValue($entry, [...$path, (string) $key], $level + 1);
        }

        return $encoded;
    }

    /**
     * An object as the document holds it: a map under the name it is rebuilt
     * by, or data that reads back as data.
     *
     * @param list<string> $path
     *
     * @throws UnstorableValueException
     */
    private function encodeObject(object $object, array $path, int $level): mixed
    {
        $class = $object::class;
        $named = 1 === preg_match(self::CLASS_NAME, $class);

        if ($object instanceof StorableInterface) {
            if (!$named) {
                throw self::anonymous($path, $class);
            }

            return $this->encodeFields($object->toSession(), $path, $level, $class);
        }

        if (null !== $converter = $this->converterFor($class)) {
            $name = $named ? $class : $this->namedParent($object, $converter);

            if (null === $name) {
                throw self::anonymous($path, $class);
            }

            try {
                $data = $converter->toSession($object);
            } catch (\InvalidArgumentException $e) {
                throw new UnstorableValueException($path, $class, $e->getMessage(), $e);
            }

            return $this->encodeFields($data, $path, $level, $name);
        }

        if ($object instanceof \DateTimeInterface) {
            if (!$named) {
                throw self::anonymous($path, $class);
            }

            // a subclass is stored as the date it extends
            return $this->encodeMap(self::dateData($object), $path, $level, $object instanceof \DateTimeImmutable ? \DateTimeImmutable::class : \DateTime::class);
        }

        if ($object instanceof \UnitEnum) {
            return $this->encodeMap(['case' => $object->name], $path, $level, $class);
        }

        // data from here on, read back as data: no class name is stored
        if ($object instanceof \stdClass) {
            return $this->encodeMap(get_object_vars($object), $path, $level, null);
        }

        if ($object instanceof \ArrayObject) {
            return $this->encodeMap($object->getArrayCopy(), $path, $level, null);
        }

        if ($object instanceof \JsonSerializable) {
            $data = $object->jsonSerialize();

            // json_encode() writes the public properties of an object that
            // answers itself
            if ($data === $object) {
                return $this->encodeMap(get_object_vars($object), $path, $level, null);
            }

            // an object answered counts a level, so objects that answer each
            // other end at the depth limit
            return $this->encodeValue($data, $path, \is_object($data) ? $level + 1 : $level);
        }

        throw $named ? new UnstorableValueException($path, $class) : self::anonymous($path, $class);
    }

    /**
     * The map of an object under its class name.
     *
     * @param array<mixed> $data
     * @param list<string> $path
     *
     * @return array<mixed>
     *
     * @throws UnstorableValueException
     */
    private function encodeFields(array $data, array $path, int $level, string $class): array
    {
        if (\array_key_exists(self::CLASS_KEY, $data)) {
            throw new UnstorableValueException($path, $class, 'its data uses the key "__class", which names the class of a stored object');
        }

        return $this->encodeMap($data, $path, $level, $class);
    }

    /**
     * The parent an object of an anonymous class is stored under: one the
     * same converter handles, so it is rebuilt by that converter too.
     */
    private function namedParent(object $object, ConverterInterface $converter): ?string
    {
        // an anonymous class cannot be extended, so its parent has a name
        $parent = get_parent_class($object);

        return false !== $parent && $this->converterFor($parent) === $converter ? $parent : null;
    }

    /**
     * @param list<string> $path
     */
    private static function anonymous(array $path, string $class): UnstorableValueException
    {
        return new UnstorableValueException($path, $class, 'an anonymous class has no name it could be rebuilt by');
    }

    /**
     * The time in its own offset, or in UTC where that offset has seconds,
     * which ISO 8601 cannot write; with the time zone to read it back in.
     *
     * @return array{time: string, timezone: string}
     */
    private static function dateData(\DateTimeInterface $date): array
    {
        $timezone = $date->getTimezone();
        $time = 0 === $date->getOffset() % 60 ? $date : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'));

        return ['time' => $time->format(self::DATE_FORMAT), 'timezone' => $timezone->getName()];
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function decodeMap(array $map): mixed
    {
        $decoded = [];

        // innermost first: an object inside is rebuilt before the one around it
        foreach ($map as $key => $value) {
            $decoded[$key] = $this->decode($value);
        }

        if (!\array_key_exists(self::CLASS_KEY, $decoded)) {
            $values = [];

            foreach ($decoded as $key => $value) {
                $values[self::unescape($key)] = $value;
            }

            return $values;
        }

        $fields = [];

        foreach ($decoded as $key => $value) {
            if (self::CLASS_KEY !== $key) {
                $fields[self::unescape($key)] = $value;
            }
        }

        // not rebuilt: the map with its keys as stored, so the class key and
        // a field "__class" written by path never meet
        return $this->rebuild($decoded[self::CLASS_KEY], $fields) ?? $decoded;
    }

    private function decodeLeaf(string $leaf): mixed
    {
        $payload = substr($leaf, \strlen(RedisJsonSessionStore::LEAF_MARKER));
        $body = substr($payload, 2);

        return match (substr($payload, 0, 2)) {
            self::LEAF_STRING => false === ($bytes = base64_decode($body, true)) ? $leaf : $bytes,
            self::LEAF_FLOAT => match ($body) {
                'INF' => \INF,
                '-INF' => -\INF,
                'NAN' => \NAN,
                default => $leaf,
            },
            default => $leaf,
        };
    }

    /**
     * The object a stored map names, or null when it is not rebuilt.
     *
     * @param array<array-key, mixed> $fields
     */
    private function rebuild(mixed $name, array $fields): ?object
    {
        if (!\is_string($name)) {
            return null;
        }

        $kind = $this->kindOf($name);

        if (false === $kind) {
            return null;
        }

        try {
            $object = match ($kind) {
                self::STORABLE => self::storable($name, $fields),
                self::CONVERTED => $this->converted($name, $fields),
                self::DATE => self::date($name, $fields),
                self::ENUM => self::enumCase($name, $fields),
            };
        } catch (\Throwable) {
            return null;
        }

        if (null === $object || $object instanceof $name) {
            return $object;
        }

        // a converter may rebuild a class it cannot rebuild as it was as
        // another class it handles
        return self::CONVERTED === $kind && $this->converterFor($object::class) === $this->converterFor($name) ? $object : null;
    }

    /**
     * @return self::STORABLE|self::CONVERTED|self::DATE|self::ENUM|false
     */
    private function kindOf(string $name): string|false
    {
        return $this->kinds[$name] ??= $this->findKind($name);
    }

    /**
     * @return self::STORABLE|self::CONVERTED|self::DATE|self::ENUM|false
     */
    private function findKind(string $name): string|false
    {
        if (1 !== preg_match(self::CLASS_NAME, $name)) {
            return false;
        }

        try {
            // the autoloader may load it: the class of a value written by an
            // earlier request is often not loaded yet in this one
            if (!class_exists($name)) {
                return false;
            }

            $class = new \ReflectionClass($name);

            // the name exactly as PHP spells the class, as the store writes it
            if ($class->getName() !== $name) {
                return false;
            }

            return match (true) {
                // no object of it can be made, so its fromSession() is not
                // called: what that returned would be of another class
                $class->implementsInterface(StorableInterface::class) => $class->isAbstract() ? false : self::STORABLE,
                null !== $this->converterFor($name) => self::CONVERTED,
                \DateTimeImmutable::class === $name, \DateTime::class === $name => self::DATE,
                enum_exists($name, false) => self::ENUM,
                default => false,
            };
        } catch (\Throwable) {
            // an autoloader or a class file that throws
            return false;
        }
    }

    /**
     * The converter of a loaded class: of the class itself, else of its
     * nearest parent, else of an interface it implements, among those
     * declared with their subclasses.
     */
    private function converterFor(string $class): ?ConverterInterface
    {
        if ([] === $this->exact) {
            return null;
        }

        $converter = $this->converters[$class] ??= $this->findConverter($class);

        return false === $converter ? null : $converter;
    }

    private function findConverter(string $class): ConverterInterface|false
    {
        if (isset($this->exact[$key = strtolower($class)])) {
            return $this->exact[$key];
        }

        foreach ([...class_parents($class, false) ?: [], ...class_implements($class, false) ?: []] as $ancestor) {
            if (isset($this->bases[$key = strtolower($ancestor)])) {
                return $this->bases[$key];
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function storable(string $name, array $fields): ?object
    {
        return is_a($name, StorableInterface::class, true) ? $name::fromSession($fields) : null;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private function converted(string $name, array $fields): ?object
    {
        $converter = $this->converterFor($name);

        return null !== $converter && class_exists($name, false) ? $converter->fromSession($name, $fields) : null;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function date(string $name, array $fields): ?\DateTimeInterface
    {
        $time = $fields['time'] ?? null;
        $timezone = $fields['timezone'] ?? null;

        if (!\is_string($time) || !\is_string($timezone) || 2 !== \count($fields)) {
            return null;
        }

        $date = \DateTime::class === $name
            ? \DateTime::createFromFormat('!'.self::DATE_FORMAT, $time)
            : \DateTimeImmutable::createFromFormat('!'.self::DATE_FORMAT, $time);

        // a date that overflowed, the 31st of February say, comes with a
        // warning; a text in any other form than the one written is refused
        if (false === $date || false !== \DateTimeImmutable::getLastErrors() || $date->format(self::DATE_FORMAT) !== $time) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone($timezone));
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function enumCase(string $name, array $fields): ?\UnitEnum
    {
        $case = $fields['case'] ?? null;

        if (!\is_string($case) || 1 !== \count($fields) || !enum_exists($name, false)) {
            return null;
        }

        $enum = new \ReflectionEnum($name);

        // a constant of the enum is no case
        return $enum->hasCase($case) ? $enum->getCase($case)->getValue() : null;
    }
}
