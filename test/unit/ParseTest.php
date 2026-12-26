<?php

/**
 * @author     Michael Slusarz <slusarz@horde.org>
 * @license    http://www.horde.org/licenses/bsd BSD
 * @category   Horde
 * @package    Mail
 * @subpackage UnitTests
 */

namespace Horde\Mail;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Horde_Mail_Rfc822;
use Horde_Mail_Rfc822_Address;

#[CoversClass(Horde_Mail_Rfc822::class)]
class ParseTest extends TestCase
{
    private $rfc822;

    public function setUp(): void
    {
        $this->rfc822 = new Horde_Mail_Rfc822();
    }

    /* Test case for PEAR Mail:: bug #13659 */
    public function testParseBug13659()
    {
        $address = '"Test Student" <test@mydomain.com> (test)';

        $result = $this->rfc822->parseAddressList($address, [
            'default_domain' => 'anydomain.com',
        ]);

        $this->assertFalse($result instanceof Horde_Mail_Rfc822_List);

        $ob = $result[0];

        $this->assertTrue($ob instanceof Horde_Mail_Rfc822_Address);
        $this->assertEquals(
            'Test Student',
            $ob->personal
        );
        $this->assertEquals(
            'test',
            $ob->mailbox
        );
        $this->assertEquals(
            'mydomain.com',
            $ob->host
        );
        $this->assertIsArray(
            $ob->comment
        );
        $this->assertEquals(
            1,
            count($ob->comment)
        );
        $this->assertEquals(
            'test',
            $ob->comment[0]
        );
    }

    /**
     * Test case for PEAR Mail:: bug #9137
     */
    #[DataProvider('parseBug9137Provider')]
    public function testParseBug9137($name, $email)
    {
        /* Throws Exception on error. */
        $this->rfc822->parseAddressList(
            '"' . addslashes($name) . '" <' . $email . '>'
        );

        $this->markTestSkipped('No Exception expected.');
    }

    public static function parseBug9137Provider()
    {
        return [
            ['John Doe', 'test@example.com'],
            ['John Doe\\', 'test@example.com'],
            ['John "Doe', 'test@example.com'],
            ['John "Doe\\', 'test@example.com'],
        ];
    }

    /**
     * Test case for PEAR Mail:: bug #9137, take 2
     */
    #[DataProvider('parseBug9137Take2Provider')]
    public function testParseBug9137Take2($raw, $fail)
    {
        if (!$fail) {
            $this->rfc822->parseAddressList($raw, [
                'validate' => true,
            ]);
        }

        if ($fail) {
            $this->markTestSkipped('An expected exception was not raised.');
        }

        $this->markTestSkipped('No Exception expected.');
    }

    public static function parseBug9137Take2Provider()
    {
        return [
            ['"John Doe" <test@example.com>', false],
            ['"John Doe' . chr(92) . '" <test@example.com>', true],
            ['"John Doe' . chr(92) . chr(92) . '" <test@example.com>', false],
            ['"John Doe' . chr(92) . chr(92) . chr(92) . '" <test@example.com>', true],
            ['"John Doe' . chr(92) . chr(92) . chr(92) . chr(92) . '" <test@example.com>', false],
            ['"John Doe <test@example.com>', true],
        ];
    }

