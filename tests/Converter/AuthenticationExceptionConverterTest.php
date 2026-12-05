<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

use Artigo\Session\Converter\AuthenticationExceptionConverter;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\UnstorableValueException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Journal;
use Artigo\Session\Tests\Store\Recorder;
use Artigo\Session\Tests\Store\SpyRedis;
use Artigo\Session\Tests\Store\StoreTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The error a failed login leaves in the session, through the store: every
 * error is stored, as much as the login page reads of it, the token and the
 * user left out, and rebuilt without running any code of its class. An error
 * that cannot be made as it was comes back as the nearest class that can and
 * answers the same.
 */
final class AuthenticationExceptionConverterTest extends StoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Journal::take();
    }

    /**
     * @return iterable<string, array{\Closure(): AuthenticationException, array<string, mixed>}>
     */
    public static function errors(): iterable
    {
        $user = new InMemoryUser('ada', 'secret', ['ROLE_USER']);

        yield 'bad credentials, with a token and the error before it' => [
            static function () use ($user): AuthenticationException {
                $error = new BadCredentialsException('The presented password is invalid.', 3, new \LogicException('before'));
                $error->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));

                return $error;
            },
            ['__class' => BadCredentialsException::class, 'message' => 'The presented password is invalid.', 'code' => 3],
        ];
        yield 'a message of the application' => [
            static fn (): AuthenticationException => new CustomUserMessageAuthenticationException('Welcome back, %name%? Not quite.', ['%name%' => 'ada', '%tries%' => 2], 7),
            ['__class' => CustomUserMessageAuthenticationException::class, 'message' => 'Welcome back, %name%? Not quite.', 'code' => 7, 'messageKey' => 'Welcome back, %name%? Not quite.', 'messageData' => ['%name%' => 'ada', '%tries%' => 2]],
        ];
        yield 'a message of the application that differs from the exception\'s own' => [
            static function (): AuthenticationException {
                $error = new CustomUserMessageAuthenticationException('internal detail');
                $error->setSafeMessage('Try again, %name%.', ['%name%' => 'ada']);

                return $error;
            },
            ['__class' => CustomUserMessageAuthenticationException::class, 'message' => 'internal detail', 'code' => 0, 'messageKey' => 'Try again, %name%.', 'messageData' => ['%name%' => 'ada']],
        ];
        yield 'an account status of the application, with its user' => [
            static function () use ($user): AuthenticationException {
                $error = new CustomUserMessageAccountStatusException('Locked by %admin%.', ['%admin%' => 'root']);
                $error->setUser($user);

                return $error;
            },
            ['__class' => CustomUserMessageAccountStatusException::class, 'message' => 'Locked by %admin%.', 'code' => 0, 'messageKey' => 'Locked by %admin%.', 'messageData' => ['%admin%' => 'root']],
        ];
        yield 'a disabled account, with its user' => [
            static function () use ($user): AuthenticationException {
                $error = new DisabledException('Account is disabled.');
                $error->setUser($user);

                return $error;
            },
            ['__class' => DisabledException::class, 'message' => 'Account is disabled.', 'code' => 0],
        ];
        yield 'too many attempts' => [
            static fn (): AuthenticationException => new TooManyLoginAttemptsAuthenticationException(3),
            ['__class' => TooManyLoginAttemptsAuthenticationException::class, 'message' => '', 'code' => 0, 'threshold' => 3],
        ];
        yield 'too many attempts, no threshold' => [
            static fn (): AuthenticationException => new TooManyLoginAttemptsAuthenticationException(),
            ['__class' => TooManyLoginAttemptsAuthenticationException::class, 'message' => '', 'code' => 0, 'threshold' => null],
        ];
        yield 'a user not found' => [
            static function (): AuthenticationException {
                $error = new UserNotFoundException('No user "ada".');
                $error->setUserIdentifier('ada');

                return $error;
            },
            ['__class' => UserNotFoundException::class, 'message' => 'No user "ada".', 'code' => 0, 'identifier' => 'ada'],
        ];
        yield 'the base class' => [
            static fn (): AuthenticationException => new AuthenticationException('Something went wrong.'),
            ['__class' => AuthenticationException::class, 'message' => 'Something went wrong.', 'code' => 0],
        ];
        yield 'an error of the application below an abstract class of Symfony' => [
            static fn (): AuthenticationException => new LockedAccountException('Locked.'),
            ['__class' => LockedAccountException::class, 'message' => 'Locked.', 'code' => 0],
        ];
    }

    /**
     * Every error of the family the installed Symfony packages declare, so a
     * newer Symfony with a field of its own in one fails here, not at a login.
     *
     * @return iterable<string, array{class-string<AuthenticationException>}>
     */
    public static function errorsOfSymfony(): iterable
    {
        // vendor/symfony/security-core/Exception/AuthenticationException.php
        $symfony = \dirname((string) (new \ReflectionClass(AuthenticationException::class))->getFileName(), 3);
        $classes = [];

        foreach (glob($symfony.'/security-*', \GLOB_ONLYDIR) ?: [] as $package) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($package, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = $file instanceof \SplFileInfo ? str_replace('\\', '/', $file->getPathname()) : '';

                if (!str_ends_with($path, 'Exception.php') || str_contains($path, '/Tests/')) {
                    continue;
                }

                $code = (string) file_get_contents($path);

                if (1 !== preg_match('/^namespace ([^;]+);/m', $code, $namespace) || 1 !== preg_match('/^(?:final |abstract |readonly )*class (\w+)/m', $code, $name)) {
                    continue;
                }

                $class = $namespace[1].'\\'.$name[1];

                try {
                    if (is_a($class, AuthenticationException::class, true) && !(new \ReflectionClass($class))->isAbstract()) {
                        $classes[$class] = true;
                    }
                } catch (\Error) {
                    // a class that extends one of a package not installed
                }
            }
        }

        ksort($classes);

        foreach (array_keys($classes) as $class) {
            yield $class => [$class];
        }
    }

    /**
     * @param class-string<AuthenticationException> $class
     */
    #[DataProvider('errorsOfSymfony')]
    public function testEveryErrorOfSymfonyIsStoredAndRebuilt(string $class): void
    {
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);
        $id = self::id();
        $error = new $class();

        $store->set($id, ['_security.last_error'], $error);

        self::assertSame($class, $this->stored($id, '_security.last_error', '__class'));
        $read = $store->get($id, ['_security.last_error']);
        self::assertInstanceOf($class, $read);
        self::assertSame($class, $read::class);
        self::assertSame($error->getMessageKey(), $read->getMessageKey());
        self::assertSame($error->getMessageData(), $read->getMessageData());
    }

    /**
     * @param \Closure(): AuthenticationException $make
     * @param array<string, mixed>                $stored
     */
    #[DataProvider('errors')]
    public function testAnErrorIsStoredAsWhatTheLoginPageReadsAndRebuiltToAnswerTheSame(\Closure $make, array $stored): void
    {
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);
        $id = self::id();
        $error = $make();

        $store->set($id, ['_security.last_error'], $error);

        self::assertSame($stored, $this->stored($id, '_security.last_error'));
        $read = $store->get($id, ['_security.last_error']);
        self::assertInstanceOf(AuthenticationException::class, $read);
        self::assertSame($error::class, $read::class);
        self::assertSame($error->getMessage(), $read->getMessage());
        self::assertSame($error->getCode(), $read->getCode());
        self::assertSame($error->getMessageKey(), $read->getMessageKey());
        self::assertSame($error->getMessageData(), $read->getMessageData());
        self::assertNull($read->getToken());
        self::assertNull($read->getPrevious());

        if ($read instanceof AccountStatusException) {
            self::assertNull($read->getUser());
        }

        if ($read instanceof UserNotFoundException && $error instanceof UserNotFoundException) {
            self::assertSame($error->getUserIdentifier(), $read->getUserIdentifier());
        }
    }

    /**
     * Errors that cannot be made as they were, each with what is stored and
     * the class it comes back as.
     *
     * @return iterable<string, array{\Closure(): AuthenticationException, array<string, mixed>, class-string<AuthenticationException>}>
     */
    public static function errorsRebuiltAsAnother(): iterable
    {
        yield 'a field of its own, below the class that carries any message' => [
            static fn (): AuthenticationException => new ExtraStateAuthenticationException('acme'),
            ['__class' => ExtraStateAuthenticationException::class, 'message' => 'Not in %tenant%.', 'code' => 0, 'messageKey' => 'Not in %tenant%.', 'messageData' => ['%tenant%' => 'acme']],
            CustomUserMessageAuthenticationException::class,
        ];
        yield 'a field of its own, below an error of Symfony that answers the same' => [
            static fn (): AuthenticationException => new TenantBadCredentialsException('acme'),
            ['__class' => TenantBadCredentialsException::class, 'message' => 'Bad credentials in acme.', 'code' => 0],
            BadCredentialsException::class,
        ];
        yield 'a field of its own, below an error of the application that answers the same' => [
            static fn (): AuthenticationException => new AreaDeniedException('north'),
            ['__class' => AreaDeniedException::class, 'message' => 'Closed at north.', 'code' => 0],
            AppDeniedException::class,
        ];
        yield 'a field of its own besides one that is kept' => [
            static fn (): AuthenticationException => new LimitedAttemptsException(5, 'login'),
            ['__class' => LimitedAttemptsException::class, 'message' => '', 'code' => 0, 'threshold' => 5],
            TooManyLoginAttemptsAuthenticationException::class,
        ];
        yield 'a field of its own that its message reads, below an abstract class' => [
            static fn (): AuthenticationException => new TenantLockedException('acme'),
            ['__class' => TenantLockedException::class, 'message' => 'The tenant acme is locked.', 'code' => 0, 'messageKey' => 'The account of %tenant% is locked.', 'messageData' => ['%tenant%' => 'acme']],
            CustomUserMessageAccountStatusException::class,
        ];
        yield 'a destructor' => [
            static fn (): AuthenticationException => new RecordingAuthenticationException('m'),
            ['__class' => RecordingAuthenticationException::class, 'message' => 'm', 'code' => 0],
            AuthenticationException::class,
        ];
        yield 'the message declared again, with a hook' => [
            static fn (): AuthenticationException => new HookedMessageException('m'),
            ['__class' => HookedMessageException::class, 'message' => 'm', 'code' => 0],
            BadCredentialsException::class,
        ];
        yield 'a message key made of what is not stored' => [
            static fn (): AuthenticationException => new PreviousMessageException('m', 0, new \LogicException('The directory is down.')),
            ['__class' => PreviousMessageException::class, 'message' => 'm', 'code' => 0, 'messageKey' => 'The directory is down.', 'messageData' => []],
            CustomUserMessageAuthenticationException::class,
        ];
        yield 'a message key that a class with the same fields answers, but not the class a read takes' => [
            static fn (): AuthenticationException => new PreviousKeyException('m', 0, new \LogicException('before')),
            ['__class' => PreviousKeyException::class, 'message' => 'm', 'code' => 0, 'messageKey' => 'Invalid credentials.', 'messageData' => []],
            CustomUserMessageAuthenticationException::class,
        ];
        yield 'an anonymous class' => [
            static fn (): AuthenticationException => new class('m') extends BadCredentialsException {
            },
            ['__class' => BadCredentialsException::class, 'message' => 'm', 'code' => 0],
            BadCredentialsException::class,
        ];
        yield 'an anonymous class with a message of its own' => [
            static fn (): AuthenticationException => new class('m') extends AuthenticationException {
                public function getMessageKey(): string
                {
                    return 'Hello %who%.';
                }

                /**
                 * @return array<string, string>
                 */
                public function getMessageData(): array
                {
                    return ['%who%' => 'ada'];
                }
            },
            ['__class' => AuthenticationException::class, 'message' => 'm', 'code' => 0, 'messageKey' => 'Hello %who%.', 'messageData' => ['%who%' => 'ada']],
            CustomUserMessageAuthenticationException::class,
        ];
        yield 'an anonymous account status' => [
            static fn (): AuthenticationException => new class('m') extends AccountStatusException {
            },
            ['__class' => AccountStatusException::class, 'message' => 'm', 'code' => 0, 'messageKey' => 'An authentication exception occurred.', 'messageData' => []],
            CustomUserMessageAccountStatusException::class,
        ];
    }

    /**
     * @param \Closure(): AuthenticationException   $make
     * @param array<string, mixed>                  $stored
     * @param class-string<AuthenticationException> $class
     */
    #[DataProvider('errorsRebuiltAsAnother')]
    public function testAnErrorThatCannotBeMadeAsItWasComesBackAsTheNearestClassThatAnswersTheSame(\Closure $make, array $stored, string $class): void
    {
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);
        $id = self::id();
        $error = $make();
        $answers = [$error->getMessage(), $error->getMessageKey(), $error->getMessageData()];

        $store->set($id, ['_security.last_error'], $error);
        // what the error's own code noted, its destructor too
        unset($error);
        gc_collect_cycles();
        Journal::take();

        self::assertSame($stored, $this->stored($id, '_security.last_error'));
        $read = $store->get($id, ['_security.last_error']);
        self::assertInstanceOf(AuthenticationException::class, $read);
        self::assertSame($class, $read::class);
        self::assertSame($answers, [$read->getMessage(), $read->getMessageKey(), $read->getMessageData()]);
        self::assertNull($read->getToken());
        self::assertNull($read->getPrevious());
        unset($read);
        gc_collect_cycles();
        self::assertSame([], Journal::take(), 'no code of the error\'s class ran');
    }

    public function testAnErrorWhoseMessageKeyCannotBeReadComesBackAsTheFirstClassWhoseFieldsItHas(): void
    {
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);
        $id = self::id();

        $store->set($id, ['e'], new UnsetMessageKeyException());

        self::assertSame(['__class' => UnsetMessageKeyException::class, 'message' => '', 'code' => 0], $this->stored($id, 'e'));
        $read = $store->get($id, ['e']);
        self::assertInstanceOf(AuthenticationException::class, $read);
        self::assertSame(AuthenticationException::class, $read::class);
        self::assertSame('', $read->getMessage());
        self::assertSame('An authentication exception occurred.', $read->getMessageKey());
    }

    public function testACodeThatIsNoIntegerIsStoredAsZero(): void
    {
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);
        $id = self::id();

        $store->set($id, ['e'], new TextCodeException());

        self::assertSame(['__class' => TextCodeException::class, 'message' => 'Refused.', 'code' => 0], $this->stored($id, 'e'));
        $read = $store->get($id, ['e']);
        self::assertInstanceOf(TextCodeException::class, $read);
        self::assertSame(0, $read->getCode());
    }

    public function testTranslationDataTheStoreCannotKeepRefusesTheError(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy, converters: [new AuthenticationExceptionConverter()]);

        try {
            $store->set(self::id(), ['e'], new CustomUserMessageAuthenticationException('Hi %who%', ['%who%' => new \DateTimeZone('UTC')]));
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertSame(['e', 'messageData', '%who%'], $e->path);
            self::assertSame(\DateTimeZone::class, $e->class);
        }

        self::assertSame([], $spy->commands);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function documentsNotRebuilt(): iterable
    {
        $bad = ['__class' => BadCredentialsException::class, 'message' => 'Bad credentials.', 'code' => 0];
        $custom = ['__class' => CustomUserMessageAuthenticationException::class, 'message' => 'm', 'code' => 0, 'messageKey' => 'k', 'messageData' => []];

        yield 'a message that is no text' => [['message' => ['Bad credentials.']] + $bad];
        yield 'a message that is an object' => [['message' => ['__class' => \DateTimeImmutable::class, 'time' => '2026-07-06T12:00:00.000000+00:00', 'timezone' => 'UTC']] + $bad];
        yield 'a code that is text' => [['code' => '0'] + $bad];
        yield 'no code' => [['__class' => BadCredentialsException::class, 'message' => 'Bad credentials.']];
        yield 'a token' => [$bad + ['token' => 'forged']];
        yield 'the error before it' => [$bad + ['previous' => ['__class' => BadCredentialsException::class, 'message' => 'x', 'code' => 0]]];
        yield 'a file and a line' => [$bad + ['file' => '/etc/passwd', 'line' => 1]];
        yield 'a field of a subclass on the base class' => [$bad + ['messageKey' => 'k']];
        yield 'no message key' => [array_diff_key($custom, ['messageKey' => true])];
        yield 'a message key that is no text' => [['messageKey' => 5] + $custom];
        yield 'translation data that is no list or map' => [['messageData' => 'x'] + $custom];
        yield 'translation data holding a list' => [['messageData' => ['%x%' => [1]]] + $custom];
        yield 'translation data holding a map' => [['messageData' => ['%x%' => ['a' => 1]]] + $custom];
        yield 'translation data holding a date' => [['messageData' => ['%x%' => ['__class' => \DateTimeImmutable::class, 'time' => '2026-07-06T12:00:00.000000+00:00', 'timezone' => 'UTC']]] + $custom];
        yield 'a threshold that is text' => [['__class' => TooManyLoginAttemptsAuthenticationException::class, 'message' => '', 'code' => 0, 'threshold' => '3']];
        yield 'an identifier that is a number' => [['__class' => UserNotFoundException::class, 'message' => '', 'code' => 0, 'identifier' => 5]];
        yield 'a class outside the family' => [['__class' => AccessDeniedException::class] + $bad];
        yield 'an exception of PHP' => [['__class' => \RuntimeException::class] + $bad];
        yield 'a class that notes what runs' => [['__class' => Recorder::class] + $bad];
        yield 'a class that is not there' => [['__class' => 'App\Security\GoneException'] + $bad];
        yield 'a class of the family with a destructor, and a token' => [['__class' => RecordingAuthenticationException::class] + $bad + ['token' => 'forged']];
        yield 'a class of the family with its field of its own' => [['__class' => ExtraStateAuthenticationException::class] + $custom + ['tenant' => 'acme']];
        yield 'a class of the family with no message' => [['__class' => ExtraStateAuthenticationException::class] + array_diff_key($custom, ['message' => true])];
        yield 'a class of the family with a hooked message, and a file' => [['__class' => HookedMessageException::class] + $bad + ['file' => '/etc/passwd']];
    }

    /**
     * @param array<string, mixed> $planted
     */
    #[DataProvider('documentsNotRebuilt')]
    public function testAPlantedErrorThatIsNotExactlyOneTheConverterWritesReadsBackAsStored(array $planted): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['_security.last_error' => $planted], \JSON_THROW_ON_ERROR));

        $read = $this->store(converters: [new AuthenticationExceptionConverter()])->get($id, ['_security.last_error']);

        self::assertIsArray($read);
        self::assertSame($planted['__class'], $read['__class'] ?? null);
        self::assertSame(array_keys($planted), array_keys($read));
        unset($read);
        gc_collect_cycles();
        self::assertSame([], Journal::take(), 'no code of the class ran');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string<AuthenticationException>}>
     */
    public static function documentsRebuiltAsAnother(): iterable
    {
        $bad = ['message' => 'Bad credentials.', 'code' => 0];
        $custom = ['message' => 'm', 'code' => 0, 'messageKey' => 'k %x%', 'messageData' => ['%x%' => 1]];

        yield 'an abstract class of the family' => [['__class' => AccountStatusException::class] + $bad, AuthenticationException::class];
        yield 'an abstract class of the family, with a message key' => [['__class' => AccountStatusException::class] + $custom, CustomUserMessageAccountStatusException::class];
        yield 'a class of the family with a destructor' => [['__class' => RecordingAuthenticationException::class] + $bad, AuthenticationException::class];
        yield 'a class of the family with a field of its own' => [['__class' => ExtraStateAuthenticationException::class] + $custom, CustomUserMessageAuthenticationException::class];
        yield 'a class of the family with a hooked message' => [['__class' => HookedMessageException::class] + $bad, BadCredentialsException::class];
    }

    /**
     * @param array<string, mixed>                  $planted
     * @param class-string<AuthenticationException> $class
     */
    #[DataProvider('documentsRebuiltAsAnother')]
    public function testAPlantedErrorOfAClassThatCannotBeMadeComesBackAsTheNearestThatCan(array $planted, string $class): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['_security.last_error' => $planted], \JSON_THROW_ON_ERROR));

        $read = $this->store(converters: [new AuthenticationExceptionConverter()])->get($id, ['_security.last_error']);

        self::assertInstanceOf(AuthenticationException::class, $read);
        self::assertSame($class, $read::class);
        self::assertSame($planted['message'], $read->getMessage());

        if (isset($planted['messageKey'])) {
            self::assertSame([$planted['messageKey'], $planted['messageData']], [$read->getMessageKey(), $read->getMessageData()]);
        }

        unset($read);
        gc_collect_cycles();
        self::assertSame([], Journal::take(), 'no code of the class ran');
    }

    public function testAnErrorOfTheFamilyIsRebuiltWithoutRunningItsCode(): void
    {
        $id = self::id();
        $planted = ['__class' => WatchedAuthenticationException::class, 'message' => 'Bad credentials.', 'code' => 0];
        $this->plantDocument($id, json_encode(['_security.last_error' => $planted, 'nested' => ['in' => [$planted]]], \JSON_THROW_ON_ERROR));
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);

        $read = $store->get($id, ['_security.last_error']);
        $nested = $store->get($id, ['nested']);

        self::assertInstanceOf(WatchedAuthenticationException::class, $read);
        self::assertSame('Bad credentials.', $read->getMessage());
        self::assertSame('Invalid credentials.', $read->getMessageKey());
        self::assertEquals(['in' => [$read]], $nested);
        unset($read, $nested);
        gc_collect_cycles();
        self::assertSame([], Journal::take(), 'no constructor, __wakeup() or __unserialize() ran');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function translationDataOfOtherKinds(): iterable
    {
        yield 'a list' => [['a', 'b']];
        yield 'a map' => [['first' => 'ada']];
        yield 'an empty list' => [[]];
        yield 'a date' => [new \DateTimeImmutable('2026-07-06 12:00:00', new \DateTimeZone('UTC'))];
        yield 'an error' => [new BadCredentialsException('inner')];
    }

    /**
     * A translator takes scalars and null as translation data, and the login
     * page hands the data to one: an error with data of any other kind is
     * stored, and reads back as its map, which the login page takes for no
     * error.
     */
    #[DataProvider('translationDataOfOtherKinds')]
    public function testAnErrorWithTranslationDataOfAnotherKindReadsBackAsItsMap(mixed $value): void
    {
        $store = $this->store(converters: [new AuthenticationExceptionConverter()]);
        $id = self::id();

        $store->set($id, ['e'], new CustomUserMessageAuthenticationException('Hi %who%', ['%who%' => $value, '%n%' => 1]));

        $read = $store->get($id, ['e']);
        self::assertIsArray($read);
        self::assertSame(CustomUserMessageAuthenticationException::class, $read['__class'] ?? null);
        self::assertEquals(['%who%' => $value, '%n%' => 1], $read['messageData'] ?? null);
    }

    public function testTranslationDataNamingAClassTheStoreDoesNotRebuildLeavesTheStoredMap(): void
    {
        $id = self::id();
        $recorder = ['__class' => Recorder::class, 'x' => 1];
        $planted = ['__class' => CustomUserMessageAuthenticationException::class, 'message' => 'm', 'code' => 0, 'messageKey' => 'Hi %who%', 'messageData' => ['%who%' => $recorder]];
        $this->plantDocument($id, json_encode(['e' => $planted], \JSON_THROW_ON_ERROR));

        $read = $this->store(converters: [new AuthenticationExceptionConverter()])->get($id, ['e']);

        self::assertSame($planted, $read);
        unset($read);
        gc_collect_cycles();
        self::assertSame([], Journal::take());
    }

    public function testTheConverterTakesTheFamilyOnly(): void
    {
        $converter = new AuthenticationExceptionConverter();

        self::assertSame([AuthenticationException::class => true], $converter->getClasses());

        try {
            $converter->fromSession(\RuntimeException::class, ['message' => 'm', 'code' => 0]);
            self::fail('rebuilt');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        $converter->toSession(new \RuntimeException('m'));
    }

    public function testWithoutTheConverterAnErrorIsRefused(): void
    {
        $this->expectException(UnstorableValueException::class);

        (new RedisJsonSessionStore($this->redis, $this->prefix))->set(self::id(), ['e'], new BadCredentialsException());
    }
}
