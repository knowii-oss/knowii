<?php

namespace App\Support\AudienceImports;

/**
 * An audience file (#1396, ADR 0079): a CSV file that another tool exports, read from a path on the server by the operator
 * command. It is never stored or copied: the command reads it one time, and the operator deletes it after the move.
 *
 * - UTF-8 only: a byte order mark at the start is removed; bytes that are not UTF-8, or a NUL byte, refuse the file.
 * - RFC 4180 (PHP's reader with no escape character): a quoted cell holds the delimiter, a line break and `""`. The
 *   delimiter is a comma, or a semicolon when the first line holds no comma and holds a semicolon.
 * - The header is the first record. Its cells are trimmed. The data records are numbered as in the file, the header being
 *   1: the report of the import names a row by this number. A record whose cells are all empty is skipped.
 * - At most MAX_BYTES. The file of one community holds a few thousand rows, far below it.
 */
final readonly class AudienceFile
{
    public const int MAX_BYTES = 20 * 1024 * 1024;

    public const string UNREADABLE = 'The audience file cannot be read.';

    /**
     * @param  list<string>  $header  The trimmed names of the columns
     * @param  array<int, list<string>>  $rows  The trimmed cells of each data record, by its number in the file
     */
    public function __construct(public array $header, public array $rows) {}

    /**
     * @throws AudienceImportRefused
     */
    public static function read(string $path): self
    {
        $size = is_file($path) && is_readable($path) ? @filesize($path) : false;
        if ($size === false) {
            throw new AudienceImportRefused(self::UNREADABLE);
        }
        if ($size > self::MAX_BYTES) {
            throw new AudienceImportRefused('The audience file is larger than 20 MB.');
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new AudienceImportRefused(self::UNREADABLE);
        }

        return self::parse($content);
    }

    /**
     * @throws AudienceImportRefused
     */
    public static function parse(string $content): self
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new AudienceImportRefused('Save the audience file as CSV UTF-8, then run the command again.');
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
        $rows = [];
        $number = 0;
        while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $number++;
            $cells = array_map(static fn (?string $cell): string => trim((string) $cell), $record);
            if (implode('', $cells) === '') {
                continue;
            }
            if ($header === null) {
                $header = $cells;
                // The data records count from the header, which is 1
                $number = 1;

                continue;
            }
            $rows[$number] = $cells;
        }
        fclose($stream);

        if ($header === null) {
            throw new AudienceImportRefused('The audience file has no header row.');
        }

        return new self($header, $rows);
    }
}
