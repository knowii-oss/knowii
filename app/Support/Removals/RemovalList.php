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
 *
 * An operator who restores to get something back puts an empty file with the same name and the ending `.keep` beside its line: then nothing
 * does this line (SELF_HOSTING.md, "What stays deleted after a restore"). `community-<identifier>.keep` says that a community stays with its
 * owner of before. A new removal ends both.
 */
final class RemovalList
{
    public const string DISK = 'removals';

    private const string EACH = '/\.json$/D';

    private const string KEEP = '.keep';

    /**
     * The file is whole or not there: a process can stop at any moment. A removal that is in the list keeps its line, also when a restore
     * makes it happen once more. A file that says nothing gets the line
     */
    public static function write(RemovalLine $line): void
    {
        $path = Storage::disk(self::DISK)->path($line->name());
        $keep = self::keepOf($path);
        if (! is_file($path) || is_file($keep) || RemovalLine::read((string) file_get_contents($path)) === null) {
            File::replace($path, $line->json(), 0600);
            File::delete([$keep, ...array_map(static fn (string $community): string => Storage::disk(self::DISK)->path(self::communityKeep($community)), $line->communities)]);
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
        $files = array_flip(self::files() ?? []);
        foreach (array_keys($files) as $file) {
            if (preg_match($names, $file) === 1 && ! isset($files[self::keepOf($file)])) {
                $line = RemovalLine::read((string) rescue(static fn (): ?string => $disk->get($file), report: false));
                $line === null ? $broken[] = $file : $lines[] = $line;
            }
        }
        usort($lines, static fn (RemovalLine $one, RemovalLine $other): int => [$one->at, $one->name()] <=> [$other->at, $other->name()]);

        return [$lines, $broken];
    }

    /**
     * Whether the operator said that this community stays, although it went with an account (ApplyRemovals::problem)
     */
    public static function keepsCommunity(string $community): bool
    {
        return Storage::disk(self::DISK)->exists(self::communityKeep($community));
    }

    public static function prune(bool $isDryRun): int
    {
        $disk = Storage::disk(self::DISK);
        $limit = CarbonImmutable::now()->subMonths(Retention::backupsLongestMonths());
        $old = array_values(array_filter(self::files() ?? [], static function (string $file) use ($disk, $limit): bool {
            // A copy of a file can have a newer date than its line
            $at = RemovalLine::read((string) $disk->get($file))->at ?? CarbonImmutable::createFromTimestamp($disk->lastModified($file));

            return $at->lt($limit);
        }));
        $isDryRun ?: $disk->delete($old);

        return count($old);
    }

    /**
     * Whether the folder or a file in it belongs to another user: nobody can say then what has to go. A file that says nothing is another thing
     */
    public static function isClosed(): bool
    {
        $disk = Storage::disk(self::DISK);
        $files = self::files();

        return $files === null || array_any($files, static fn (string $file): bool => ! is_readable($disk->path($file)));
    }

    /**
     * Why the list does not work, or null
     */
    public static function problem(): ?string
    {
        $disk = Storage::disk(self::DISK);
        $folder = $disk->path('');
        if (! is_writable($folder) || self::isClosed()) {
            return "The application cannot write in {$folder}, or cannot read a file in it. So what people delete can come back with a restore. Give the folder and its files to the user of the application (SELF_HOSTING.md, \"What stays deleted after a restore\").";
        }
        // A copy of the folder inside itself: nothing in it is done
        $inside = $disk->directories();

        return $inside === [] ? null : "There is a folder \"{$inside[0]}\" in {$folder}, and nothing reads its files. Put the files of the list in {$folder} itself, and delete that folder.";
    }

    /**
     * @return ?list<string> Null: nobody can look into the folder
     */
    private static function files(): ?array
    {
        return rescue(static fn (): array => Storage::disk(self::DISK)->files(), null, false);
    }

    private static function communityKeep(string $community): string
    {
        return "community-{$community}".self::KEEP;
    }

    private static function keepOf(string $file): string
    {
        return preg_replace('/\.json$/D', '', $file).self::KEEP;
    }
}
