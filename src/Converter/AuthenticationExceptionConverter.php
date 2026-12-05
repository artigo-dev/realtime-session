<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Converter;

use Artigo\Session\ConverterInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

/**
 * Stores the error Symfony keeps in the session after a failed login, an
 * AuthenticationException or a subclass, as much of it as the login page
 * reads: the message, the code, and the fields getMessageKey() and
 * getMessageData() answer from.
 *
 *     {"__class": "Symfony\\Component\\Security\\Core\\Exception\\BadCredentialsException", "message": "Bad credentials.", "code": 0}
 *
 * Every error is stored, whatever its class. Not stored: the token, the user
 * of an AccountStatusException, the previous exception, and every field of a
 * class beyond those below. A code that is no integer is stored as 0. The
 * message data is stored as any value is, so an object in it that the store
 * refuses refuses the write. The rebuilt error answers null for getToken()
 * and getUser(), and its file, line and trace are those of the rebuild.
 *
 * The rebuild runs no code of a class: no constructor, __wakeup(),
 * __unserialize() or property hook, and no destructor, since no class with
 * one is made. The object is made without its constructor and the stored
 * fields are set; the stored data is checked in full first.
 *
 * Which class comes back:
 *
 * 1. The error's own class, when it can be made as it was: a concrete class
 *    without a destructor whose fields are all ones this converter keeps or
 *    leaves out (KEPT, LEFT_OUT), and whose rebuilt copy answers
 *    getMessageKey() and getMessageData() as the error did. Every error of
 *    Symfony is such a class. instanceof holds for the error's class then.
 * 2. Otherwise the nearest class above it that can be made so and answers
 *    the same, filled with the fields of the error it declares.
 * 3. Otherwise CustomUserMessageAccountStatusException, for an
 *    AccountStatusException, or CustomUserMessageAuthenticationException,
 *    carrying what the error's getMessageKey() and getMessageData() answered.
 *
 * getMessage(), getMessageKey() and getMessageData() of the rebuilt error
 * answer what the error's did; instanceof of the error's own class is not
 * kept in 2 and 3. An error whose getMessageKey() or getMessageData() throws
 * comes back as the first of these whose fields it has. An anonymous class is
 * stored under its parent's name and comes back as that or a class above.
 *
 * The read decides by the stored fields alone, with no code of the class run:
 * the first class of that list for the stored name whose fields are exactly
 * those stored, each of its type. A stored field no class has, a field of
 * the wrong type, or no message or code, and the value reads back as the
 * stored map. Message data is of its type when each of its values is a
 * scalar or null; data of any other kind is stored, so the error reads back
 * as a map, which the login page takes for no error.
 */
final class AuthenticationExceptionConverter implements ConverterInterface
{
    /**
     * The fields kept besides the message and the code, by the class that
     * declares them.
     */
    private const KEPT = [
        CustomUserMessageAuthenticationException::class => ['messageKey', 'messageData'],
        CustomUserMessageAccountStatusException::class => ['messageKey', 'messageData'],
        TooManyLoginAttemptsAuthenticationException::class => ['threshold'],
        UserNotFoundException::class => ['identifier'],
    ];

    /**
     * The fields left out, by the class that declares them; each defaults to
     * null.
     */
    private const LEFT_OUT = [
        AuthenticationException::class => ['token'],
        AccountStatusException::class => ['user'],
    ];

    /**
     * The classes that answer any message key and data they are given: the
     * one below AccountStatusException, and the one for the rest.
     */
    private const CARRIERS = [CustomUserMessageAccountStatusException::class, CustomUserMessageAuthenticationException::class];

    /**
     * The classes a stored name may come back as, by that name.
     *
     * @var array<string, list<class-string>>
     */
    private array $targets = [];

    public function getClasses(): array
    {
        return [AuthenticationException::class => true];
    }

    public function toSession(object $object): array
    {
        if (!$object instanceof AuthenticationException) {
            throw new \InvalidArgumentException(\sprintf('it is no "%s"', AuthenticationException::class));
        }

        // the field as set: a subclass may set it to a string, which
        // getCode() hands on
        $code = (new \ReflectionProperty(\Exception::class, 'code'))->getValue($object);
        $stored = ['message' => $object->getMessage(), 'code' => \is_int($code) ? $code : 0];

        try {
            $answers = [$object->getMessageKey(), $object->getMessageData()];
        } catch (\Throwable) {
            // nothing to compare with: the first class whose fields it has
            $answers = null;
        }

        $first = null;
        $class = new \ReflectionClass($object);

        // the codec stores an anonymous class under its parent's name
        while ($class->isAnonymous() && false !== $parent = $class->getParentClass()) {
            $class = $parent;
        }

        foreach ($this->targets($class->getName()) as $target) {
            $fields = self::fill($target, $class->getName(), $object, $answers);

            if (null === $fields) {
                continue;
            }

            $data = $stored + $fields;
            $first ??= $data;

            if (null === $answers || self::answers($target, $data) === $answers) {
                return $data;
            }
        }

        // AuthenticationException itself is always among the targets, with
        // no field to fill
        return $first ?? $stored;
    }

