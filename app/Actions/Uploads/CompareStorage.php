<?php

namespace App\Actions\Uploads;

use App\Constants;
use App\Contracts\Uploads\ComparesStorage;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\Replay;
use App\Models\Upload;
use App\Support\CommunityResourceFiles;
use App\Support\CourseMaterials;
use App\Support\Files\FilePlaces;
use App\Support\Films\MediaDisk;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use League\Flysystem\FileAttributes;

/**
 * Compares the sum of the storage with the disks, one folder of a community at a time, so the memory holds the files of one
 * community. The files are read first and the rows after them: a file that a person adds in between has its row.
 *
 * @phpstan-type Differences array{missing_files: list<string>, files_without_row: list<string>, other_sizes: list<string>}
 */
final class CompareStorage implements ComparesStorage
{
    /**
     * The paths that the log names for each kind of difference
     */
    private const int EXAMPLES = 10;

    final public function compare(): array
    {
        $before = CarbonImmutable::now()->subDay();
        $found = ['missing_files' => [], 'files_without_row' => [], 'other_sizes' => []];

        foreach (self::disks(Upload::query()->distinct()->get(['disk']), FilePlaces::diskOfNewImages()) as $disk) {
            $rows = static fn (string $community): array => self::rows(Upload::query()->where('disk', $disk)->whereRelation('community', 'cuid', $community)->get(['path', 'stored_bytes', 'created_at']), static fn (Upload $row): array => [$row->path, $row->stored_bytes, $row->created_at]);
            self::folders($found, $disk, 'uploads', self::communities(Upload::query()->where('disk', $disk)->with('community:id,cuid')->distinct()->get(['community_id'])), self::imageOf(...), $rows, $before);
        }
        foreach (self::disks(CourseMaterial::query()->whereNotNull('disk')->distinct()->get(['disk']), CourseMaterials::disk()) as $disk) {
            $rows = static fn (string $community): array => self::rows(CourseMaterial::query()->where('disk', $disk)->whereNotNull('path')->whereRelation('community', 'cuid', $community)->get(['path', 'size_bytes', 'created_at']), static fn (CourseMaterial $row): array => [(string) $row->path, $row->size_bytes, $row->created_at]);
            self::folders($found, $disk, 'course-materials', self::communities(CourseMaterial::query()->where('disk', $disk)->with('community:id,cuid')->distinct()->get(['community_id'])), static fn (string $path): string => $path, $rows, $before);
        }
        // A replay has its row before its film: the time of the row is the one of its last change
        foreach (self::disks(Replay::query()->whereNotNull('disk')->distinct()->get(['disk']), MediaDisk::DISK) as $disk) {
            $rows = static fn (string $community): array => self::rows(Replay::query()->where('disk', $disk)->whereNotNull('path')->whereRelation('event.community', 'cuid', $community)->get(['path', 'size_bytes', 'updated_at']), static fn (Replay $row): array => [(string) $row->path, $row->size_bytes, $row->updated_at ?? CarbonImmutable::now()]);
            self::folders($found, $disk, MediaDisk::FILMS, self::communities(Replay::query()->where('disk', $disk)->with('event.community:id,cuid')->get()->map(static fn (Replay $film): Event => $film->event)), static fn (string $path): string => $path, $rows, $before);
        }
        self::articles($found, $before);

        $counts = array_map(count(...), $found);
        array_sum($counts) === 0
            ? Log::info('The storage and the files are the same')
            : Log::warning('The storage and the files are not the same', [...$counts, 'examples' => array_map(static fn (array $paths): array => array_slice($paths, 0, self::EXAMPLES), $found)]);

        return $counts;
    }

    /**
     * Each folder of a community under the root, also the ones that only the rows or only the disk know
     *
     * @param  Differences  $found
     * @param  list<string>  $communities  The cuids of the communities that have rows
     * @param  Closure(string): string  $unitOf  The path of the row that a file belongs to
     * @param  Closure(string): array<string, array{bytes: int|null, at: CarbonInterface}>  $rowsOf
     */
    private static function folders(array &$found, string $disk, string $root, array $communities, Closure $unitOf, Closure $rowsOf, CarbonInterface $before): void
    {
        $storage = FilePlaces::open($disk);
        foreach (array_unique([...array_map(basename(...), $storage?->directories($root) ?? []), ...$communities]) as $community) {
            $files = self::files($storage, $root.'/'.$community, $unitOf);
            self::difference($found, $files, $rowsOf($community), $before);
        }
    }