    public function testGeneralParsing()
    {
        /* A simple, bare address. */
        $this->expectException('Horde_Mail_Exception');
        $address = 'user@example.com';
        $result = $this->rfc822->parseAddressList($address, [
            'default_domain' => null,
        ]);

        $this->assertFalse($result instanceof Horde_Mail_Rfc822_List);
        $this->assertTrue($result[0] instanceof Horde_Mail_Rfc822_Address);
        $this->assertEquals($result[0]->personal, '');
        $this->assertIsArray($result[0]->comment);
        $this->assertEquals($result[0]->comment, []);
        $this->assertEquals($result[0]->mailbox, 'user');
        $this->assertEquals($result[0]->host, 'example.com');

        /* Address groups. */
        $address = 'My Group: "Richard" <richard@example.com> (A comment), ted@example.com (Ted Bloggs), Barney;';
        $result = $this->rfc822->parseAddressList($address, [
            'default_domain' => null,
        ]);

        $this->assertFalse($result instanceof Horde_Mail_Rfc822_List);
        $this->assertFalse($result[0] instanceof Horde_Mail_Rfc822_Group);
        $this->assertEquals($result[0]->groupname, 'My Group');
        $this->assertFalse($result[0]->addresses instanceof Horde_Mail_Rfc822_GroupList);
        $this->assertEquals(0, $result[0]->addresses->groupCount());

        $this->assertIsObject($result[0]->addresses[0]);
        $this->assertEquals($result[0]->addresses[0]->personal, 'Richard');
        $this->assertIsArray($result[0]->addresses[0]->comment);
        $this->assertEquals($result[0]->addresses[0]->comment[0], 'A comment');
        $this->assertEquals($result[0]->addresses[0]->mailbox, 'richard');
        $this->assertEquals($result[0]->addresses[0]->host, 'example.com');

        $this->assertIsObject($result[0]->addresses[1]);
        $this->assertEquals($result[0]->addresses[1]->personal, '');
        $this->assertIsArray($result[0]->addresses[1]->comment);
        $this->assertEquals($result[0]->addresses[1]->comment[0], 'Ted Bloggs');
        $this->assertEquals($result[0]->addresses[1]->mailbox, 'ted');
        $this->assertEquals($result[0]->addresses[1]->host, 'example.com');

        $this->assertIsObject($result[0]->addresses[2]);
        $this->assertEquals($result[0]->addresses[2]->personal, '');
        $this->assertIsArray($result[0]->addresses[2]->comment);
        $this->assertEquals($result[0]->addresses[2]->comment, []);
        $this->assertEquals($result[0]->addresses[2]->mailbox, 'Barney');
        $this->assertEmpty($result[0]->addresses[2]->host);

        /* A valid address with spaces in the local part. */
        $address = '<"Jon Parise"@php.net>';
        $result = $this->rfc822->parseAddressList($address, [
            'default_domain' => null,
        ]);

        $this->assertFalse($result instanceof Horde_Mail_Rfc822_List);
        $this->assertTrue($result[0] instanceof Horde_Mail_Rfc822_Address);
        $this->assertEquals($result[0]->personal, '');
        $this->assertIsArray($result[0]->comment);
        $this->assertEquals($result[0]->comment, []);
        $this->assertEquals($result[0]->mailbox, 'Jon Parise');
        $this->assertEquals($result[0]->host, 'php.net');

        /* An invalid address with spaces in the local part. */
        $address = '<Jon Parise@php.net>';
        try {
            $this->rfc822->parseAddressList($address, [
                'validate' => true,
            ]);
            $this->fail('An expected exception was not raised.');
        } catch (Horde_Mail_Exception $e) {
        }

        /* A valid address with an uncommon TLD. */
        $address = 'jon@host.longtld';
        try {
            $this->rfc822->parseAddressList($address, [
                'validate' => true,
            ]);
        } catch (Horde_Mail_Exception $e) {
            $this->fail('An unexpected exception was raised.');
        }
    }

    public function testValidateQuotedString()
    {
        $address_string = '"Joe Doe \(from Somewhere\)" <doe@example.com>, postmaster@example.com, root';

        $res = $this->rfc822->parseAddressList($address_string, [
            'default_domain' => 'example.com',
        ]);
        $this->assertFalse($res instanceof Horde_Mail_Rfc822_List);
        $this->assertEquals(count($res), 3);
    }

    public function testBug9525()
    {
        $this->expectException('Horde_Mail_Exception');
        $ob = $this->rfc822->parseAddressList(
            'ß <test@example.com>',
            [
                'default_domain' => 'example.com',
                'validate' => true,
            ]
        );

        /* This technically shouldn't validate, but the parser is very liberal
         * about accepting characters within quotes. */
        $ob = $this->rfc822->parseAddressList(
            '"ß" <test@example.com>',
            [
                'default_domain' => 'example.com',
            ]
        );
    }

    public function testBug10534()
    {
        $ob = $this->rfc822->parseAddressList('');

        $this->assertEquals(
            0,
            count($ob)
        );
    }

    public function testNoValidation()
    {
        $ob = $this->rfc822->parseAddressList(
            '"ß" <test@example.com>',
            [
                'default_domain' => 'example.com',
            ]
        );

        $this->assertEquals(
            'ß',
            $ob[0]->personal
        );

        $ob = $this->rfc822->parseAddressList(
            'ß ß <test@example.com>',
            [
                'default_domain' => 'example.com',
            ]
        );

        $this->assertEquals(
            'ß ß',
            $ob[0]->personal
        );
    }

