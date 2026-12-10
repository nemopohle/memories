<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Nemo Pohle
 * @license AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace OCA\Memories\Genealogy;

/**
 * Parser for GEDCOM 5.5 / 5.5.1 / 7.0 files.
 *
 * This is a general parser, not one written against a single example file.
 * Every line is turned into a {@see GedcomNode}, whatever its tag; unknown and
 * vendor specific tags (Ancestry writes `_APID`, `_MTTAG`, `_TREE`, ...) are
 * kept in the tree instead of being rejected. A line that cannot be understood
 * at all is recorded as a warning and skipped, so that one damaged line never
 * costs the user the whole import.
 *
 * The parser is deliberately free of any Nextcloud dependency so it can be
 * unit tested directly.
 */
final class GedcomParser
{
    /** Level 0 tags whose records we keep in full. */
    private const KEPT_RECORDS = ['HEAD', 'INDI', 'FAM', 'SOUR', 'REPO', 'OBJE', 'NOTE', 'SUBM', 'TRLR'];

    /**
     * Parse a GEDCOM file from disk.
     *
     * @throws \RuntimeException if the file cannot be read
     */
    public static function parseFile(string $path): GedcomDocument
    {
        $content = @file_get_contents($path);
        if (false === $content) {
            throw new \RuntimeException("Cannot read GEDCOM file: {$path}");
        }

        return self::parse($content);
    }

    /**
     * Parse the contents of a GEDCOM file.
     */
    public static function parse(string $content): GedcomDocument
    {
        /** @var string[] $warnings */
        $warnings = [];

        $content = self::decode($content, $warnings);

        /** @var GedcomNode[] $records Level 0 records in file order */
        $records = [];

        /** @var array<int, GedcomNode> $stack Node currently open at each level */
        $stack = [];

        $lineNo = 0;
        foreach (self::lines($content) as $line) {
            ++$lineNo;

            // Blank lines are common at the end of a file and between records
            if ('' === trim($line)) {
                continue;
            }

            $parsed = self::parseLine($line);
            if (null === $parsed) {
                if (\count($warnings) < 100) {
                    $warnings[] = "Line {$lineNo}: cannot parse \"".mb_substr(trim($line), 0, 60).'"';
                }

                continue;
            }

            [$level, $xref, $tag, $value] = $parsed;

            // CONC and CONT continue the value of the line above rather than
            // starting a node of their own.
            if ('CONC' === $tag || 'CONT' === $tag) {
                $parent = $stack[$level - 1] ?? null;
                if (null === $parent) {
                    continue; // continuation without anything to continue
                }

                $parent->value .= ('CONT' === $tag ? "\n" : '').$value;

                continue;
            }

            $node = new GedcomNode($tag, $value, $xref);

            if (0 === $level) {
                $records[] = $node;
                $stack = [0 => $node];

                continue;
            }

            // A level that skips ahead is malformed; attach to the deepest
            // node we actually have instead of dropping the subtree.
            $parentLevel = $level - 1;
            while ($parentLevel > 0 && !isset($stack[$parentLevel])) {
                --$parentLevel;
            }

            $parent = $stack[$parentLevel] ?? null;
            if (null === $parent) {
                continue; // a subordinate line before any record
            }

            $parent->children[] = $node;
            $stack[$level] = $node;

            // Anything deeper than this line belongs to a new subtree
            foreach (array_keys($stack) as $open) {
                if ($open > $level) {
                    unset($stack[$open]);
                }
            }
        }

        return GedcomDocument::fromRecords($records, array_values($warnings));
    }

    /**
     * Check whether a level 0 tag is a record we keep.
     */
    public static function isKeptRecord(string $tag): bool
    {
        return \in_array($tag, self::KEPT_RECORDS, true);
    }

    /**
     * Split content into lines, tolerating CRLF, LF and bare CR.
     *
     * @return iterable<string>
     */
    private static function lines(string $content): iterable
    {
        $offset = 0;
        $length = \strlen($content);

        while ($offset < $length) {
            $next = strcspn($content, "\r\n", $offset);

            yield substr($content, $offset, $next);

            $offset += $next;

            // Consume the line break, treating CRLF as one
            if ($offset < $length && "\r" === $content[$offset]) {
                ++$offset;
                if ($offset < $length && "\n" === $content[$offset]) {
                    ++$offset;
                }
            } elseif ($offset < $length) {
                ++$offset;
            }
        }
    }

    /**
     * Parse a single GEDCOM line.
     *
     * @return null|array{0: int, 1: null|string, 2: string, 3: string}
     */
    private static function parseLine(string $line): ?array
    {
        // Some exporters indent subordinate lines even though the level says
        // everything already; and a stray BOM can sit in front of a line.
        $line = ltrim($line, " \t\u{FEFF}");
        $line = rtrim($line, "\r\n");

        // level [xref] tag [value]
        if (!preg_match('/^(\d+)\s+(?:@([^@\s]+)@\s+)?([A-Za-z_][A-Za-z0-9_.]*)(?:\s(.*))?$/s', $line, $m)) {
            return null;
        }

        $level = (int) $m[1];
        $xref = ('' !== ($m[2] ?? '')) ? $m[2] : null;
        $tag = strtoupper($m[3]);
        $value = $m[4] ?? '';

        // GEDCOM 7 writes the pointer of a record before the tag, older files
        // sometimes write "0 INDI @I1@"; accept both.
        if (0 === $level && null === $xref && preg_match('/^@([^@\s]+)@$/', trim($value), $p)) {
            return [$level, $p[1], $tag, ''];
        }

        return [$level, $xref, $tag, $value];
    }

    /**
     * Bring the file content to UTF-8.
     *
     * Ancestry exports UTF-8, but a tree that passed through another program
     * may well be ANSEL or Windows-1252, and both are still legal GEDCOM 5.5.
     *
     * @param string[] $warnings
     */
    private static function decode(string $content, array &$warnings): string
    {
        // UTF-16 files are identified by their byte order mark
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            $from = str_starts_with($content, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            $converted = @mb_convert_encoding(substr($content, 2), 'UTF-8', $from);

            return \is_string($converted) ? $converted : $content;
        }

        // Strip a UTF-8 byte order mark
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            return substr($content, 3);
        }

        // Already valid UTF-8: nothing to do. This is the Ancestry case and
        // also protects files that declare the wrong charset in the header.
        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        // Fall back to the declared character set of the header
        $charset = '';
        if (preg_match('/^\s*1\s+CHAR\s+(.+)$/mi', substr($content, 0, 4096), $m)) {
            $charset = strtoupper(trim($m[1]));
        }

        $converted = match ($charset) {
            'ANSEL' => Ansel::toUtf8($content),
            'ANSI', 'WINDOWS-1252', 'CP1252', 'IBMPC' => @mb_convert_encoding($content, 'UTF-8', 'Windows-1252'),
            'MACINTOSH' => @mb_convert_encoding($content, 'UTF-8', 'MacRoman'),
            default => Ansel::toUtf8($content), // ANSEL is the 5.5 default
        };

        if (!\is_string($converted) || !mb_check_encoding($converted, 'UTF-8')) {
            $warnings[] = 'The character set of the file could not be determined; some characters may be wrong.';

            return (string) @mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        return $converted;
    }
}