    public function fromSession(string $class, array $data): object
    {
        if (!is_a($class, AuthenticationException::class, true)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no "%s".', $class, AuthenticationException::class));
        }

        foreach ($data as $name => $value) {
            $valid = match ($name) {
                'message', 'messageKey' => \is_string($value),
                'code' => \is_int($value),
                'messageData' => \is_array($value) && self::isMessageData($value),
                'threshold' => null === $value || \is_int($value),
                'identifier' => null === $value || \is_string($value),
                default => false,
            };

            if (!$valid) {
                throw new \InvalidArgumentException(\sprintf('The field "%s" of "%s" is not one this converter writes, or has the wrong type.', $name, $class));
            }
        }

        $names = array_keys($data);
        sort($names);

        foreach ($this->targets($class) as $target) {
            if (self::shape($target) === $names) {
                return self::build($target, $data);
            }
        }

        throw new \InvalidArgumentException(\sprintf('The data of "%s" holds the fields of none of the classes it comes back as.', $class));
    }

    /**
     * Whether stored message data is what a translator takes: values that
     * are scalars or null. A nested list, map or rebuilt object is not.
     *
     * @param array<mixed> $data
     */
    private static function isMessageData(array $data): bool
    {
        foreach ($data as $value) {
            if (null !== $value && !\is_scalar($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The classes an error stored under $class comes back as, in the order
     * they are tried; of two with the same fields only the first, which a
     * read would take.
     *
     * @param class-string $class
     *
     * @return list<class-string>
     */
    private function targets(string $class): array
    {
        if (isset($this->targets[$class])) {
            return $this->targets[$class];
        }

        $targets = [];
        $shapes = [];
        $candidates = [];

        // from the class up to AuthenticationException, nearest first
        for ($current = new \ReflectionClass($class); false !== $current; $current = $current->getParentClass()) {
            $name = $current->getName();

            if (self::exact($current)) {
                $candidates[] = $name;
            }

            // abstract, so made as the class below it that carries any message
            if (AccountStatusException::class === $name) {
                $candidates[] = CustomUserMessageAccountStatusException::class;
            }

            if (AuthenticationException::class === $name) {
                break;
            }
        }

        $candidates[] = CustomUserMessageAuthenticationException::class;

        foreach ($candidates as $candidate) {
            if (\in_array($shape = self::shape($candidate), $shapes, true)) {
                continue;
            }

            $targets[] = $candidate;
            $shapes[] = $shape;
        }

        return $this->targets[$class] = $targets;
    }

    /**
     * Whether an object of the class can be made as it was from the fields
     * this converter keeps: concrete, no destructor, which would run on the
     * stored data, and no field besides those kept or left out, which a
     * subclass that declares one again, with a hook say, has.
     *
     * @param \ReflectionClass<object> $class
     */
    private static function exact(\ReflectionClass $class): bool
    {
        if ($class->isAbstract() || $class->hasMethod('__destruct')) {
            return false;
        }

        // each class up to \Exception, whose own fields are the message, the
        // code and what PHP sets
        for ($current = $class; false !== $current && \Exception::class !== $current->getName(); $current = $current->getParentClass()) {
            $name = $current->getName();

            foreach ($current->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $name) {
                    continue;
                }

                if (!\in_array($property->getName(), [...self::KEPT[$name] ?? [], ...self::LEFT_OUT[$name] ?? []], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The fields kept of a class, each with the class that declares it.
     *
     * @return list<array{class-string, string}>
     */
    private static function kept(string $class): array
    {
        $fields = [];

        foreach (self::KEPT as $declaring => $names) {
            if (is_a($class, $declaring, true)) {
                foreach ($names as $name) {
                    $fields[] = [$declaring, $name];
                }
            }
        }

        return $fields;
    }

    /**
     * The names of the stored fields of a class, sorted.
     *
     * @return list<string>
     */
    private static function shape(string $class): array
    {
        $names = ['message', 'code', ...array_column(self::kept($class), 1)];
        sort($names);

        return $names;
    }

    /**
     * The kept fields of $target for the error: of the error's own class from
     * the error's fields; of a class that carries any message key and data
     * from what the error answered; of any other from the error's fields that
     * class declares. Null when one is not set, or the answers are not known.
     *
     * @param array{string, array<mixed>}|null $answers
     *
     * @return array<string, mixed>|null
     */
    private static function fill(string $target, string $class, AuthenticationException $error, ?array $answers): ?array
    {
        $fields = [];

        foreach (self::kept($target) as [$declaring, $name]) {
            if ($target !== $class && \in_array($target, self::CARRIERS, true)) {
                if (null === $answers) {
                    return null;
                }

                $fields[$name] = 'messageKey' === $name ? $answers[0] : $answers[1];

                continue;
            }

            $property = new \ReflectionProperty($declaring, $name);

            if (!$property->isInitialized($error)) {
                return null;
            }

            $fields[$name] = $property->getValue($error);
        }

        return $fields;
    }

    /**
     * What a copy of $target made from the data answers, null when it throws.
     *
     * @param class-string         $target
     * @param array<string, mixed> $data
     *
     * @return array{string, array<mixed>}|null
     */
    private static function answers(string $target, array $data): ?array
    {
        try {
            $copy = self::build($target, $data);

            return [$copy->getMessageKey(), $copy->getMessageData()];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * An object of the class, made without its constructor, with the stored
     * fields set.
     *
     * @param class-string            $class
     * @param array<array-key, mixed> $data
     */
    private static function build(string $class, array $data): AuthenticationException
    {
        $object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        if (!$object instanceof AuthenticationException) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no "%s".', $class, AuthenticationException::class));
        }

        (new \ReflectionProperty(\Exception::class, 'message'))->setValue($object, $data['message']);
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($object, $data['code']);

        foreach (self::kept($class) as [$declaring, $name]) {
            (new \ReflectionProperty($declaring, $name))->setValue($object, $data[$name]);
        }

        return $object;
    }
}