    public function testLimit()
    {
        $email = array_fill(0, 10, 'A <foo@example.com>');

        $ob = $this->rfc822->parseAddressList(
            implode(', ', $email),
            [
                'limit' => 5,
            ]
        );

        $this->assertEquals(
            5,
            count($ob)
        );
    }

    public function testMissingMailboxInNonValidateMode()
    {
        $email = 'A <example.com>';

        $ob = $this->rfc822->parseAddressList($email);

        /* This can't work even in non-validate mode; since there is no hope
         * that something like encoding will fix in the future. */
        $this->assertEquals(
            0,
            count($ob)
        );
    }

    public function testMissingAddressWhenParsingGroupInNonValidateMode()
    {
        $email = 'Group: foo@example.com, A;';

        $ob = $this->rfc822->parseAddressList($email);

        $this->assertEquals(
            2,
            count($ob[0]->addresses)
        );
    }

    public function testParseGroupWhenNotValidating()
    {
        $email = 'Group: foo@example.com, foo2@example.com;';

        $ob = $this->rfc822->parseAddressList($email);

        $this->assertEquals(
            2,
            count($ob[0]->addresses)
        );
    }

    public function testParsingIpv6AddressAsDomain(): void
    {
        $ob = $this->rfc822->parseAddressList(
            'Bob <a@example.com>, b@[IPv6:2001:db8::1], c@[IPv6:2001:db8::1] <c@example.com>'
        );

        $this->assertEquals(
            ['a@example.com', 'b@ipv6:2001:db8::1', 'c@example.com'],
            $ob->bare_addresses
        );
    }

    public function testLargeParse()
    {
        $email = array_fill(0, 1000, 'A <foo@example.com>, "A B" <foo@example.com>, foo@example.com, Group: A <foo@example.com>;, Group2: "A B" <foo@example.com>;');

        $ob = $this->rfc822->parseAddressList(implode(', ', $email));

        $this->assertEquals(
            5000,
            count($ob)
        );
    }

    public function testArrayAccess()
    {
        $ob = $this->rfc822->parseAddressList(
            'A <test@example.com>',
            [
                'default_domain' => 'example.com',
            ]
        );

        $this->assertEquals(
            'A',
            $ob[0]->personal
        );

        $this->assertEquals(
            'example.com',
            $ob[0]->host
        );

        $this->assertTrue(
            isset($ob[0]->mailbox)
        );

        $this->assertFalse(
            isset($ob[0]->bar)
        );
    }

    public function testEmailInDisplayPart()
    {
        $ob = $this->rfc822->parseAddressList(
            'Foo Bar <foobar@example.com>, "bad_email@example.com, Baz" <baz@example.com>, "Qux" <qux@example.com>'
        );

        $this->assertEquals(
            3,
            count($ob)
        );
    }

    public function testValidation()
    {
        $ob = $this->rfc822->parseAddressList(
            '"Tek-Diária - Newsletter" <foo@example.com>'
        );

        $this->assertEquals(
            1,
            count($ob)
        );
    }

    #[DataProvider('utf8CharactersInAddressProvider')]
    public function testUtf8CharactersInAddress($address, $valid_eai)
    {
        $this->expectException('Horde_Mail_Exception');
        $ob = $this->rfc822->parseAddressList($address);

        $this->assertEquals(
            1,
            count($ob)
        );

        $this->rfc822->parseAddressList($address, [
            'validate' => true,
        ]);

        $this->rfc822->parseAddressList($address, [
            'validate' => 'eai',
        ]);
        if (!$valid_eai) {
            $this->fail('Expected Exception.');
        }

        if ($valid_eai) {
            $this->fail('Not expecting Exception.');
        }

    }

    public static function utf8CharactersInAddressProvider()
    {
        return [
            ['fooççç@example.com', true],
            ['Jøran Øygårdvær <jøran@example.com>', true],
            ['foo@üexample.com', true],
            ['foo"ççç@example.com', false],
            ['Jøran Øygårdvær <jør[an@example.com>', false],
            ['f\10oo@üexample.com', false],
        ];
    }

