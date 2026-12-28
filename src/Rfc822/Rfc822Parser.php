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

    /** The last search of find() for each set of characters: its start and result. */
    private array $found;

    /**
     * Reading a group failed at this position. Groups that start in front of it aren't closed
     * either, so they aren't tried. Trying each entry as a group would take quadratic time.
     */
    private int $noGroupUntil;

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

        // A line break is only valid in front of white space.
        if ($this->activeValidation !== ValidationMode::Lenient && preg_match('/\r(?!\n)|\n(?![ \t])/', $input)) {
            throw new ParseException('Invalid line break in address list.');
        }

        $this->data = $input;
        $this->dataLen = strlen($input);
        $this->ptr = 0;
        $this->outline = $this->activeValidation === ValidationMode::Lenient ? $this->buildOutline() : '';
        $this->found = [];
        $this->noGroupUntil = 0;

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
        $this->skipEmptyElements();

        while (($this->curr() !== false) && ($this->activeLimit-- !== 0)) {
            $start = $this->ptr;
            try {
                $this->parseAddress($cfg);
            } catch (ParseException $e) {
                $this->skipInvalidEntry($e, $start);
            }

            if ($this->skipEmptyElements() === 0 && $this->curr() !== false
                && $this->activeValidation !== ValidationMode::Lenient) {
                throw new ParseException('Error when parsing address list.');
            }
        }
    }

    /**
     * Goes on where reading an entry failed, but at least one character after its start. If
     * it isn't lenient mode, the exception is thrown again.
     */
    private function skipInvalidEntry(ParseException $e, int $start): void
    {
        if ($this->activeValidation !== ValidationMode::Lenient) {
            throw $e;
        }
        $this->eventDispatcher->dispatch(new ParseError(
            $e->getMessage(),
            ['position' => $this->ptr, 'input' => $this->data, 'error' => $e->getMessage()],
        ));
        $this->ptr = max($this->ptr, $start + 1);
    }

    /**
     * Skips white space, comments and any number of separators. Comments that are left in
     * $activeComments belong to the next address.
     *
     * @return int  The number of separators.
     */
    private function skipEmptyElements(bool $inGroup = false): int
    {
        $separators = ',';
        if ($this->activeValidation === ValidationMode::Lenient) {
            // Tolerate a stray '>' and, between addresses, a ';'.
            $separators = $inGroup ? ',>' : ',;>';
        }

        for ($count = 0; ; ++$count) {
            $this->activeComments = [];
            $this->skipLwsp($count > 0);

            $curr = $this->curr();
            if ($curr === false || !str_contains($separators, $curr)) {
                return $count;
            }
        }
    }

    private function parseAddress(Rfc822ParserConfig $cfg): void
    {
        $start = $this->ptr;
        $comments = $this->activeComments;
        if ($this->parseGroup($cfg)) {
            return;
        }
        $this->ptr = $start;
        $this->activeComments = $comments;
        $mbox = $this->parseMailbox($cfg);
        if ($mbox !== null) {
            $this->listob->add($mbox);
        }
    }

    /**
     * Returns whether the text up to the next ':' can only be the name of a group: there is
     * no separator or '@' in front of the ':', and it isn't part of a name in front of a '<'.
     */
    private function startsWithGroupName(int $from): bool
    {
        return $this->find(':', $from) < $this->find(',;@', $from)
            && substr($this->data, $this->findNameEnd($from), 1) !== '<';
    }

    /**
     * Returns the data with quoted strings and text in square brackets overwritten with
     * "\0", comments with spaces and encoded words with "=", so that all positions stay the
     * same. A quote, parenthesis or square bracket that isn't closed stays as it is, and so
     * do square brackets with a "<" in them and encoded words with a "@", "<" or ">" in them,
     * because these can be addresses.
     */
    private function buildOutline(): string
    {
        // Start and end of each text to overwrite. Every quote is stored as an end and as a new
        // start (1 to 2, 2 to 3, 3 to 4), because some can be in a comment. The foreach below
        // leaves out what overlaps (2 to 3).
        $ends = [];
        $quote = $bracket = null;
        $parentheses = [];

        for ($i = 0; ($i += strcspn($this->data, '"()[]<=\\', $i)) < $this->dataLen; ++$i) {
            switch ($this->data[$i]) {
                case '"':
                    if ($quote !== null) {
                        $ends[$quote] = $i;
                    }
                    $quote = $i;
                    break;

                case '(':
                    $parentheses[] = $i;
                    break;

                case ')':
                    if ($parentheses !== []) {
                        $ends[array_pop($parentheses)] = $i;
                    }
                    break;

                case '[':
                    $bracket = $i;
                    break;

                case ']':
                    if ($bracket !== null) {
                        $ends[$bracket] = $i;
                    }
                    // no break
                case '<':
                    $bracket = null;
                    break;

                case '=':
                    if (preg_match('/\G=\?[^\s?<>@]++\?[bq]\?[^\s?<>@]*+\?=/i', $this->data, $match, 0, $i)) {
                        $ends[$i] = $i + strlen($match[0]) - 1;
                    }
                    break;

                case '\\':
                    ++$i;
                    break;
            }
        }

        ksort($ends);
        $outline = '';

        foreach ($ends as $start => $end) {
            $done = strlen($outline);
            if ($start >= $done) {
                $mark = match ($this->data[$start]) {
                    '(' => ' ',
                    '=' => '=',
                    default => "\0",
                };
                $outline .= substr($this->data, $done, $start - $done) . str_repeat($mark, $end + 1 - $start);
            }
        }

        return $outline . substr($this->data, strlen($outline));
    }

    /**
     * Returns the position of the '<', ',' or ';' that ends a name. A ';' in front of the
     * first ',', '<' or '@' is part of the name.
     */
    private function findNameEnd(int $from): int
    {
        return $this->find('<,;', $this->find(',<@', $from));
    }

    /**
     * Returns the position of the next of these characters in the outline, or the end
     * of the data. The last result is kept, because many addresses can share it.
     */
    private function find(string $chars, int $from): int
    {
        [$start, $end] = $this->found[$chars] ?? [0, -1];
        if ($from < $start || $from > $end) {
            $end = $from + strcspn($this->outline, $chars, $from);
            $this->found[$chars] = [$from, $end];
        }

        return $end;
    }

    private function parseGroup(Rfc822ParserConfig $cfg): bool
    {
        if ($this->ptr < $this->noGroupUntil) {
            return false;
        }

        $lenient = $this->activeValidation === ValidationMode::Lenient;
        $start = $this->ptr;
        $groupname = $this->parseDisplayName(':');

        if ($groupname === null || ($this->ptr === $start && !$lenient)) {
            return false;
        }

        $addresses = AddressList::addressesOnly();
        // Where the list goes on if the group isn't closed: after its first error (an invalid
        // entry, or a missing or extra comma), or at its first entry if another group follows.
        $retry = null;
        $first = ++$this->ptr;

        // The ':' counts as the comma in front of the first entry.
        $count = 1 + $this->skipEmptyElements(true);
        while (($curr = $this->curr()) !== ';') {
            // A group can't contain another one, so this one isn't closed.
            $isGroup = $lenient && $this->startsWithGroupName($this->ptr);
            if ($curr === false || $isGroup || ($count === 0 && !$lenient)) {
                $this->noGroupUntil = $this->ptr;
                /* In lenient mode, an unterminated "group" can be a name-addr with an
                 * unencoded ':' in the display-name (e.g. "ACME : The professional network
                 * <addr>"), or an address with a ':' after it ("a@example.com:25"). */
                if ($lenient && !$this->startsWithGroupName($start)) {
                    return false;
                }
                $this->ptr = $isGroup ? $first : ($retry ?? $this->ptr);
                throw new ParseException('Error when parsing group.');
            }
            if ($count !== 1) {
                $retry ??= $this->ptr;
            }

            $entry = $this->ptr;
            try {
                $mbox = $this->parseMailbox($cfg);
                if ($mbox !== null) {
                    $addresses->add($mbox);
                }
            } catch (ParseException $e) {
                $this->skipInvalidEntry($e, $entry);
                $retry ??= $this->ptr;
            }
            $count = $this->skipEmptyElements(true);
        }

        $this->skipLwsp(true);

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

    private function parseMailbox(Rfc822ParserConfig $cfg): ?Address
    {
        $start = $this->ptr;
        $comments = $this->activeComments;

        $ob = $this->parseNameAddr($cfg);
        if ($ob === null) {
            $this->activeComments = $comments;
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
        $personal = $this->parseDisplayName('<');
        if ($personal === null) {
            return null;
        }

        $ob = $this->parseAngleAddr($cfg);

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

    /**
     * Reads a phrase up to $delimiter, or returns null if there is none. In lenient
     * mode, tolerate disallowed characters (e.g. ':') in it: if the phrase ends early,
     * the text up to $delimiter is added with its quotes and comments.
     *
     * @throws ParseException
     */
    private function parseDisplayName(string $delimiter): ?string
    {
        $end = 0;
        if ($this->activeValidation === ValidationMode::Lenient) {
            $end = $this->find($delimiter, $this->ptr);
            if ($end === $this->dataLen || $end > $this->findNameEnd($this->ptr)) {
                return null;
            }
        }

        $name = '';
        $this->parsePhrase($name);

        if ($this->ptr < $end) {
            // The phrase doesn't contain the whitespace after it.
            if ($this->ptr > 0 && ctype_space($this->data[$this->ptr - 1])) {
                $name .= ' ';
            }
            $name = trim($name . $this->readUnfolded($end));
        }

        return $this->curr() === $delimiter ? $name : null;
    }

    private function parseAddrSpec(Rfc822ParserConfig $cfg): Address
    {
        $localPart = $this->parseLocalPart();

        $host = null;
        if ($this->curr() === '@') {
            $domain = $this->parseDomain();
            if ($domain !== '') {
                $host = $this->normalizeHost($domain);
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
        $str = '';

        if ($this->activeValidation !== ValidationMode::Lenient) {
            $this->traitParseDotAtom($str, true);
            return $str;
        }

        $valid = $this->tryDotAtom('@,;>', true);
        if ($valid !== null) {
            return $valid;
        }
        if ($this->curr() === '"') {
            $this->traitParseQuotedString($str);
            return $str;
        }

        $end = $this->find('@,;>', $this->ptr);
        if ($end === $this->ptr) {
            throw new ParseException('Error when parsing local part.');
        }

        return $this->readUnfolded($end);
    }

    private function parseDomain(): string
    {
        $str = '';

        if ($this->activeValidation !== ValidationMode::Lenient) {
            $this->traitParseDomain($str);
            return $str;
        }

        $this->skipLwsp(true);
        if ($this->curr() === '[' && $this->isClosed()) {
            $this->traitParseDomainLiteral($str);
            return $str;
        }

        $valid = $this->tryDotAtom(',;>');
        if ($valid !== null) {
            return $valid;
        }

        // The domain can start with a quoted string (a@"example.com"), but a later one ends it.
        $quoted = strspn($this->outline, "\0", $this->ptr);
        $str = $this->readUnfolded($this->find(";,> \n\r\t\0", $this->ptr + $quoted));
        $this->skipLwsp();

        return $str;
    }

    /**
     * Reads a dot-atom that ends in front of one of these characters or at the end of the
     * data. If there is none, it returns null and doesn't move.
     */
    private function tryDotAtom(string $followers, bool $quotedStrings = false): ?string
    {
        $start = $this->ptr;
        $comments = $this->activeComments;
        $str = '';

        try {
            $this->traitParseDotAtom($str, $quotedStrings);
            if ($this->curr() === false || str_contains($followers, $this->outline[$this->ptr])) {
                return $str;
            }
        } catch (ParseException) {
        }

        $this->ptr = $start;
        $this->activeComments = $comments;

        return null;
    }

    /** Reads the text up to $end without any rules, only white space becomes one space. */
    private function readUnfolded(int $end): string
    {
        $str = substr($this->data, $this->ptr, $end - $this->ptr);
        $this->ptr = $end;

        return preg_replace('/[ \n\r\t]+/', ' ', $str);
    }

    private function parseAngleAddr(Rfc822ParserConfig $cfg): Address
    {
        $this->skipLwsp(true);

        if ($this->curr() === '@' || $this->curr() === ',') {
            $this->parseDomainListRoute();
        }

        // A quoted address without a domain is kept, e.g. Bob <"a@example.com">.
        $quoted = $this->curr() === '"';
        $ob = $this->parseAddrSpec($cfg);

        if (($ob->host === null && !$quoted) || $this->curr() !== '>') {
            throw new ParseException('Error when parsing angle address.');
        }

        $this->skipLwsp(true);

        return $ob;
    }

    private function parseDomainListRoute(): void
    {
        $domains = '';

        do {
            if ($this->curr() === ',') {
                $this->skipLwsp(true);
            }
            if ($this->curr() === '@') {
                $this->traitParseDomain($domains);
            }
        } while ($this->curr() === ',');

        if ($domains === '' || $this->curr() !== ':') {
            throw new ParseException('Invalid route.');
        }
        $this->skipLwsp(true);
    }

    private function parsePhrase(string &$phrase): void
    {
        $curr = $this->curr();
        if ($curr === '.') {
            return;
        }

        while ($curr !== false && ($curr === '"' ? $this->isClosed() : $this->isAtext($curr))) {
            if ($phrase !== '') {
                $phrase .= ' ';
            }
            if ($curr === '"') {
                $this->traitParseQuotedString($phrase);
            } else {
                $this->traitParseAtomOrDot($phrase);
            }
            $curr = $this->curr();
        }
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
