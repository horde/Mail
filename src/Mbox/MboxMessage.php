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

namespace Horde\Mail\Mbox;

use DateTimeImmutable;
use Horde\Stream\StreamInterface;

final class MboxMessage
{
    public function __construct(
        public readonly StreamInterface $data,
        public readonly ?DateTimeImmutable $date,
        public readonly int $size,
    ) {}
}
