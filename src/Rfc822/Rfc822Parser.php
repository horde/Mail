<?php

/**
 * Copyright (c) 2001-2010, Richard Heyes
 * Copyright (c) 2002-2011, Timo Sirainen
 * Copyright 2011-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (BSD). If you
 * did not receive this file, see http://www.horde.org/licenses/bsd.
 *
 * @author    Richard Heyes <richard@phpguru.org>
 * @author    Chuck Hagenbuch <chuck@horde.org>
 * @author    Michael Slusarz <slusarz@horde.org>
 * @author    Timo Sirainen <tss@iki.fi>
 * @category  Horde
 * @license   http://www.horde.org/licenses/bsd New BSD License
 * @package   Mail
 */

declare(strict_types=1);

namespace Horde\Mail\Rfc822;

use Horde\EventDispatcher\NullEventDispatcher;
use Horde\Mail\Rfc2047;
use Horde\Mail\Rfc822\Event\AddressParsed;
use Horde\Mail\Rfc822\Event\GroupParsed;
use Horde\Mail\Rfc822\Event\ParseError;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;
use Exception;
use Horde_Idna;

final class Rfc822Parser
{
    use Rfc822CharacterRules;

    private readonly EventDispatcherInterface $eventDispatcher;
    private readonly Rfc822ParserConfig $config;

    private array $activeComments = [];
    private ValidationMode $activeValidation;
    private AddressList $listob;
    private int $activeLimit;

    /**
     * Start of the last group member that was read. If its group fails, a group that
     * starts before this position would normally fail at the same place.
     */
    private int $noGroupBefore;

    /**
     * Number of characters that may still be read twice, so that long lists don't
     * take quadratic time. If a group turns out to be a name with a colon, the
     * parser goes back to its start. quotedEnd() reads quoted strings and their
     * comments in advance. Once nothing is left, no more groups are read.
     */
    private int $rereadLeft;

    /** Start and end of the last search of findAngleAddr(), kept for reuse. */
    private array $searched;

    /**
     * Start of each quoted string that quotedEnd() has read last => position after
     * all of them and their comments. Kept for reuse.
     */
    private array $quotedEnds;

    /** Start and end of the last atom that phraseEnd() has found, kept for reuse. */
    private array $atom;

    private const ENCODE_FILTER = "\0\1\2\3\4\5\6\7\10\12\13\14\15\16\17\20\21\22\23\24\25\26\27\30\31\32\33\34\35\36\37\"(),:;<>@[\\]\177";

    public function __construct(?Rfc822ParserConfig $config = null)
    {
        $this->config = $config ?? new Rfc822ParserConfig();
        $this->eventDispatcher = $this->config->eventDispatcher ?? new NullEventDispatcher();
    }

    public function parseAddressList(
        string $input,
        ?Rfc822ParserConfig $config = null,
    ): AddressList {
        $cfg = $config ?? $this->config;

        $this->activeValidation = $cfg->validation;
        $this->activeLimit = $cfg->limit > 0 ? $cfg->limit : -1;
        $this->listob = new AddressList();

        $input = rtrim(trim($input), ',');
        if ($input === '') {
            $result = $this->listob;
            unset($this->listob);
            return $result;
        }

        $this->data = $input;
        $this->dataLen = strlen($input);
        $this->ptr = 0;
        $this->noGroupBefore = 0;
        $this->rereadLeft = 100000 + 10 * $this->dataLen;
        $this->searched = ['start' => -1, 'end' => -1];
        $this->quotedEnds = [];
        $this->atom = ['start' => -1, 'end' => -1];

        $this->parseAddressListInternal($cfg);

        $result = $this->listob;
        unset($this->listob);
        return $result;
    }

    public static function quoteAddress(string $str): string
    {
        $filter = self::ENCODE_FILTER . "\11\40";
        return self::quoteString($str, $filter);
    }

    public static function quotePersonal(string $str): string
    {
        $filter = self::ENCODE_FILTER . '.';
        return self::quoteString($str, $filter);
    }

    public static function quoteComment(string $str): string
    {
        $filter = "\0\1\2\3\4\5\6\7\10\12\13\14\15\16\17\20\21\22\23\24\25\26\27\30\31\32\33\34\35\36\37\50\51\134\177";
        return self::quoteString($str, $filter);
    }

