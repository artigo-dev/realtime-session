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
 * A converter of an application for a date and an enum, which the store
 * would otherwise store itself: a date by its day alone, a suit by its name
 * in lower case.
 */
final class BuiltInConverter implements ConverterInterface
{
    public function getClasses(): array
    {
        return [\DateTimeImmutable::class => false, Suit::class => false];
    }

    public function toSession(object $object): array
    {
        return match (true) {
            $object instanceof \DateTimeImmutable => ['day' => $object->format('Y-m-d')],
            $object instanceof Suit => ['suit' => strtolower($object->name)],
            default => throw new \InvalidArgumentException('this converter takes days and suits only'),
        };
    }

    public function fromSession(string $class, array $data): object
    {
        $day = $data['day'] ?? null;
        $suit = $data['suit'] ?? null;

        if (\DateTimeImmutable::class === $class && \is_string($day)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));

            if (false !== $date) {
                return $date;
            }
        }

        foreach (Suit::cases() as $case) {
            if (Suit::class === $class && strtolower($case->name) === $suit) {
                return $case;
            }
        }

        throw new \InvalidArgumentException('That is no day and no suit.');
    }
}
