<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\ConverterInterface;

/**
 * A converter of points that names the classes it is given, signs what it
 * stores with its label and notes every call, so a test sees which converter
 * the store asked, and with what.
 *
 * $mode makes it misbehave: "refuse" refuses every object, "class-key" stores
 * the key "__class", "throw" throws on rebuild, "other" rebuilds an object of
 * another class.
 */
final class PointConverter implements ConverterInterface
{
    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @param array<string, bool> $classes
     */
    public function __construct(
        private readonly array $classes,
        private readonly string $label = 'points',
        private readonly string $mode = '',
    ) {
    }

    public function getClasses(): array
    {
        return $this->classes;
    }

    public function toSession(object $object): array
    {
        $this->calls[] = 'to '.$object::class;

        if (!$object instanceof Point || 'refuse' === $this->mode) {
            throw new \InvalidArgumentException('this converter takes no such point');
        }

        $data = ['x' => $object->x, 'y' => $object->y, 'by' => $this->label];

        if ($object instanceof SpacePoint) {
            $data['z'] = $object->z;
        }

        return 'class-key' === $this->mode ? $data + ['__class' => 'forged'] : $data;
    }

    public function fromSession(string $class, array $data): object
    {
        $this->calls[] = 'from '.$class;

        $x = $data['x'] ?? null;
        $y = $data['y'] ?? null;
        $z = $data['z'] ?? null;

        if ('throw' === $this->mode || !\is_int($x) || !\is_int($y)) {
            throw new \InvalidArgumentException('That is no point.');
        }

        if ('other' === $this->mode) {
            return new \ArrayObject([$x, $y]);
        }

        return SpacePoint::class === $class && \is_int($z) ? new SpacePoint($x, $y, $z) : new Point($x, $y);
    }
}
