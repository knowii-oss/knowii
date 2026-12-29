<?php

namespace App\Support\Files;

/**
 * The addresses of the stored images in a text of a member and in its HTML (#1945, ADR 0098). A text can come with the address of
 * before (`/storage/...`): from a draft, a program, or a text that was stored before the change. It is stored with the address
 * of the instance (`/files/...`).
 *
 * Only the address of an image of this instance changes: one that starts there, or one after the host of `APP_URL`, with the whole
 * path of an image. The host stays, so the way back is exact. An address of another site is never touched, and neither are the
 * words of a member about a folder (`/storage/uploads/logo.png`).
 *
 * The same rule runs in PHP and in PostgreSQL (`regexp_replace`): use only what both know.
 */
final class TextAddresses
{
    public const string BEFORE = 'storage';

    public const string NOW = 'files';

    /**
     * What can stand in front of an address that starts with "/": the start of the text, a space, or a sign of Markdown and HTML
     * (`;` ends an escaped sign). Not `=`: the address of another site can hold a path after it. The spaces are named, because PHP and
     * PostgreSQL do not know the same ones
     */
    private const string FRONT = '^|[ \t\r\n("\'<>,\[\]|`:;&]';

    /**
     * The folders of the images that a text can show, as UploadImage and CommunityResourceFiles make them
     */
    private const string FOLDERS = '(uploads/[a-z0-9]+/[0-9]{4}/[0-9]{2}|community-resources/[a-z0-9]+/images)';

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
