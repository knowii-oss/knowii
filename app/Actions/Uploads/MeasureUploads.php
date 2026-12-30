<?php

namespace App\Actions\Uploads;

use App\Contracts\Uploads\MeasuresUploads;
use App\Models\CommunityResource;
use App\Models\Upload;
use App\Support\CommunityResourceFiles;
use App\Support\Files\FilePlaces;
use App\Support\UploadFiles;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Measures the files of before the storage of a community was counted (#1909, ADR 0089), in chunks. Safe to run again and while
 * people work: it writes a row only when its size is still missing, so a size that another code wrote in the meantime stays.
 */
final class MeasureUploads implements MeasuresUploads
{
    private const int CHUNK = 500;

    final public function measure(bool $dryRun = false, ?Closure $report = null): array
    {
        $counts = ['images' => 0, 'articles' => 0, 'skipped' => 0, 'bytes' => 0];
        $report ??= static function (string $line): void {};

        Upload::query()
            ->whereNull('stored_bytes')
            ->orderBy('id')
            ->chunkById(self::CHUNK, static function ($uploads) use ($dryRun, $report, &$counts) {
                foreach ($uploads as $upload) {
                    /** @var Upload $upload */
                    $sizes = self::read($upload->path, $report, static fn (): ?array => self::sizesOfImage($upload));
                    if ($sizes === null) {
                        $counts['skipped']++;

                        continue;
                    }
                    if (! $dryRun) {
                        DB::table('uploads')->where('id', $upload->id)->whereNull('stored_bytes')->update($sizes);
                    }
                    $counts['images']++;
                    $counts['bytes'] += $sizes['stored_bytes'];
                }
            });

        CommunityResource::query()
            ->select(['id', 'cuid', 'captured_images_disk'])
            ->whereNull('captured_images_bytes')
            ->chunkById(self::CHUNK, static function ($resources) use ($dryRun, $report, &$counts) {
                foreach ($resources as $resource) {
                    /** @var CommunityResource $resource */
                    $folder = CommunityResourceFiles::imagesFolder($resource->cuid);
                    $sizes = self::read($folder, $report, static fn (): ?array => self::sizeOfArticle((string) $resource->captured_images_disk, $folder));
                    if ($sizes === null) {
                        $counts['skipped']++;

                        continue;
                    }
                    if (! $dryRun) {
                        DB::table('community_resources')->where('id', $resource->id)->whereNull('captured_images_bytes')->update($sizes);
                    }
                    $counts['articles']++;
                    $counts['bytes'] += $sizes['captured_images_bytes'];
                }
            });

        return $counts;
    }

    /**
     * @template TSizes of array<string, int>
     *
     * @param  Closure(string): void  $report
     * @param  Closure(): (TSizes|null)  $sizes  Null: the file is missing
     * @return TSizes|null
     */
    private static function read(string $path, Closure $report, Closure $sizes): ?array
    {
        try {
            $found = $sizes();
        } catch (Throwable $e) {
            $found = null;
            Log::warning('Measure of the storage: file not readable', ['path' => $path, 'error' => $e->getMessage()]);
        }
        if ($found === null) {
            $report("Skipped {$path}: the file is missing or cannot be read");
        }

        return $found;
    }

    /**
     * The original as it is on the disk, and the original with the versions that are there
     *
     * @return array{size_bytes: int, stored_bytes: int}|null
     */
    private static function sizesOfImage(Upload $upload): ?array
    {
        $original = FilePlaces::find($upload->disk, $upload->path)?->size();
        if ($original === null) {
            return null;
        }

        $all = $original;
        foreach (array_diff(UploadFiles::paths($upload->path, $upload->sizes), [$upload->path]) as $version) {
            $all += FilePlaces::find($upload->disk, $version)?->size() ?? 0;
        }

        return ['size_bytes' => $original, 'stored_bytes' => $all];
    }

    /**
     * @return array{captured_images_bytes: int}|null Null: the configuration does not have the place, so nobody knows
     */
    private static function sizeOfArticle(string $place, string $folder): ?array
    {
        if (! FilePlaces::has($place)) {
            return null;
        }
        $bytes = 0;
        foreach (FilePlaces::files($place, $folder) as $file) {
            $bytes += $file->fileSize() ?? 0;
        }

        return ['captured_images_bytes' => $bytes];
    }
}
