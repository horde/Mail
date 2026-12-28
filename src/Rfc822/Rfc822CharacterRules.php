<?php

/**
 * Copyright (c) 2001-2010, Richard Heyes
 * Copyright (c) 2002-2011, Timo Sirainen
 * Copyright 2011-2026 Horde LLC (http://www.horde.org/)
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

trait Rfc822CharacterRules
{
    private string $data = '';
    private int $dataLen = 0;
    private int $ptr = 0;

    /**
     * Copy of the data to find delimiters in, see Rfc822Parser::buildOutline(). Empty except
     * in lenient mode.
     */
    private string $outline = '';

    abstract private function validationMode(): ValidationMode;

    private function curr(bool $advance = false): string|false
    {
        return ($this->ptr >= $this->dataLen)
            ? false
            : $this->data[$advance ? $this->ptr++ : $this->ptr];
    }

    private function isAtext(string $chr): bool
    {
        $ord = ($chr === '') ? 0 : ord($chr);

        if ($ord > 127) {
            return $this->validationMode() !== ValidationMode::Strict;
        }

        if ($ord <= 32) {
            return false;
        }

        return match ($ord) {
            34, 40, 41, 44, 58, 59, 60, 62, 64, 91, 92, 93, 127 => false,
            default => true,
        };
    }

    /**
     * Returns whether the quote, parenthesis or square bracket at this position is closed and
     * not in an encoded word. Otherwise it is a normal character in lenient mode. The other
     * modes don't check it.
     */
    private function isClosed(): bool
    {
        return $this->outline === '' || str_contains("\0 ", $this->outline[$this->ptr]);
    }

    private function skipLwsp(bool $advance = false): void
    {
        if ($advance) {
            ++$this->ptr;
        }

        while (($chr = $this->curr()) !== false) {
            switch ($chr) {
                case ' ':
                case "\n":
                case "\r":
                case "\t":
                    ++$this->ptr;
                    continue 2;

                case '(':
                    if (!$this->isClosed()) {
                        return;
                    }
                    $this->skipComment($this->activeComments);
                    break;

                default:
                    return;
            }
        }
    }

    private function skipComment(array &$comments): void
    {
        if ($this->curr(true) !== '(') {
            throw new ParseException('Error when parsing a comment.');
        }

        $comment = '';
        $level = 1;

        while (($chr = $this->curr(true)) !== false) {
            switch ($chr) {
                case '(':
                    ++$level;
                    break;

                case ')':
                    if (--$level === 0) {
                        $comments[] = $comment;
                        return;
                    }
                    break;

                case '\\':
                    if (($chr = $this->curr(true)) === false) {
                        break 2;
                    }
                    break;
            }

            $comment .= $chr;
        }

        throw new ParseException('Error when parsing a comment.');
    }

    private function traitParseQuotedString(string &$str): void
    {
        if ($this->curr() !== '"' || !$this->isClosed()) {
            throw new ParseException('Error when parsing a quoted string.');
        }
        ++$this->ptr;

        while (($chr = $this->curr(true)) !== false) {
            switch ($chr) {
                case '"':
                    $this->skipLwsp();
                    return;

                case "\n":
                    if (substr($str, -1) === "\r") {
                        $str = substr($str, 0, -1);
                    }
                    continue 2;

                case '\\':
                    if (($chr = $this->curr(true)) === false) {
                        break 2;
                    }
                    break;
            }

            $str .= $chr;
        }

        throw new ParseException('Error when parsing a quoted string.');
    }

    /** Reads atoms, or also quoted strings, with a "." between them. */
    private function traitParseDotAtom(string &$str, bool $quotedStrings = false): void
    {
        while (true) {
            if ($quotedStrings && $this->curr() === '"') {
                $this->traitParseQuotedString($str);
            } else {
                $start = $this->ptr;
                while (($chr = $this->curr()) !== false && $chr !== '.' && $this->isAtext($chr)) {
                    $str .= $chr;
                    ++$this->ptr;
                }
                if ($this->ptr === $start) {
                    throw new ParseException('Error when parsing dot-atom.');
                }
                $this->skipLwsp();
            }

            if ($this->curr() !== '.') {
                return;
            }
            $str .= '.';
            $this->skipLwsp(true);
        }
    }

    private function traitParseAtomOrDot(string &$str): void
    {
        while (($chr = $this->curr()) !== false && $this->isAtext($chr)) {
            $str .= $chr;
            ++$this->ptr;
        }

        $this->skipLwsp();
    }

    private function traitParseDomain(string &$str): void
    {
        if ($this->curr(true) !== '@') {
            throw new ParseException('Error when parsing domain.');
        }

        $this->skipLwsp();

        if ($this->curr() === '[') {
            $this->traitParseDomainLiteral($str);
        } else {
            $this->traitParseDotAtom($str);
        }
    }

    private function traitParseDomainLiteral(string &$str): void
    {
        if ($this->curr() !== '[' || !$this->isClosed()) {
            throw new ParseException('Error parsing domain literal.');
        }
        ++$this->ptr;

        $str .= '[';

        while (($chr = $this->curr(true)) !== false) {
            switch ($chr) {
                case ' ':
                case "\n":
                case "\r":
                case "\t":
                    continue 2;

                case '[':
                    break 2;

                case '\\':
                    $str .= $chr;
                    if (($chr = $this->curr(true)) === false) {
                        break 2;
                    }
                    break;

                case ']':
                    $str .= $chr;
                    $this->skipLwsp();
                    return;
            }

            $str .= $chr;
        }

        throw new ParseException('Error parsing domain literal.');
    }
}
