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
 * An object the session stores as readable JSON and rebuilds on read.
 *
 * The store keeps what toSession() returns as a map under the class name:
 *
 *     {"__class": "App\\Money", "amount": 100, "currency": "EUR"}
 *
 * Each field stays addressable by path, as any map of the session is. On read
 * the store hands the fields to fromSession() of the class named there, and
 * only of a class that implements this interface.
 *
 * The fields come from the session store, so fromSession() checks them as it
 * would any input: what it throws makes the value read back as the stored
 * map, never as an object built halfway.
 */
interface StorableInterface
{
    /**
     * The object's state as data: scalars, lists and maps. They may hold
     * further storable objects, dates and enum cases, stored by the same
     * rules. The key "__class" is refused.
     *
     * @return array<array-key, mixed>
     */
    public function toSession(): array;

    /**
     * Rebuilds the object from what toSession() returned, as the store reads
     * it back: objects inside already rebuilt, or left as their stored maps
     * where they could not be.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromSession(array $data): static;
}
