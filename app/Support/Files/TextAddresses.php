<?php

namespace App\Support\Files;

/**
 * The addresses of the stored images in a text of a member and in its HTML (#1945, ADR 0098). A text can come with the address of
 * before (`/storage/...`): from a draft, a program, or a text that was stored before the change. It is stored with the address
 * of the instance (`/files/...`).
 *
 * Only an address of this instance changes: one that starts there, or one after the host of `APP_URL`. The host stays, so the way
 * back is exact. An address of another site is never touched.
 *
 * The same rule runs in PHP and in PostgreSQL (`regexp_replace`): use only what both know.
 */
final class TextAddresses
{
    public const string BEFORE = 'storage';

    public const string NOW = 'files';

    /**
     * What can stand in front of an address that starts with "/": the start of the text, a space, or a sign of Markdown and HTML
     * (`;` ends an escaped sign)
     */
    private const string FRONT = '^|[\s("\'<>,=\]|`:;&]';

    /**
     * The folders of the images that a text can show
     */
    private const string FOLDERS = '(uploads|community-resources)';

    /**
     * The text with the addresses of now
     */
    public static function renew(string $text): string
    {
        return str_contains($text, '/'.self::BEFORE.'/')
            ? preg_replace('~'.self::pattern(self::BEFORE).'~', self::replacement(self::NOW, '$'), $text) ?? $text
            : $text;
    }

    /**
     * The text for a place outside the pages of the instance, an export for example: each address has its host
     */
    public static function withHost(string $text): string
    {
        return str_contains($text, FileAddress::START)
            ? preg_replace_callback(
                '~('.self::FRONT.')('.FileAddress::START.self::FOLDERS.'/)~',
                static fn (array $match): string => $match[1].self::instance().$match[2],
                $text,
            ) ?? $text
            : $text;
    }

    /**
     * The address of the instance, without "/" at its end
     */
    public static function instance(): string
    {
        $address = config('app.url');

        return is_string($address) ? rtrim($address, '/') : '';
    }

    /**
     * The addresses with this name (BEFORE or NOW), for PHP (between two "~") and for PostgreSQL
     */
    public static function pattern(string $name): string
    {
        $host = preg_replace('~^https?://~i', '', self::instance());

        return '('.self::FRONT.($host === null || $host === '' ? '' : '|https?://'.preg_quote($host, '~')).')/'.$name.'/'.self::FOLDERS.'/';
    }

    /**
     * What takes the place of a match of the pattern
     *
     * @param  string  $group  The sign of a group: "$" for PHP, "\\" for PostgreSQL
     */
    public static function replacement(string $name, string $group): string
    {
        return $group.'1/'.$name.'/'.$group.'2/';
    }
}