    public static function trimAddress(string $address): string
    {
        $address = trim($address);
        return (isset($address[0]) && $address[0] === '<' && str_ends_with($address, '>'))
            ? substr($address, 1, -1)
            : $address;
    }

    public static function approximateCount(string $data): int
    {
        return count(preg_split('/(?<!\\\\),/', $data));
    }

    /**
     * @return array{0: string, 1: string}|false
     */
    public static function isValidInetAddress(string $data, bool $strict = false): array|false
    {
        $regex = $strict
            ? '/^([.0-9a-z_+-]+)@(([0-9a-z-]+\.)+[0-9a-z]{2,})$/i'
            : '/^([*+!.&#$|\'\\%\/0-9a-z^_`{}=?~:-]+)@(([0-9a-z-]+\.)+[0-9a-z]{2,})$/i';

        return preg_match($regex, trim($data), $matches)
            ? [$matches[1], $matches[2]]
            : false;
    }

    private function validationMode(): ValidationMode
    {
        return $this->activeValidation;
    }

    private static function quoteString(string $str, string $filter): string
    {
        $str = trim($str);
        if ($str !== '' && $str[0] === '"' && str_ends_with($str, '"')) {
            $str = stripslashes(substr($str, 1, -1));
        }

        return (strcspn($str, $filter) !== strlen($str))
            ? '"' . addcslashes($str, '\\"') . '"'
            : $str;
    }

    private function parseAddressListInternal(Rfc822ParserConfig $cfg): void
    {
        while (($this->curr() !== false) && ($this->activeLimit-- !== 0)) {
            try {
                $this->parseAddress($cfg);
            } catch (ParseException $e) {
                if ($this->activeValidation !== ValidationMode::Lenient) {
                    throw $e;
                }
                $this->eventDispatcher->dispatch(new ParseError(
                    $e->getMessage(),
                    ['position' => $this->ptr, 'input' => $this->data, 'error' => $e->getMessage()],
                ));
                ++$this->ptr;
            }

            switch ($this->curr()) {
                case ',':
                    $this->skipLwsp(true);
                    break;

                case false:
                    break;

                default:
                    if ($this->activeValidation !== ValidationMode::Lenient) {
                        throw new ParseException('Error when parsing address list.');
                    }
                    break;
            }
        }
    }

    private function parseAddress(Rfc822ParserConfig $cfg): void
    {
        $start = $this->ptr;
        try {
            if ($this->parseGroup($cfg)) {
                return;
            }
        } catch (ParseException $e) {
            /* In lenient mode, if an unterminated "group" is actually a
             * name-addr with an unencoded ':' in the display-name (e.g.
             * "ACME : The professional network <addr>"), recover by
             * rewinding and falling back to parseMailbox below. The
             * fallback only triggers if findAngleAddr() finds a '<'. */
            if ($this->activeValidation !== ValidationMode::Lenient
                || $this->findAngleAddr($start) === null) {
                throw $e;
            }
            $this->rereadLeft -= $this->ptr - $start;
        }
        $this->ptr = $start;
        $mbox = $this->parseMailbox($cfg);
        if ($mbox !== null) {
            $this->listob->add($mbox);
        }
    }

    /**
     * Returns the position where parsePhrase() would stop in lenient mode,
     * without moving there: after the quoted strings and the atom that follows
     * them, which goes up to the next ',', '<' or ':'.
     *
     * @throws ParseException
     */
    private function phraseEnd(): int
    {
        if ($this->curr() === '.') {
            return $this->ptr;
        }

        $end = $this->quotedEnd($this->ptr);
        if ($end > $this->ptr && !$this->isAtext(substr($this->data, $end, 1))) {
            return $end;
        }

        if ($end < $this->atom['start'] || $end > $this->atom['end']) {
            $this->atom = ['start' => $end, 'end' => $end + strcspn($this->data, ',<:', $end)];
        }

        return $this->atom['end'];
    }

    /**
     * Returns the position after the quoted strings that start at $from and their
     * comments, or $from if there are none.
     */
    private function quotedEnd(int $from): int
    {
        if (substr($this->data, $from, 1) !== '"') {
            return $from;
        }

        if (!isset($this->quotedEnds[$from])) {
            $ptr = $this->ptr;
            $comments = $this->activeComments;
            $this->activeComments = [];
            $this->ptr = $from;
            $starts = [];
            $str = '';

            do {
                $starts[] = $this->ptr;
                $this->traitParseQuotedString($str);
            } while ($this->curr() === '"');

            $this->quotedEnds = array_fill_keys($starts, $this->ptr);
            $this->rereadLeft -= $this->ptr - $from;
            $this->ptr = $ptr;
            $this->activeComments = $comments;
        }

        return $this->quotedEnds[$from];
    }

