<?php

/**
 * Copyright 2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (BSD). If you
 * did not receive this file, see http://www.horde.org/licenses/bsd.
 *
 * @category  Horde
 * @license   http://www.horde.org/licenses/bsd New BSD License
 * @package   Mail
 */

declare(strict_types=1);

namespace Horde\Mail\Rfc822;

use Psr\EventDispatcher\EventDispatcherInterface;

final class Rfc822ParserConfig
{
    public function __construct(
        public readonly ?string $defaultDomain = null,
        public readonly ValidationMode $validation = ValidationMode::Lenient,
        public readonly int $limit = 0,
        public readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {}
}