    public function testParsingNonValidateAddressWithBareAddressAtFront()
    {
        $address = 'test@example.com, Foo <test2@example.com>';

        $ob = $this->rfc822->parseAddressList($address);

        $this->assertEquals(
            2,
            count($ob)
        );

        $this->assertEquals(
            'example.com',
            $ob[0]->host
        );
    }

    public function testParsingIDNHost()
    {
        $this->expectException('Horde_Mail_Exception');
        $email = 'Aäb <test@üexample.com>';

        $ob = $this->rfc822->parseAddressList($email);

        $this->assertEquals(
            1,
            count($ob)
        );
        $this->assertEquals(
            'üexample.com',
            $ob[0]->host
        );

        $this->rfc822->parseAddressList($email, [
            'validate' => true,
        ]);

    }

    /**
     * RFC 5322 disallows ':' in an unquoted phrase, but mailers like
     * AlumnForce/Swift produce From headers such as
     *   "CONNECT : Le réseau ... <addr@host>"
     * In non-strict mode the parser must recover and still return the address.
     */
    public function testParsingUnencodedColonInDisplayName()
    {
        $ob = $this->rfc822->parseAddressList(
            'ACME : The professional network <contact@example.com>'
        );

        $this->assertEquals(1, count($ob));
        $this->assertEquals('contact@example.com', $ob[0]->bare_address);
        $this->assertEquals(
            'ACME : The professional network',
            $ob[0]->personal
        );
    }

    public function testParsingUnencodedColonInDisplayNameFollowedByAddress()
    {
        $ob = $this->rfc822->parseAddressList(
            'ACME : The professional network <a@b.com>, c@d.com'
        );

        $this->assertEquals(2, count($ob));
        $this->assertEquals('a@b.com', $ob[0]->bare_address);
        $this->assertEquals(
            'ACME : The professional network',
            $ob[0]->personal
        );
        $this->assertEquals('c@d.com', $ob[1]->bare_address);
    }

    public function testParsingUnencodedColonInDisplayNameStrictThrows()
    {
        $this->expectException('Horde_Mail_Exception');
        $this->rfc822->parseAddressList(
            'ACME : The professional network <contact@example.com>',
            ['validate' => true]
        );
    }

    public function testParsingUnencodedColonWithoutAngleBracketDropsAddress()
    {
        $ob = $this->rfc822->parseAddressList('Foo: bar');

        $this->assertEquals(0, count($ob));
    }

    #[DataProvider('displayNameProvider')]
    public function testParsingDisplayName($email, $expected)
    {
        $result = [];
        foreach ($this->rfc822->parseAddressList($email) as $ob) {
            $result[$ob->bare_address] = $ob->personal;
        }

        $this->assertSame($expected, $result);
    }

