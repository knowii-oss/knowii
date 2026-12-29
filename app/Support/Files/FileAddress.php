<?php

namespace App\Support\Files;

/**
 * The address of a stored image (#1945, ADR 0098): `/files/` and its path. It names no host and no disk, so a text keeps it when
 * the file moves. New code never asks a disk for an address.
 *
 * The web server sends a file of the public disk through the link `public/files`. The application answers for every other one
 * (StoredFileController).
 */
final class FileAddress
{
    /** WARNING: aligned with config/filesystems.php (links), docker/production/Caddyfile and SELF_HOSTING.md */
    public const string START = '/files/';

    /**
     * @return ($path is null ? null : string)
     */
    public static function of(?string $path): ?string
    {
        return $path === null ? null : self::START.$path;
    }
}