    /**
     * Returns the position of the first '<' between $from and the next ',' or
     * ';', or null if there is none. Skips quoted strings, and comments without
     * '<' or other comments in them. A quoted string starts at the start of a word
     * and ends at the end of one, so that the quote in '27" TVs' doesn't start one.
     */
    private function findAngleAddr(int $from): ?int
    {
        $from = $this->quotedEnd($from);

        if ($from < $this->searched['start'] || $from > $this->searched['end']) {
            $regex = '/\G(?:(?<![^\s:])"(?!\s)(?:[^"\\\\]++|\\\\.)*+"(?!\w)|\([^()<]*+\)|["(]|[^<,;"(]++)*+/s';
            // PCRE fails at too many quotes or '('. The rest of the list then has no result.
            $this->searched = [
                'start' => $from,
                'end' => preg_match($regex, $this->data, $match, 0, $from)
                    ? $from + strlen($match[0])
                    : $this->dataLen,
            ];
            $this->rereadLeft -= $this->searched['end'] - $from;
        }

        $end = $this->searched['end'];

        return substr($this->data, $end, 1) === '<' ? $end : null;
    }

    private function parseGroup(Rfc822ParserConfig $cfg): bool
    {
        if ($this->ptr < $this->noGroupBefore
            || $this->rereadLeft < 0) {
            return false;
        }

        if ($this->activeValidation === ValidationMode::Lenient
            && substr($this->data, $this->phraseEnd(), 1) !== ':') {
            return false;
        }

        $groupname = '';
        $this->parsePhrase($groupname);

        if ($this->curr(true) !== ':') {
            return false;
        }

        $addresses = AddressList::addressesOnly();

        $this->skipLwsp();

        while (($chr = $this->curr()) !== false) {
            if ($chr === ';') {
                ++$this->ptr;

                if ($addresses->count() > 0) {
                    $group = new Group($groupname, $addresses);
                    $this->listob->add($group);

                    $this->eventDispatcher->dispatch(new GroupParsed(
                        'Group parsed: ' . $groupname,
                        ['groupname' => $groupname, 'count' => $group->count()],
                    ));
                }

                return true;
            }

            $this->noGroupBefore = $this->ptr;
            $mbox = $this->parseMailbox($cfg);
            if ($mbox !== null) {
                $addresses->add($mbox);
            }

            switch ($this->curr()) {
                case ',':
                    $this->skipLwsp(true);
                    break;

                case ';':
                    break;

                default:
                    break 2;
            }
        }

        throw new ParseException('Error when parsing group.');
    }

    private function parseMailbox(Rfc822ParserConfig $cfg): ?Address
    {
        $this->activeComments = [];
        $start = $this->ptr;

        $ob = $this->parseNameAddr($cfg);
        if ($ob === null) {
            $this->activeComments = [];
            $this->ptr = $start;
            $ob = $this->parseAddrSpec($cfg);
        }

        if ($ob !== null && $this->activeComments !== []) {
            $ob = new Address(
                mailbox: $ob->mailbox,
                host: $ob->host,
                personal: $ob->personal,
                comments: $this->activeComments,
            );
        }

        if ($ob !== null) {
            $this->eventDispatcher->dispatch(new AddressParsed(
                'Address parsed: ' . $ob->bareAddress(),
                [
                    'mailbox' => $ob->mailbox,
                    'host' => $ob->host,
                    'personal' => $ob->personal,
                ],
            ));
        }

        return $ob;
    }