    /**
     * The images of the captured articles: the row of a resource has what its folder takes
     *
     * @param  Differences  $found
     */
    private static function articles(array &$found, CarbonInterface $before): void
    {
        $current = FilePlaces::diskOfNewImages();
        $named = CommunityResource::query()->whereNotNull('captured_images_disk')->distinct()->get(['captured_images_disk']);
        foreach (FilePlaces::disksOf(...$named->map(static fn (CommunityResource $resource): ?string => $resource->captured_images_disk)->all()) as $disk) {
            $files = self::files(FilePlaces::open($disk), 'community-resources', static fn (string $path): string => implode('/', array_slice(explode('/', $path), 0, 3)));
            $rows = [];
            // Each resource has a row, also one without an article: it names no disk and has no files, and that is no difference
            $resources = CommunityResource::query()->select(['id', 'cuid', 'captured_images_bytes', 'created_at'])
                ->where(static fn (Builder $query) => $query->where('captured_images_disk', $disk)->when($disk === $current, static fn (Builder $query) => $query->orWhereNull('captured_images_disk')));
            foreach ($resources->lazyById(1000) as $resource) {
                $folder = CommunityResourceFiles::imagesFolder($resource->cuid);
                if (isset($files[$folder]) || $resource->captured_images_bytes > 0) {
                    $rows[$folder] = ['bytes' => $resource->captured_images_bytes, 'at' => $resource->created_at];
                }
            }
            self::difference($found, $files, $rows, $before);
        }
    }

    /**
     * @param  Differences  $found
     * @param  array<string, array{bytes: int, at: int}>  $files
     * @param  array<string, array{bytes: int|null, at: CarbonInterface}>  $rows
     */
    private static function difference(array &$found, array $files, array $rows, CarbonInterface $before): void
    {
        foreach ($rows as $path => $row) {
            $file = $files[$path] ?? null;
            if ($row['at']->greaterThan($before) || ($file !== null && $file['at'] > $before->getTimestamp())) {
                continue;
            }
            if ($file === null) {
                $found['missing_files'][] = $path;
            } elseif ($row['bytes'] !== null && $row['bytes'] !== $file['bytes']) {
                $found['other_sizes'][] = $path;
            }
        }
        foreach (array_diff_key($files, $rows) as $path => $file) {
            if ($file['at'] <= $before->getTimestamp()) {
                $found['files_without_row'][] = $path;
            }
        }
    }

    /**
     * What the files of a folder take, by the row that they belong to, with the time of the youngest one. The size and the time
     * come with the list: no request for each file. A disk that the configuration does not have holds nothing
     *
     * @param  Closure(string): string  $unitOf
     * @return array<string, array{bytes: int, at: int}>
     */
    private static function files(?FilesystemAdapter $disk, string $folder, Closure $unitOf): array
    {
        $files = [];
        foreach ($disk?->getDriver()->listContents($folder, true) ?? [] as $file) {
            if (! $file instanceof FileAttributes) {
                continue;
            }
            $unit = $unitOf($file->path());
            $files[$unit] = [
                'bytes' => ($files[$unit]['bytes'] ?? 0) + ($file->fileSize() ?? 0),
                'at' => max($files[$unit]['at'] ?? 0, $file->lastModified() ?? 0),
            ];
        }

        return $files;
    }

    /**
     * The path of the original of a smaller version, or the path itself (UploadFiles::sizePath())
     */
    private static function imageOf(string $path): string
    {
        return (string) preg_replace('/-(?:'.implode('|', Constants::UPLOAD_IMAGE_SIZES).')(\.[a-z0-9]+)$/i', '$1', $path);
    }

    /**
     * @template TRow of Upload|CourseMaterial|Replay
     *
     * @param  iterable<int, TRow>  $rows
     * @param  Closure(TRow): array{0: string, 1: int|null, 2: CarbonInterface}  $values
     * @return array<string, array{bytes: int|null, at: CarbonInterface}>
     */
    private static function rows(iterable $rows, Closure $values): array
    {
        $byPath = [];
        foreach ($rows as $row) {
            [$path, $bytes, $at] = $values($row);
            $byPath[$path] = ['bytes' => $bytes, 'at' => $at];
        }

        return $byPath;
    }

    /**
     * The disk of new files, and each disk that a row names
     *
     * @param  iterable<int, Upload|CourseMaterial|Replay>  $rows
     * @return list<string>
     */
    private static function disks(iterable $rows, string $current): array
    {
        $disks = [$current];
        foreach ($rows as $row) {
            $disks[] = (string) $row->disk;
        }

        return array_values(array_unique($disks));
    }

    /**
     * @param  iterable<int, Upload|CourseMaterial|Event>  $rows
     * @return list<string>
     */
    private static function communities(iterable $rows): array
    {
        $cuids = [];
        foreach ($rows as $row) {
            $cuids[] = $row->community->cuid;
        }

        return $cuids;
    }
}