    public static function displayNameProvider(): array
    {
        return [
            [
                'ACME: Le réseau <a@example.com>, b@example.com',
                ['a@example.com' => 'ACME: Le réseau', 'b@example.com' => null],
            ],
            [
                'b@example.com, Re: ACME:News <a@example.com>',
                ['b@example.com' => null, 'a@example.com' => 'Re: ACME:News'],
            ],
            [
                ': ACME <a@example.com>',
                ['a@example.com' => ': ACME'],
            ],
            [
                'ACME: "Smith, J; < 2" <a@example.com>',
                ['a@example.com' => 'ACME: "Smith, J; < 2"'],
            ],
            [
                'ACME: .NET (News, Tips) <a@example.com>',
                ['a@example.com' => 'ACME: .NET (News, Tips)'],
            ],
            [
                'ACME: "Smith \"J\"; < 2" <a@example.com>',
                ['a@example.com' => 'ACME: "Smith \"J\"; < 2"'],
            ],
            [
                'ACME: "News <c@example.com>" <a@example.com>',
                ['a@example.com' => 'ACME: "News <c@example.com>"'],
            ],
            [
                'ACME: 27" TVs :( <a@example.com>, "Smith, J" :) <b@example.com>',
                ['a@example.com' => 'ACME: 27" TVs :(', 'b@example.com' => 'Smith, J :)'],
            ],
            [
                'ACME: the "big one <a@example.com>, "Bob" <b@example.com>',
                ['a@example.com' => 'ACME: the "big one', 'b@example.com' => 'Bob'],
            ],
            [
                'ACME: 27 " TVs <a@example.com>, 32 " TVs <b@example.com>',
                ['b@example.com' => 'ACME: 27 " TVs <a@example.com>, 32 " TVs'],
            ],
            [
                'ACME @home: 27 " TVs <a@example.com>, 32 " TVs <b@example.com>',
                ['a@example.com' => 'ACME @home: 27 " TVs', 'b@example.com' => '32 " TVs'],
            ],
            [
                'ACME @home: 27"-TVs <a@example.com>, 32" TVs <b@example.com>',
                ['a@example.com' => 'ACME @home: 27"-TVs', 'b@example.com' => '32" TVs'],
            ],
            [
                'ACME: "Smith, J" @home <a@example.com>',
                ['a@example.com' => 'ACME: "Smith, J" @home'],
            ],
            [
                'Boss "<, y" <a@example.com> "<c@example.com>',
                ['a@example.com' => 'y"'],
            ],
            [
                '(Bob) a@example.com, b@example.com',
                ['a@example.com' => null, 'b@example.com' => null],
            ],
            [
                '(Bob <c@example.com )a@example.com',
                ['a@example.com' => null],
            ],
            [
                '"田中, 太郎"様 <a@example.com>',
                ['a@example.com' => '田中, 太郎様'],
            ],
            [
                '" Smith, J" (was <c@example.com>): News <a@example.com>',
                ['a@example.com' => 'Smith, J: News'],
            ],
            [
                '"Smith, J" (Sales, EMEA (DE)) [ACME] <a@example.com>',
                ['a@example.com' => 'Smith, J [ACME]'],
            ],
            [
                'b@example.com "Smith, J" <a@example.com>',
                ['b@example.com' => null, 'a@example.com' => 'Smith, J'],
            ],
            [
                'ACME:"Smith, J" <a@example.com>',
                ['a@example.com' => 'ACME:"Smith, J"'],
            ],
            [
                '"Dr." Özil <a@example.com>',
                ['a@example.com' => 'Dr. Özil'],
            ],
            [
                'ACME: News <a@example.com>, "Foo; Bar" <b@example.com>',
                ['a@example.com' => 'ACME: News', 'b@example.com' => 'Foo; Bar'],
            ],
            [
                'b@example.com,"Smith, J": News <a@example.com>',
                ['b@example.com' => null, 'a@example.com' => 'Smith, J: News'],
            ],
            [
                'News "<c@example.com>" <a@example.com>',
                ['a@example.com' => 'News "<c@example.com>"'],
            ],
            [
                'Tips "c@example.com, News" <a@example.com>',
                ['a@example.com' => 'Tips "c@example.com, News"'],
            ],
            [
                'News (was (now) <c@example.com>) <a@example.com>',
                ['a@example.com' => 'News (was (now) <c@example.com>)'],
            ],
            [
                'ACME: News (was <c@example.com>) <a@example.com>',
                ['a@example.com' => 'ACME: News (was <c@example.com>)'],
            ],
            [
                'a@example.com (was <c@example.com>), b@example.com',
                ['a@example.com' => null, 'b@example.com' => null],
            ],
            [
                'a."b"@example.com (was <c@example.com>)',
                ['a."b"@example.com' => null],
            ],
            [
                'News "Smith, J" <a@example.com> (Bob), b@example.com',
                ['a@example.com' => 'News "Smith, J"', 'b@example.com' => null],
            ],
            // The quotes and comments of the first entry aren't complete.
            [
                '27" TVs <a@example.com>, "Smith: J" <b@example.com>;',
                ['a@example.com' => '27" TVs', 'b@example.com' => 'Smith: J'],
            ],
            [
                '27" TVs <a@example.com>, "Re: x; y" <b@example.com>',
                ['a@example.com' => '27" TVs', 'b@example.com' => 'Re: x; y'],
            ],
            [
                '27" TVs <a@example.com>, "Bob <b@example.com>" <b@example.com>',
                ['a@example.com' => '27" TVs', 'b@example.com' => 'Bob <b@example.com>'],
            ],
            [
                '27" TVs <a@example.com>, "b@example.com, Bob" <b@example.com>',
                ['a@example.com' => '27" TVs', 'b@example.com' => 'b@example.com, Bob'],
            ],
            [
                '27" TVs <a@example.com>, "32\\" TVs" <b@example.com>',
                ['a@example.com' => '27" TVs', 'b@example.com' => '32" TVs'],
            ],
            [
                'ACME: 27" TVs (Sales, EMEA) <a@example.com>',
                ['a@example.com' => 'ACME: 27" TVs (Sales, EMEA)'],
            ],
            [
                'News "Tips <a@example.com>',
                ['a@example.com' => 'News "Tips'],
            ],
            // Groups without a semicolon at the end.
            ['undisclosed-recipients:', []],
            ['Group: a@example.com, b@example.com', []],
        ];
    }

