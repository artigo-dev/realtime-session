# Values and objects

[← Back to the README](../README.md)

A value is stored as readable JSON: scalars, lists and maps as they are, and an object as a map of its fields under the key `__class`, which names its class. Four kinds of object are stored so, and only they are rebuilt on read:

1. a class that implements `Artigo\Session\StorableInterface`;
2. a class a converter handles (`Artigo\Session\ConverterInterface`);
3. `DateTimeImmutable` and `DateTime`;
4. enum cases.

Three more are stored as their data, one way, and read back as that data, never as the object: a `stdClass`, an `ArrayObject` and an object that implements `JsonSerializable` (see [Data objects](#data-objects)). All are tried in that order, so a class that implements `StorableInterface` is never handed to a converter, a converter can take a date, an enum or one of the three, and a date or an enum case that implements `JsonSerializable` is stored as a date or an enum case. Any other object is refused (see [Refused objects](#refused-objects)). `unserialize()` is never called on what the store reads.

## Objects of the application

A class the application owns implements `StorableInterface`:

```php
use Artigo\Session\StorableInterface;

final class Money implements StorableInterface
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {
    }

    public function toSession(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    public static function fromSession(array $data): static
    {
        $amount = $data['amount'] ?? null;
        $currency = $data['currency'] ?? null;

        // the data comes from the session store: check it as any input
        if (!\is_int($amount) || !\is_string($currency) || 1 !== preg_match('/^[A-Z]{3}\z/', $currency) || 2 !== \count($data)) {
            throw new \InvalidArgumentException('That is no sum of money.');
        }

        return new self($amount, $currency);
    }
}

$session->set('price', new Money(1999, 'EUR'));
```

Redis holds:

```json
{"__class": "App\\Money", "amount": 1999, "currency": "EUR"}
```

`toSession()` returns data: scalars, lists and maps, which may hold further storable objects, dates and enum cases. `fromSession()` gets that data back, the objects inside already rebuilt. Each field stays addressable by path, as any map of the session: `$session->increment(['price', 'amount'])` changes the one field in place, and the store's `get($id, ['_sf2_attributes', 'price', 'amount'])` reads it alone, `1999`.

`$session->update('price', …)` changes the object as a whole, under the value's lock: the closure gets the `Money`, and the one it returns is stored through `toSession()`. A write by path changes its field without the class, and nothing checks the value there: an amount of `'lots'` is stored, `fromSession()` refuses the data, and the value reads back as its map (see [Reading back](#reading-back)) until a write by path puts an amount the class takes there again.

## Converters

A class the application does not own gets a converter. It names its classes, each with `true` when its subclasses are handled too, and turns an object into data and back:

```php
use Artigo\Session\ConverterInterface;

final class IntervalConverter implements ConverterInterface
{
    private const SPEC = '/^P\d+Y\d+M\d+DT\d+H\d+M\d+S\z/';

    public function getClasses(): array
    {
        return [\DateInterval::class => false];
    }

    public function toSession(object $object): array
    {
        if (!$object instanceof \DateInterval) {
            throw new \InvalidArgumentException('this converter takes intervals only');
        }

        // to the second
        $spec = $object->format('P%yY%mM%dDT%hH%iM%sS');

        // "-3 days" makes a field below zero, which no spec holds
        if (1 !== preg_match(self::SPEC, $spec)) {
            throw new \InvalidArgumentException(\sprintf('the interval %s has a field below zero', $spec));
        }

        return ['spec' => $spec, 'invert' => 1 === $object->invert];
    }

    public function fromSession(string $class, array $data): object
    {
        $spec = $data['spec'] ?? null;
        $invert = $data['invert'] ?? null;

        if (!\is_string($spec) || 1 !== preg_match(self::SPEC, $spec) || !\is_bool($invert)) {
            throw new \InvalidArgumentException('That is no interval.');
        }

        $interval = new \DateInterval($spec);
        $interval->invert = $invert ? 1 : 0;

        return $interval;
    }
}
```

```json
{"__class": "DateInterval", "spec": "P0Y0M2DT3H0M0S", "invert": false}
```

An interval that runs backwards keeps its sign in `invert`, as `diff()` makes one. An interval with a field below zero, as `DateInterval::createFromDateString('-3 days')` makes, has no spec, so the converter refuses it and the write fails, rather than store a value that would not read back.

With the bundle, a service that implements the interface is a converter by autoconfiguration (see [Services](configuration.md#services)); without it, the store takes them as `converters:`. For an object, the store asks the converter of its exact class, then of its nearest parent class, then of an interface it implements, among those declared with `true`; for one class, the converter given first wins. A converter is handed only the class names it declared, or their subclasses where it declared `true`, and only of loaded classes. An `\InvalidArgumentException` from `toSession()` refuses the write, with the converter's message.

An object of an anonymous class that a converter handles is stored under the name of its parent when the same converter handles the parent, and comes back as what the converter makes of that; otherwise it is refused. `fromSession()` may return an object of another class the same converter handles, for a class it cannot make as it was; an object of any other class leaves the stored map.

## Dates and enums

`DateTimeImmutable` and `DateTime` are stored with their time, ISO 8601 with microseconds, and their time zone:

```json
{"__class": "DateTimeImmutable", "time": "2026-07-06T12:00:00.250000+02:00", "timezone": "Europe/Vienna"}
```

and come back as exactly the class stored, at the same instant, in the same time zone. A subclass of either is stored as the class it extends, unless it implements `StorableInterface` or has a converter. A time zone whose offset has seconds is written in UTC and read back in its zone.

An enum case is stored by its name, a backed one too, and comes back as the same case:

```json
{"__class": "App\\Suit", "case": "Hearts"}
```

## Data objects

A `stdClass`, an `ArrayObject` and an object that implements `JsonSerializable` are stored as data, without a class name:

- a `stdClass` as the array of its properties;
- an `ArrayObject`, or a subclass, as the array of its entries, what `getArrayCopy()` returns; properties of a subclass are left out;
- a `JsonSerializable` object as what `jsonSerialize()` returns, a map, a list, a scalar or null, or an object stored by these same rules; an object that returns itself as the array of its public properties, as `json_encode()` writes it.

```php
$session->set('filter', new \ArrayObject(['sort' => 'date', 'tags' => ['new']]));

$session->get('filter'); // ['sort' => 'date', 'tags' => ['new']]
```

```json
{"sort": "date", "tags": ["new"]}
```

They are one way: what reads back is the data, a PHP array for a `stdClass` and an `ArrayObject`, never the object. That array is stored as any array is: with the keys 0, 1, ... it is a JSON list, `["a", "b"]`, which a path cannot write into, and with any other keys a JSON object. An empty one is `[]`, which a path write takes as a map, as it takes any empty list. The values inside follow the rules of any value: a date, an enum case or a storable object inside is stored as such and rebuilt, and an object inside that the store refuses refuses the whole write. An anonymous class of these kinds is stored too, as no class name is kept. To have the object back, give its class `StorableInterface` or a converter, which come first.

## Refused objects

A write of any other object throws `Artigo\Session\Store\UnstorableValueException` before anything is sent to Redis, wherever the object sits in the value:

```
The object of class "App\Cart" at ["_sf2_attributes","cart","items","0"] cannot be stored in the session: give it Artigo\Session\StorableInterface, or register an Artigo\Session\ConverterInterface for it.
```

The exception has the path (`$path`) and the class (`$class`). Every write refuses such a value: `set()`, `replace()`, `update()`, `append()`, the flash bag's `add()`, `set()` and `setAll()`, and a bag of the application's own at `save()`. None of them removes a value or leaves a lock behind for it, and none but `update()` issues a session id for it: `update()` takes its lock, which needs the id, before the closure gives it the value.

Refused are, among others: a class of the application without `StorableInterface` or a converter, a closure, an exception, a `DateTimeZone`, a `DateInterval` (the converter above takes it), an `ArrayIterator`, an `SplObjectStorage`, an object whose data uses the key `__class`, and an anonymous class, which has no name to be rebuilt by, unless it is one of the data objects or a converter stores it under its parent's name.

## Reading back

A stored map is rebuilt, innermost first, only when all of these hold:

- `__class` is a string spelled as PHP spells a class name, without a leading backslash;
- the class exists, under exactly that spelling;
- it implements `StorableInterface`, a converter handles it, it is `DateTimeImmutable` or `DateTime`, or it is an enum with that case;
- the rebuild throws nothing and returns an object of that class, or, from a converter, of another class the same converter handles.

Otherwise the value reads back as the map it is stored as, `__class` included, and nothing is thrown. Such a map written back is a map of the application like any other: its `__class` is escaped (see [The key `__class`](#the-key-__class)), and it stays a map from then on, even once its class can be rebuilt, during a deploy that adds the class say. A map of the application that names any other class, `stdClass` or a class with a dangerous `__destruct()` say, builds nothing: no constructor, `__wakeup()`, `__unserialize()`, `__set_state()` or destructor of it runs. The top level of a session, the map of all its values, is never an object.

The store may ask the autoloader for a stored name: the class of a value an earlier request wrote is often not loaded yet in this one. Loading a class runs none of its methods, only the code of its file, and a name of any other shape than a class name, a path say, never reaches the autoloader.

## The key `__class`

`__class` marks objects only, so an application's own key `__class` is escaped: a key, or a key of a path, of two or more underscores followed by `class` is stored with one underscore more, and loses it again on read. `['__class' => 'x']` is stored as `{"___class": "x"}` and reads back as `['__class' => 'x']`; `___class` is stored as `____class`. That is one to one, and a value read and written back is stored as it was. The paths of `get()`, `set()` and the rest take the keys as the application writes them.

## What JSON cannot hold

A string that is not UTF-8 and the floats `INF`, `-INF` and `NAN` are stored as a string that begins with `RedisJsonSessionStore::LEAF_MARKER`, and come back as they were. A string of the application that itself begins with that marker is stored the same way. A string that begins with the marker in any other form reads back as the string it is, and builds nothing.

A map with a key that is not UTF-8, which a JSON object cannot hold, is refused with an `UnstorableValueException` before anything is sent, a form field named `f[%FF]` say. The message names where the map sits and shows the key's bytes escaped:

```
The map at ["_sf2_attributes","filter"] cannot be stored in the session: its key "\xFF" is not UTF-8.
```

## What Symfony keeps in the session

| Key | Written by | Value |
|---|---|---|
| `_security_<context>` | the firewall's context listener, `Security::login()`, `KernelBrowser::loginUser()` | the token, as a string Symfony serializes and unserializes itself |
| `_security.last_error` | the form login authenticator and the default failure handler | an `AuthenticationException` |
| `_security.last_username` | the form login authenticator | a string |
| `_security.re_authentication_attribute` | the form login authenticator | a string or null |
| `_security.<firewall>.target_path` | `TargetPathTrait` | a string |
| `_csrf/<id>` | `SessionTokenStorage` | a string |
| the same-origin CSRF cookie name | `SameOriginCsrfListener`, `SameOriginCsrfTokenManager` | an integer |
| `<prefix>attempt.<state>` | the OIDC login authenticator | a map of strings and null |
| `_profiler_search_*` | the profiler's search | strings and null from the query |
| the flash bag | `addFlash()` | whatever the application adds |

That is every write in the Symfony 8.2 packages this package is tested with; others, the Form component say, were not looked at. The one object is the error of a failed login. The bundle stores it through `Artigo\Session\Converter\AuthenticationExceptionConverter`, for `AuthenticationException` and every subclass, whatever its class:

```json
{"__class": "Symfony\\Component\\Security\\Core\\Exception\\BadCredentialsException", "message": "The presented password is invalid.", "code": 0}
```

It keeps the class name, the message, the code, and the fields `getMessageKey()` and `getMessageData()` answer from: the key and data of `CustomUserMessageAuthenticationException` and `CustomUserMessageAccountStatusException`, the threshold of `TooManyLoginAttemptsAuthenticationException`, the identifier of `UserNotFoundException`. It leaves out the token, the user of an `AccountStatusException`, the exception before it, and every field of a class beyond those. A code that is no integer is stored as 0. The message data is stored as any value is, so an object in it that the store refuses refuses the write. Message data whose values are not all scalars or null, a nested list, map or object say, is stored, but the error is not rebuilt from it: it reads back as its map, which the login page takes for no error.

The rebuild runs no code of a class: no constructor, `__wakeup()`, `__unserialize()`, property hook or destructor. The stored data is checked in full, the object is made without its constructor, and the stored fields are set. So the error comes back as:

1. its own class, when that can be made from the kept fields alone: a concrete class without a destructor and without fields beyond those kept and left out, whose copy answers `getMessageKey()` and `getMessageData()` as the error did. Every error of Symfony is such a class, and so is a subclass of the application that only overrides methods. `instanceof` holds for its class.
2. Otherwise the nearest class above it, of Symfony or of the application, that can be made so and answers the same: a subclass of `BadCredentialsException` with a field of its own comes back as `BadCredentialsException`.
3. Otherwise `CustomUserMessageAccountStatusException`, for an `AccountStatusException`, or `CustomUserMessageAuthenticationException`, carrying the message key and data the error answered.

In each case `getMessage()`, `getMessageKey()` and `getMessageData()` answer as the error did, and `getToken()` and `getUser()` answer null; `instanceof` of the error's own class holds in the first case only. An error whose `getMessageKey()` or `getMessageData()` throws comes back as the first of these whose fields it has. An anonymous subclass is stored under its parent's name. The read decides by the stored fields alone: a stored name comes back as the first class of that list whose fields are exactly the ones stored. To keep an error of the application as it is, its fields included, give its class `StorableInterface` or a converter of its own, which comes before the bundle's.

A stored error that is not rebuilt, damaged or of a class a deploy removed say, reads back as its map (see [Reading back](#reading-back)). Symfony's login page takes an error or nothing under `_security.last_error`, so the attribute bag's `get()` answers no error, its default, for any other value there: the page shows no error, and Symfony's `AuthenticationUtils` removes the value as it reads it. With `getLastAuthenticationError(false)` the value stays, and reads as no error each time. `has()`, `all()` and `remove()` answer it as stored, and every other name is answered as stored.
