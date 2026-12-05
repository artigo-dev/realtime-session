<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\StorableInterface;

/**
 * A storable object that holds storable objects: it is rebuilt only from
 * Money objects, so it shows that those inside are rebuilt first.
 */
final class Wallet implements StorableInterface
{
    /**
     * @param list<Money> $coins
     */
    public function __construct(
        public readonly string $owner,
        public readonly array $coins,
    ) {
    }

    public function toSession(): array
    {
        return ['owner' => $this->owner, 'coins' => $this->coins];
    }

    public static function fromSession(array $data): static
    {
        $owner = $data['owner'] ?? null;
        $coins = $data['coins'] ?? null;

        if (!\is_string($owner) || !\is_array($coins) || !array_is_list($coins)) {
            throw new \InvalidArgumentException('That is no wallet.');
        }

        $money = [];

        foreach ($coins as $coin) {
            if (!$coin instanceof Money) {
                throw new \InvalidArgumentException('A wallet holds money only.');
            }

            $money[] = $coin;
        }

        return new self($owner, $money);
    }
}