    private function parseNameAddr(Rfc822ParserConfig $cfg): ?Address
    {
        $end = 0;

        if ($this->activeValidation === ValidationMode::Lenient) {
            $phraseEnd = $this->phraseEnd();
            $chr = substr($this->data, $phraseEnd, 1);
            // A ',' ends the address, even in quotes in the middle of a name.
            if ($chr === ',') {
                return null;
            }

            /* In lenient mode, tolerate disallowed characters (e.g. ':') in the
             * display-name: it goes up to the next angle-addr. */
            $end = $chr === '<' ? $phraseEnd : $this->findAngleAddr($this->ptr);
            // A '<' before the end of the phrase is in a comment.
            if ($end === null || $end < $phraseEnd) {
                return null;
            }
        }

        $personal = '';
        $this->parsePhrase($personal);

        if ($this->ptr < $end) {
            // The phrase doesn't contain the whitespace after it.
            if ($this->ptr > 0 && ctype_space($this->data[$this->ptr - 1])) {
                $personal .= ' ';
            }
            $personal = trim($personal . substr($this->data, $this->ptr, $end - $this->ptr));
            $this->ptr = $end;
        }

        $ob = $this->parseAngleAddr($cfg);
        if ($ob === null) {
            return null;
        }

        if ($personal !== '') {
            $decoded = $this->decodePersonal($personal);
            $ob = new Address(
                mailbox: $ob->mailbox,
                host: $ob->host,
                personal: $decoded,
                comments: $ob->comments,
            );
        }

        return $ob;
    }

    private function parseAddrSpec(Rfc822ParserConfig $cfg): Address
    {
        $localPart = $this->parseLocalPart();

        $host = null;
        if ($this->curr() === '@') {
            try {
                $domain = '';
                $this->traitParseDomain($domain);
                if ($domain !== '') {
                    $host = $this->normalizeHost($domain);
                }
            } catch (ParseException $e) {
                if ($this->activeValidation !== ValidationMode::Lenient) {
                    throw $e;
                }
            }
        }

        if ($host === null) {
            if ($cfg->defaultDomain !== null) {
                $host = $cfg->defaultDomain;
            } elseif ($this->activeValidation !== ValidationMode::Lenient) {
                throw new ParseException('Address is missing domain.');
            }
        }

        return new Address(mailbox: $localPart, host: $host);
    }

    private function parseLocalPart(): string
    {
        $curr = $this->curr();
        if ($curr === false) {
            throw new ParseException('Error when parsing local part.');
        }

        $str = '';
        if ($curr === '"') {
            $this->traitParseQuotedString($str);
        } else {
            $this->traitParseDotAtom($str, ',;@');
        }

        return $str;
    }

    private function parseAngleAddr(Rfc822ParserConfig $cfg): ?Address
    {
        if ($this->curr() !== '<') {
            return null;
        }

        $this->skipLwsp(true);

        if ($this->curr() === '@') {
            $this->parseDomainListRoute();
            if ($this->curr() !== ':') {
                throw new ParseException('Invalid route.');
            }
            $this->skipLwsp(true);
        }

        $ob = $this->parseAddrSpec($cfg);

        if ($this->curr() !== '>') {
            throw new ParseException('Error when parsing angle address.');
        }

        $this->skipLwsp(true);

        return $ob;
    }

    private function parseDomainListRoute(): array
    {
        $route = [];

        while ($this->curr() !== false) {
            $str = '';
            $this->traitParseDomain($str);
            $route[] = '@' . $str;

            $this->skipLwsp();
            if ($this->curr() !== ',') {
                return $route;
            }
            ++$this->ptr;
        }

        throw new ParseException('Invalid domain list.');
    }

    private function parsePhrase(string &$phrase): void
    {
        $curr = $this->curr();
        if ($curr === false || $curr === '.') {
            return;
        }

        do {
            if ($curr === '"') {
                $this->traitParseQuotedString($phrase);
            } else {
                $this->traitParseAtomOrDot($phrase);
            }

            $curr = $this->curr();
            if ($curr === false
                || ($curr !== '"'
                    && $curr !== '.'
                    && !$this->isAtext($curr))) {
                break;
            }

            $phrase .= ' ';
        } while ($this->ptr < $this->dataLen);

        $this->skipLwsp();
    }

    private function decodePersonal(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        try {
            return Rfc2047::decode($value);
        } catch (Throwable $e) {
            $this->eventDispatcher->dispatch(new ParseError(
                'Failed to decode personal part: ' . $e->getMessage(),
                ['position' => $this->ptr, 'input' => $value, 'error' => $e->getMessage()],
            ));
            return $value;
        }
    }

    private function normalizeHost(string $host): string
    {
        try {
            return Horde_Idna::decode($host);
        } catch (Exception $e) {
            return $host;
        }
    }
}