    #[DataProvider('colonInDisplayNameAfterGroupProvider')]
    public function testParsingColonInDisplayNameAfterGroup($email): void
    {
        $this->assertEquals(
            'Group: A <a@example.com>, b@example.com;, "ACME: News" <c@example.com>',
            strval($this->rfc822->parseAddressList($email))
        );
    }

    public static function colonInDisplayNameAfterGroupProvider(): array
    {
        return [
            ['Group: A <a@example.com>, b@example.com;, ACME: News <c@example.com>'],
            ['Group: A <a@example.com>, b@example.com; ACME: News <c@example.com>'],
        ];
    }

    public function testParsingAddressInQuotedPartOfDisplayName(): void
    {
        $addresses = $this->rfc822->parseAddressList(
            '"News <c@example.com>"ACME: Tips <a@example.com>'
        )->bare_addresses;

        $this->assertContains('a@example.com', $addresses);
        $this->assertNotContains('c@example.com', $addresses);
    }

    public function testParsingQuotesInGroupName(): void
    {
        $list = $this->rfc822->parseAddressList(
            'Team "A, B <c@example.com>": "a"@example.com (was <c@example.com>), News "C, D" <b@example.com>;'
        );

        $this->assertEquals('Team "A, B <c@example.com>"', $list[0]->groupname);
        $this->assertEquals(['a@example.com', 'b@example.com'], $list->bare_addresses);
    }

    public function testParsingQuotesInGroupMember(): void
    {
        $list = $this->rfc822->parseAddressList(
            'Team: "Smith, J" <a@example.com>, b@[IPv6:2001:db8::1], 27" TVs <c@example.com>; '
                . 'ACME: News "Tips" <d@example.com>'
        );

        $this->assertEquals('Team', $list[0]->groupname);
        $this->assertCount(3, $list[0]->addresses);
        $this->assertContains('d@example.com', $list->bare_addresses);
    }

    public function testParsingGroupInNextListAfterColonInDisplayName(): void
    {
        $this->rfc822->parseAddressList('ACME: News <a@example.com>');

        $this->assertEquals(
            'Group: b@example.com;',
            strval($this->rfc822->parseAddressList('Group: b@example.com;'))
        );
    }

    /** The time must not grow with the square of the length of the list. */
    #[DataProvider('longListProvider')]
    public function testParsingLongListPerformance($address)
    {
        $start = getrusage()['ru_utime.tv_sec'];
        $list = $this->rfc822->parseAddressList(str_repeat($address, 10000));

        $this->assertCount(10000, $list);
        $this->assertLessThan(5, getrusage()['ru_utime.tv_sec'] - $start);
    }

    public static function longListProvider()
    {
        return [
            ['ACME: News <a@example.com>, '],
            ['ACME: (News <a@example.com>, '],
            ['a@example.com; '],
            ['a@example.com '],
            ['"Smith, J" ']
        ];
    }

    public function testParsingNameAndGroupAfterManyQuotedStrings()
    {
        $addresses = $this->rfc822->parseAddressList(
            str_repeat('"A" ', 1000) . ', "Bob" <b@example.com>, Group: c@example.com;'
        );

        $this->assertEquals('Bob <b@example.com>', strval($addresses[1000]));
        $this->assertEquals('Group: c@example.com;', strval($addresses[1001]));
    }

    public function testParsingBrokenGroupsPerformance()
    {
        $start = getrusage()['ru_utime.tv_sec'];
        $list = $this->rfc822->parseAddressList('a@example.com, ' . str_repeat('<; ":"', 60000));

        $this->assertEquals('a@example.com', strval($list[0]));
        $this->assertLessThan(5, getrusage()['ru_utime.tv_sec'] - $start);
    }

