<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session;

/**
 * Stores and rebuilds objects of classes the application does not own, so
 * cannot give StorableInterface.
 *
 * A converter names its classes up front: the store matches a stored class
 * name against them itself and never hands a converter a name it did not
 * declare. The store asks the converter of the object's exact class first,
 * then the converter of its nearest parent class, then of an interface it
 * implements, among those declared with their subclasses; for one class, the
 * converter given first wins. A class that implements StorableInterface is
 * stored through it, and no converter is asked.
 *
 * The object is stored as a map of what toSession() returns, under its own
 * class name, as a StorableInterface object is; an object of an anonymous
 * class under the name of its parent, when the same converter handles that
 * one, else it is refused.
 */
interface ConverterInterface
{
    /**
     * The classes this converter handles: each class or interface name maps
     * to true when its subclasses are handled too, false for that class
     * alone.
     *
     * @return array<string, bool>
     */
    public function getClasses(): array;

    /**
     * The object's state as data: scalars, lists and maps, which may hold
     * further storable objects, dates and enum cases. The key "__class" is
     * refused. An \InvalidArgumentException refuses the object: the store
     * reports it with the path and the class.
     *
     * @return array<array-key, mixed>
     */
    public function toSession(object $object): array;

    /**
     * Rebuilds an object of $class from what toSession() returned. $class is
     * a loaded class this converter declared, or a subclass of one it
     * declared with its subclasses. The data comes from the session store:
     * what this throws, and an object of a class this converter does not
     * handle, make the value read back as the stored map. An object of
     * another class this converter handles is taken: a class that cannot be
     * rebuilt as it was may come back as one that can.
     *
     * @param class-string            $class
     * @param array<array-key, mixed> $data
     */
    public function fromSession(string $class, array $data): object;
}
