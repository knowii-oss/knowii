<?php

namespace App\Actions\Uploads;

use App\Constants;
use App\Contracts\Uploads\ComparesStorage;
use App\Enums\KnowiiFileKind;
use App\Exceptions\StorageUnavailableException;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\Replay;
use App\Models\Upload;
use App\Support\CommunityResourceFiles;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\PlaceState;
use App\Support\Films\MediaDisk;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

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

    private const array NOTHING = ['missing_files' => [], 'files_without_row' => [], 'other_sizes' => []];

    final public function compare(bool $withNew = false): array
    {
        $before = $withNew ? CarbonImmutable::now() : CarbonImmutable::now()->subDay();
        /** @var list<array{disk: string, found: Differences}> $comparisons */
        $comparisons = [];
        /** @var array<string, string> $notCompared */
        $notCompared = [];

        foreach (self::disks(Upload::query()->distinct()->get(['disk']), KnowiiFileKind::Images) as $disk) {
            $rows = static fn (string $community): array => self::rows(Upload::query()->where('disk', $disk)->whereRelation('community', 'cuid', $community)->get(['path', 'stored_bytes', 'created_at']), static fn (Upload $row): array => [$row->path, $row->stored_bytes, $row->created_at]);
            self::at($comparisons, $notCompared, $disk, static fn (): array => self::folders($disk, 'uploads', self::communities(Upload::query()->where('disk', $disk)->with('community:id,cuid')->distinct()->get(['community_id'])), self::imageOf(...), $rows, $before));
        }
        foreach (self::disks(CourseMaterial::query()->whereNotNull('disk')->distinct()->get(['disk']), KnowiiFileKind::CourseFiles) as $disk) {
            $rows = static fn (string $community): array => self::rows(CourseMaterial::query()->where('disk', $disk)->whereNotNull('path')->whereRelation('community', 'cuid', $community)->get(['path', 'size_bytes', 'created_at']), static fn (CourseMaterial $row): array => [(string) $row->path, $row->size_bytes, $row->created_at]);
            self::at($comparisons, $notCompared, $disk, static fn (): array => self::folders($disk, 'course-materials', self::communities(CourseMaterial::query()->where('disk', $disk)->with('community:id,cuid')->distinct()->get(['community_id'])), static fn (string $path): string => $path, $rows, $before));
        }
        // A replay has its row before its film: the time of the row is the one of its last change
        foreach (self::disks(Replay::query()->whereNotNull('disk')->distinct()->get(['disk']), KnowiiFileKind::Films) as $disk) {
            $rows = static fn (string $community): array => self::rows(Replay::query()->where('disk', $disk)->whereNotNull('path')->whereRelation('event.community', 'cuid', $community)->get(['path', 'size_bytes', 'updated_at']), static fn (Replay $row): array => [(string) $row->path, $row->size_bytes, $row->updated_at ?? CarbonImmutable::now()]);
            self::at($comparisons, $notCompared, $disk, static fn (): array => self::folders($disk, MediaDisk::FILMS, self::communities(Replay::query()->where('disk', $disk)->with('event.community:id,cuid')->get()->map(static fn (Replay $film): Event => $film->event)), static fn (string $path): string => $path, $rows, $before));
        }
        $articles = CommunityResource::query()->whereNotNull('captured_images_disk')->distinct()->get(['captured_images_disk']);
        foreach (array_unique([...FilePlaces::holding(KnowiiFileKind::Images), ...$articles->map(static fn (CommunityResource $resource): string => (string) $resource->captured_images_disk)->all()]) as $disk) {
            self::at($comparisons, $notCompared, $disk, static fn (): array => self::articles($disk, $before));
        }

        $found = self::together(...array_column($comparisons, 'found'));
        $counts = ['missing_files' => count($found['missing_files']), 'files_without_row' => count($found['files_without_row']), 'other_sizes' => count($found['other_sizes'])];
        if (array_sum($counts) !== 0) {
            Log::warning('The storage and the files are not the same', [...$counts, 'examples' => array_map(static fn (array $paths): array => array_slice($paths, 0, self::EXAMPLES), $found)]);
        } elseif ($notCompared === []) {
            Log::info('The storage and the files are the same');
        }
        if ($notCompared !== []) {
            Log::warning('The storage and the files were not compared at each place', $notCompared);
        }

        [$atAddedPlaces, $onlyRead] = [[], []];
        foreach ($comparisons as ['disk' => $disk, 'found' => ['missing_files' => $missing, 'files_without_row' => $more]]) {
            if (! FilePlaces::isAdded($disk)) {
                continue;
            }
            // Two instances can see one disk. The files that only the other one knows are in no list of this one: nobody deletes them
            $state = $more === [] ? null : PlaceState::of($disk);
            if ($state?->writes === false) {
                [$more, $onlyRead[$disk]] = [[], (string) $state->problem];
            }
            foreach (array_filter(['missing_files' => $missing, 'files_without_row' => $more]) as $kind => $paths) {
                $atAddedPlaces[$disk][$kind] = [...$atAddedPlaces[$disk][$kind] ?? [], ...$paths];
            }
        }

        return [...$counts, ...array_filter(['not_compared' => $notCompared, 'only_read' => $onlyRead, 'at_added_places' => $atAddedPlaces])];
    }

    /**
     * One comparison at one disk. What a place says until it goes away counts for nothing: a file would be missing that is there
     *
     * @param  list<array{disk: string, found: Differences}>  $comparisons
     * @param  array<string, string>  $notCompared
     * @param  Closure(): Differences  $compare
     */
    private static function at(array &$comparisons, array &$notCompared, string $disk, Closure $compare): void
    {
        try {
            $comparisons[] = ['disk' => $disk, 'found' => $compare()];
        } catch (StorageUnavailableException $e) {
            $notCompared[$disk] = $e->problem;
        }
    }

    /**
     * @param  Differences  ...$found
     * @return Differences
     */
    private static function together(array ...$found): array
    {
        $all = self::NOTHING;
        foreach ($found as $one) {
            $all = [
                'missing_files' => [...$all['missing_files'], ...$one['missing_files']],
                'files_without_row' => [...$all['files_without_row'], ...$one['files_without_row']],
                'other_sizes' => [...$all['other_sizes'], ...$one['other_sizes']],
            ];
        }

        return $all;
    }

    /**
     * Each folder of a community under the root, also the ones that only the rows or only the disk know
     *
     * @param  list<string>  $communities  The cuids of the communities that have rows
     * @param  Closure(string): string  $unitOf  The path of the row that a file belongs to
     * @param  Closure(string): array<string, array{bytes: int|null, at: CarbonInterface}>  $rowsOf
     * @return Differences
     */
    private static function folders(string $disk, string $root, array $communities, Closure $unitOf, Closure $rowsOf, CarbonInterface $before): array
    {
        $found = [];
        foreach (array_unique([...FilePlaces::folders($disk, $root), ...$communities]) as $community) {
            $files = self::files($disk, $root.'/'.$community, $unitOf);
            $found[] = self::difference($disk, $files, $rowsOf($community), $before);
        }

        return self::together(...$found);
    }

    /**
     * The images of the captured articles: the row of a resource has what its folder takes
     *
     * @return Differences
     */
    private static function articles(string $disk, CarbonInterface $before): array
    {
        $files = self::files($disk, 'community-resources', static fn (string $path): string => implode('/', array_slice(explode('/', $path), 0, 3)));
        $rows = [];
        // Each resource has a row, also one without an article: it names no disk and has no files, and that is no difference
        $resources = CommunityResource::query()->select(['id', 'cuid', 'captured_images_bytes', 'created_at'])
            ->where(static fn (Builder $query) => $query->where('captured_images_disk', $disk)->when($disk === FilePlaces::PUBLIC, static fn (Builder $query) => $query->orWhereNull('captured_images_disk')));
        foreach ($resources->lazyById(1000) as $resource) {
            $folder = CommunityResourceFiles::imagesFolder($resource->cuid);
            if (isset($files[$folder]) || $resource->captured_images_bytes > 0) {
                $rows[$folder] = ['bytes' => $resource->captured_images_bytes, 'at' => $resource->created_at];
            }
        }

        return self::difference($disk, $files, $rows, $before);
    }

    /**
     * @param  array<string, array{bytes: int, at: int}>  $files
     * @param  array<string, array{bytes: int|null, at: CarbonInterface}>  $rows
     * @return Differences
     */
    private static function difference(string $disk, array $files, array $rows, CarbonInterface $before): array
    {
        $found = self::NOTHING;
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
        $isLoose = [];
        foreach (array_diff_key($files, $rows) as $path => $file) {
            // The lines are asked again: a row can have gone after the list, and its file waits then
            $owner = implode('/', array_slice(explode('/', $path), 0, 2));
            $isLoose[$owner] ??= LooseFiles::at($disk, $owner);
            if ($file['at'] <= $before->getTimestamp() && ! $isLoose[$owner]($path)) {
                $found['files_without_row'][] = $path;
            }
        }

        return $found;
    }

    /**
     * What the files of a folder take, by the row that they belong to, with the time of the youngest one. The size and the time
     * come with the list: no request for each file. A file that has to go (LooseFiles) belongs to no row, and it is no difference
     *
     * @param  Closure(string): string  $unitOf
     * @return array<string, array{bytes: int, at: int}>
     */
    private static function files(string $disk, string $folder, Closure $unitOf): array
    {
        $files = [];
        $isLoose = LooseFiles::at($disk, $folder);
        foreach (FilePlaces::files($disk, $folder) as $file) {
            if ($isLoose($file->path())) {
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
     * Each place that holds this kind of file, and each one that a row names
     *
     * @param  iterable<int, Upload|CourseMaterial|Replay>  $rows
     * @return list<string>
     */
    private static function disks(iterable $rows, KnowiiFileKind $kind): array
    {
        $disks = FilePlaces::holding($kind);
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
