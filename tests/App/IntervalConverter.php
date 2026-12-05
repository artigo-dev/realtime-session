<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\ConverterInterface;

/**
 * A converter of the application, registered as a plain service: the
 * bundle hands it to the store by autoconfiguration. The converter of the
 * README.
 */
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
