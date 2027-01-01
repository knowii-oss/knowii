<?php

namespace App\Support\Removals;

use App\Support\Retention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * What people deleted or took out, in small files beside the database (#1941, ADR 0104, point 14): one file for each removal (RemovalLine). A
 * restore brings an older database back, and the newest list with it. Then ApplyRemovals does each line again.
 *
 * The job WriteRemoval writes a line. It is queued in the transaction of the removal, so there is no removal without its line, and no line
 * without its removal. A line goes when no backup can hold what it is about any more.
 */
final class RemovalList
{
    public const string DISK = 'removals';

    private const string EACH = '/\.json$/D';

    /**
     * The file is whole or not there: a process can stop at any moment. A removal that is in the list keeps its line, also when a restore
     * makes it happen once more
     */
    public static function write(RemovalLine $line): void
    {
        $path = Storage::disk(self::DISK)->path($line->name());
        if (! is_file($path)) {
            File::replace($path, $line->json(), 0600);
        }
    }

    /**
     * @param  string  $names  A pattern for the names of the files (RemovalLine::name)
     * @return array{list<RemovalLine>, list<string>} The lines, the oldest one first, and the names of the files that say nothing
     */
    public static function read(string $names = self::EACH): array
    {
        $disk = Storage::disk(self::DISK);
        [$lines, $broken] = [[], []];
        foreach ($disk->files() as $file) {
            if (preg_match($names, $file) === 1) {
                $line = RemovalLine::read((string) rescue(static fn (): ?string => $disk->get($file), report: false));
                $line === null ? $broken[] = $file : $lines[] = $line;
            }
        }
        usort($lines, static fn (RemovalLine $one, RemovalLine $other): int => [$one->at, $one->name()] <=> [$other->at, $other->name()]);

        return [$lines, $broken];
    }

    public static function prune(bool $isDryRun): int
    {
        $disk = Storage::disk(self::DISK);
        $limit = CarbonImmutable::now()->subMonths(Retention::backupsLongestMonths());
        $old = array_values(array_filter($disk->files(), static function (string $file) use ($disk, $limit): bool {
            // A copy of a file can have a newer date than its line
            $at = RemovalLine::read((string) $disk->get($file))->at ?? CarbonImmutable::createFromTimestamp($disk->lastModified($file));

            return $at->lt($limit);
        }));
        $isDryRun ?: $disk->delete($old);

        return count($old);
    }

    /**
     * Whether a file of another user is in the folder: nobody can say then what has to go. A file that says nothing is another thing
     */
    public static function isClosed(): bool
    {
        $disk = Storage::disk(self::DISK);

        return array_any($disk->files(), static fn (string $file): bool => ! is_readable($disk->path($file)));
    }

    /**
     * Why the list does not work, or null
     */
    public static function problem(): ?string
    {
        $folder = Storage::disk(self::DISK)->path('');

        return is_writable($folder) && ! self::isClosed() ? null : "The application cannot write in {$folder}, or cannot read a file in it. So what people delete can come back with a restore. Give the folder and its files to the user of the application.";
    }
}
