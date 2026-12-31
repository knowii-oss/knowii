<?php

namespace App\Support;

use App\Constants;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * The check `backups` of `app:health` (#1182, ADR 0030). The script of the server (deploy/server/knowii-backup.sh) writes what its last run
 * did to a file of the disk `local`. An instance that does not use the script has no file, so it has no line.
 */
final class BackupsCheck
{
    public const string FILE = 'backups.json';

    public const string NOTHING_TO_CHECK = 'This instance does not use knowii-backup (SELF_HOSTING.md, "Backup"). Nothing was checked.';

    private const string LOOK = 'Look at: journalctl -u "knowii-backup*" -u "knowii-update*"';

    public static function applies(): bool
    {
        return Storage::disk('local')->exists(self::FILE);
    }

    /**
     * What is wrong with the last run and with the age of the newest whole snapshot, or null
     */
    public static function problem(): ?string
    {
        $said = json_decode((string) Storage::disk('local')->get(self::FILE), true);
        // `since` is the first use of the script: a snapshot is late when none came in the same time
        $time = is_array($said) ? $said['complete_at'] ?? $said['since'] ?? null : null;
        $newest = is_string($time) ? rescue(static fn (): CarbonImmutable => CarbonImmutable::parse($time, 'UTC'), null, false) : null;
        if (! is_array($said) || $newest === null) {
            return self::FILE.' in storage/app cannot be read. '.self::LOOK;
        }

        $problems = [];
        if (is_string($said['problem'] ?? null)) {
            $problems[] = $said['problem'].'.';
        }
        if ($newest->lessThan(now()->subHours(Constants::BACKUP_STALE_HOURS))) {
            $problems[] = ($said['complete_at'] ?? null) === null
                ? "no whole snapshot since the start of the backups at {$newest->toIso8601ZuluString()}."
                : "the newest whole snapshot is from {$newest->toIso8601ZuluString()}, more than ".Constants::BACKUP_STALE_HOURS.' hours ago.';
        }

        return $problems === [] ? null : implode(' Also: ', $problems).' '.self::LOOK;
    }
}