    public function testParsingGroupsWithCommentsPerformance()
    {
        $start = getrusage()['ru_utime.tv_sec'];
        $list = $this->rfc822->parseAddressList(
            '"A"' . str_repeat('(B)', 80000) . ':;' . str_repeat('"A"(B):;', 40000) . 'a@example.com'
        );

        $this->assertCount(1, $list);
        $this->assertLessThan(5, getrusage()['ru_utime.tv_sec'] - $start);
    }

    public function testParsingGroupAfterManyComments(): void
    {
        $list = $this->rfc822->parseAddressList(
            str_repeat('a@example.com (Bob) <a@example.com>, ', 1000) . 'Group: b@example.com;'
        );

        $this->assertEquals('Group: b@example.com;', strval($list[1000]));
    }

    #[DataProvider('incompleteEntriesProvider')]
    public function testParsingIncompleteEntriesPerformance(string $list): void
    {
        $start = getrusage()['ru_utime.tv_sec'];
        $this->rfc822->parseAddressList($list);

        $this->assertLessThan(5, getrusage()['ru_utime.tv_sec'] - $start);
    }

    public static function incompleteEntriesProvider(): array
    {
        return [
            [str_repeat('."b"', 40000)],
            [str_repeat('a(b)@c ', 40000)],
            [str_repeat('A:"x"<a@b>,)<(,', 30000)],
            [str_repeat('A"x":<b;,', 30000)],
            [str_repeat('A"x":<\\";,', 30000)],
            [str_repeat('@', 200000)],
            [str_repeat('@', 200000) . '[IPv6:'],
        ];
    }

    public function testParsingDisplayNameBeyondPcreLimit()
    {
        $name = 'ACME: ' . str_repeat('(', 1100000);

        $this->assertCount(0, $this->rfc822->parseAddressList($name . ' <a@example.com>'));
    }

    public function testParsingGroupAfterUnclosedCommentsInDisplayNames()
    {
        $list = str_repeat('ACME: (News <a@example.com>, ', 5);
        $group = 'Group: b@example.com;';

        $this->assertEquals(
            $group,
            strval($this->rfc822->parseAddressList($list . $group)[5])
        );
    }

    public function testParsingSimpleString()
    {
        $email = 'Test';

        $ob = $this->rfc822->parseAddressList($email);

        $this->assertEquals(
            1,
            count($ob)
        );

        $this->assertEquals(
            $email,
            $ob[0]->mailbox
        );

        $this->assertEquals(
            $email,
            (string) $ob[0]
        );
    }

    public function testParsingPersonalPartWithQuotes()
    {
        $email = '"Test \\"F-oo\\" Bar" <foo@example.com>';

        $ob = new Horde_Mail_Rfc822_Address($email);

        $this->assertEquals(
            '"Test \"F-oo\" Bar" <foo@example.com>',
            $ob->writeAddress()
        );

        $this->assertEquals(
            $email,
            $ob->writeAddress(true)
        );
    }

    public function testParsingPersonalPartWithCommas()
    {
        $email = "\"Foo, Bar\" <foo@example.com>";

        $ob = $this->rfc822->parseAddressList($email);

        $this->assertEquals(
            $email,
            $ob->writeAddress(true)
        );

        $ob = $this->rfc822->parseAddressList($email, [
            'validate' => true,
        ]);

        $this->assertEquals(
            $email,
            $ob->writeAddress(true)
        );
    }

    public function testParseOfGroupObject()
    {
        $email = 'Test: foo@example.com, bar@example.com;';
        $ob = $this->rfc822->parseAddressList($email);
        $ob2 = $this->rfc822->parseAddressList($ob);

        $this->assertEquals(
            2,
            count($ob2)
        );
    }

    public function testDefaultDomain()
    {
        $address = 'foo@example2.com';
        $result = $this->rfc822->parseAddressList($address, [
            'default_domain' => 'example.com',
        ]);

        $this->assertEquals(
            'foo@example2.com',
            strval($result)
        );

        $address = 'foo';
        $result = $this->rfc822->parseAddressList($address, [
            'default_domain' => 'example.com',
        ]);

        $this->assertEquals(
            'foo@example.com',
            strval($result)
        );
    }

