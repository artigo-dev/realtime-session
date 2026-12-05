<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Converter;

/**
 * An error of an application with a field of its own, below another error of
 * the application that can be made from the kept fields.
 */
final class AreaDeniedException extends AppDeniedException
{
    public function __construct(
        public readonly string $door,
    ) {
        parent::__construct('Closed at '.$door.'.');
    }
}
