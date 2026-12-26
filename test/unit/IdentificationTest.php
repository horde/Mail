<?php

/**
 * Copyright 2012-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (BSD). If you
 * did not receive this file, see http://www.horde.org/licenses/bsd.
 *
 * @category   Horde
 * @copyright  2012-2016 Horde LLC
 * @license    http://www.horde.org/licenses/bsd New BSD License
 * @package    Mail
 * @subpackage UnitTests
 */

namespace Horde\Mail;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Horde_Mail_Rfc822_Identification;

/**
 * Test identification fields parsing code.
 *
 * @author     Michael Slusarz <slusarz@horde.org>
 * @category   Horde
 * @copyright  2012-2016 Horde LLC
 * @ignore
 * @license    http://www.horde.org/licenses/bsd New BSD License
 * @package    Mail
 * @subpackage UnitTests
 *
 */
#[CoversClass(Horde_Mail_Rfc822_Identification::class)]
class IdentificationTest extends TestCase
{
    #[DataProvider('provider')]
    public function testParsing($value, $count)
    {
        $ob = new Horde_Mail_Rfc822_Identification($value);

        $this->assertEquals(
            $count,
            count($ob->ids)
        );
    }

    public function testIdWithoutBracketsKeepsFirstCharacter()
    {
        $ob = new Horde_Mail_Rfc822_Identification('foo@example.com, <foo2@example.com>');

        $this->assertSame(['foo@example.com', '<foo2@example.com>'], $ob->ids);
    }

    public static function provider()
    {
        return [
            [
                '<foo@example.com> <foo2@example.com> <foo3@example.com>',
                3,
            ],
            [
                '<foo@example.com><foo2@example.com><foo3@example.com>',
                3,
            ],
            [
                '<foo@example.com>, <foo2@example.com>,<foo3@example.com>',
                3,
            ],
            [
                '<foo@example.com>, <foo2@example.com>,<foo3@example.com> <foo4@example.com>     <foo5@example.com>  ',
                5,
            ],
            // Bug #11953
            [
                '<foo@example@example.com>',
                1,
            ],
            // Parse non-compliant IDs
            [
                'foo@example.com',
                1,
            ],
            [
                'foo@example.com  <foo2@example.com>',
                2,
            ],
            [
                'foo@example.com, <foo2@example.com>',
                2,
            ],
        ];
    }

}