    #[DataProvider('bareMailboxWithoutDefaultDomainProvider')]
    public function testBareMailboxWithoutDefaultDomainWithoutValidating($addr)
    {
        $res = $this->rfc822->parseAddressList($addr, [
            'default_domain' => null,
        ]);

        $this->assertEquals(
            'foo',
            $res[0]->mailbox
        );
        $this->assertNull($res[0]->host);
    }

    #[DataProvider('bareMailboxWithoutDefaultDomainProvider')]
    public function testBareMailboxWithoutDefaultDomainWhenValidating($addr)
    {
        $this->expectException('Horde_Mail_Exception');

        $this->rfc822->parseAddressList($addr, [
            'default_domain' => null,
            'validate' => true,
        ]);
    }

    public static function bareMailboxWithoutDefaultDomainProvider()
    {
        return [
            ['foo'],
            ['foo@'],
        ];
    }

    public function testDigitZeroInAddress()
    {
        $ob = $this->rfc822->parseAddressList('user0@example.com', [
            'validate' => true,
        ]);
        $this->assertEquals(1, count($ob));
        $this->assertEquals('user0', $ob[0]->mailbox);
        $this->assertEquals('example.com', $ob[0]->host);

        $ob = $this->rfc822->parseAddressList('0@example.com', [
            'validate' => true,
        ]);
        $this->assertEquals(1, count($ob));
        $this->assertEquals('0', $ob[0]->mailbox);

        $ob = $this->rfc822->parseAddressList('test@host0.example.com', [
            'validate' => true,
        ]);
        $this->assertEquals(1, count($ob));
        $this->assertEquals('host0.example.com', $ob[0]->host);
    }

    /**
     * Passing a Horde_Mail_Rfc822_Address object must not destructure it.
     * Regression: PR #16 used (array) cast which converts object properties
     * into array entries, causing trim() to receive the $comment array.
     */
    public function testParseAddressListWithAddressObject()
    {
        $addr = new Horde_Mail_Rfc822_Address('test@example.com');
        $result = $this->rfc822->parseAddressList($addr);

        $this->assertEquals(1, count($result));
        $this->assertEquals('test', $result[0]->mailbox);
        $this->assertEquals('example.com', $result[0]->host);
    }

    /**
     * Empty Horde_Mail_Rfc822_Address (from empty string) must not throw.
     * This is the Identity::verify() path when from_addr is empty.
     * The object is still added to the list (as an invalid address).
     */
    public function testParseAddressListWithEmptyAddressObject()
    {
        $addr = new Horde_Mail_Rfc822_Address('');
        $result = $this->rfc822->parseAddressList($addr, [
            'validate' => true,
        ]);

        $this->assertEquals(1, count($result));
        $this->assertFalse($result[0]->valid);
    }

    /**
     * Passing null must not throw — returns an empty list.
     * Triggered e.g. by Turba contacts without email.
     */
    public function testParseAddressListWithNull()
    {
        $result = $this->rfc822->parseAddressList(null);

        $this->assertEquals(0, count($result));
    }

    /**
     * Passing an array containing null values must skip them gracefully.
     */
    public function testParseAddressListWithNullInArray()
    {
        $result = $this->rfc822->parseAddressList([null, 'test@example.com']);

        $this->assertEquals(1, count($result));
        $this->assertEquals('test', $result[0]->mailbox);
    }

    /**
     * Passing an array with a mix of strings and Address objects.
     */
    public function testParseAddressListMixedArray()
    {
        $addr = new Horde_Mail_Rfc822_Address('first@example.com');
        $result = $this->rfc822->parseAddressList([$addr, 'second@example.com']);

        $this->assertEquals(2, count($result));
        $this->assertEquals('first', $result[0]->mailbox);
        $this->assertEquals('second', $result[1]->mailbox);
    }

    /**
     * Passing a Horde_Mail_Rfc822_Address object with validate=true.
     */
    public function testParseAddressListWithAddressObjectValidated()
    {
        $addr = new Horde_Mail_Rfc822_Address('valid@example.com');
        $result = $this->rfc822->parseAddressList($addr, [
            'validate' => true,
        ]);

        $this->assertEquals(1, count($result));
        $this->assertEquals('valid', $result[0]->mailbox);
    }

}
