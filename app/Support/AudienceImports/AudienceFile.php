<?php

namespace App\Support\AudienceImports;

use App\Constants;

/**
 * An audience file (#1396, ADR 0079): a CSV file that another tool exports, read from a path on the server by the operator
 * command. It is never stored or copied: the command reads it one time, and the operator deletes it after the move.
 *
 * - UTF-8 only: a byte order mark at the start is removed; bytes that are not UTF-8, or a NUL byte, refuse the file.
 * - RFC 4180 (PHP's reader with no escape character): a quoted cell holds the delimiter, a line break and `""`. A record
 *   ends with CRLF or LF; a file whose line ends are all a lone CR (an old spreadsheet) is read with them. The delimiter
 *   is a comma, or a semicolon when the first line holds no comma and holds a semicolon.
 * - The header is the first record that is not empty. Its cells are trimmed. A record is numbered by its place in the
 *   file, the first record being 1, also when empty records come before the header: a record over several lines counts
 *   once. The report of the import names a row by this number. A record whose cells are all empty is skipped.
 * - Limits (App\Constants): the size of the file, its data rows, and the cells of one record. The reader keeps only the
 *   cells of the columns that the mapping names, so its memory follows the rows, not the cells.
 */
final readonly class AudienceFile
{
    public const string UNREADABLE = 'The audience file cannot be read.';

    /**
     * @param  list<string>  $header  The trimmed names of the columns
     * @param  array<int, array<int, string>>  $rows  The trimmed cells of each data record (those of the kept columns, by
     *                                                their index in the header), by its number in the file
     */
    public function __construct(public array $header, public array $rows) {}

    /**
     * @param  list<string>|null  $columns  The names of the columns to keep, null for all
     *
     * @throws AudienceImportRefused
     */
    public static function read(string $path, ?array $columns = null): self
    {
        $size = is_file($path) && is_readable($path) ? @filesize($path) : false;
        if ($size === false) {
            throw new AudienceImportRefused(self::UNREADABLE);
        }
        if ($size > Constants::MAX_AUDIENCE_FILE_KILOBYTES * 1024) {
            throw new AudienceImportRefused('The audience file is larger than '.intdiv(Constants::MAX_AUDIENCE_FILE_KILOBYTES, 1024).' MB.');
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new AudienceImportRefused(self::UNREADABLE);
        }

        return self::parse($content, $columns);
    }

    /**
     * @param  list<string>|null  $columns  The names of the columns to keep, null for all
     *
     * @throws AudienceImportRefused
     */
    public static function parse(string $content, ?array $columns = null): self
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new AudienceImportRefused('Save the audience file as CSV UTF-8, then run the command again.');
        }
        // Line ends that are all a lone CR: the reader of PHP knows only LF and CRLF
        if (str_contains($content, "\r") && ! str_contains($content, "\n")) {
            $content = str_replace("\r", "\n", $content);
        }

        $firstLine = strtok($content, "\r\n");
        $delimiter = is_string($firstLine) && ! str_contains($firstLine, ',') && str_contains($firstLine, ';') ? ';' : ',';

        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new AudienceImportRefused(self::UNREADABLE);
        }
        fwrite($stream, $content);
        rewind($stream);

        $header = null;
        $keep = null;
        $rows = [];
        $number = 0;
        try {
            while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                $number++;
                if (count($record) > Constants::MAX_AUDIENCE_FILE_COLUMNS) {
                    throw new AudienceImportRefused('Row '.$number.' of the audience file holds more than '.Constants::MAX_AUDIENCE_FILE_COLUMNS.' cells.');
                }
                $cells = array_map(static fn (?string $cell): string => trim((string) $cell), $record);
                if (implode('', $cells) === '') {
                    continue;
                }
                if ($header === null) {
                    $header = $cells;
                    $keep = $columns === null ? null : array_flip(array_keys(array_intersect($header, $columns)));

                    continue;
                }
                if (count($rows) >= Constants::MAX_AUDIENCE_FILE_ROWS) {
                    throw new AudienceImportRefused('The audience file holds more than '.Constants::MAX_AUDIENCE_FILE_ROWS.' rows. Split it into several files.');
                }
                $rows[$number] = $keep === null ? $cells : array_intersect_key($cells, $keep);
            }
        } finally {
            fclose($stream);
        }

        if ($header === null) {
            throw new AudienceImportRefused('The audience file has no header row.');
        }

        return new self($header, $rows);
    }
}
