<?php

namespace App\Actions\Uploads;

use App\Contracts\Uploads\BuildsUploadSizes;
use App\Models\Upload;
use App\Support\Files\FilePlaces;
use App\Support\UploadSizes;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds the smaller versions of the uploads of before #1207 (ADR 0040), in chunks. Safe to run again: it only reads
 * the uploads whose `sizes` is null, and it writes the list of widths after the files.
 */
final class BuildUploadSizes implements BuildsUploadSizes
{
    private const int CHUNK = 100;

    final public function build(bool $dryRun = false, ?Closure $report = null): array
    {
        $counts = ['built' => 0, 'small' => 0, 'skipped' => 0];
        $report ??= static function (string $line): void {};

        Upload::query()
            ->whereNull('sizes')
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($uploads) use ($dryRun, $report, &$counts) {
                foreach ($uploads as $upload) {
                    /** @var Upload $upload */
                    $counts[$this->buildFor($upload, $dryRun, $report)]++;
                }
            });

        return $counts;
    }

    /**
     * @param  Closure(string): void  $report
     * @return 'built'|'small'|'skipped'
     */
    private function buildFor(Upload $upload, bool $dryRun, Closure $report): string
    {
        try {
            $contents = FilePlaces::find($upload->disk, $upload->path)?->contents();
        } catch (Throwable $e) {
            $contents = null;
            Log::warning('Upload sizes: file not readable', ['upload' => $upload->cuid, 'error' => $e->getMessage()]);
        }

        $info = is_string($contents) ? @getimagesizefromstring($contents) : false;
        if (! is_string($contents) || $info === false) {
            $report("Skipped {$upload->path}: the file is missing or cannot be read");

            return 'skipped';
        }

        // The real width of the file decides, not the one in the database
        $widths = UploadSizes::widthsFor($info[0]);
        if ($widths === []) {
            if (! $dryRun) {
                $upload->update(['sizes' => [], ...self::sizeOnDisk($contents)]);
            }

            return 'small';
        }

        if ($dryRun) {
            $report('Would build '.implode(', ', $widths)." for {$upload->path}");

            return 'built';
        }

        $new = null;
        try {
            $new = FilePlaces::beside($upload->disk, $upload->path, ...UploadSizes::pathsFor($upload->path, $info[0]));
            // Another run can have built them since this one read the row: asked after the lines are there, so no other one begins
            if (Upload::query()->whereKey($upload->id)->whereNotNull('sizes')->exists()) {
                $new->named();
                $report("Skipped {$upload->path}: another run built its versions");

                return 'skipped';
            }
            $stored = UploadSizes::store($new, $contents, $info[0]);
            if ($stored['widths'] !== []) {
                DB::transaction(static function () use ($upload, $new, $stored, $contents): void {
                    // The image can be gone, or at another place, since then
                    Upload::query()->whereKey($upload->id)->where('disk', $new->place)->lock('for no key update')->firstOrFail()
                        ->update(['sizes' => $stored['widths'], ...self::sizeOnDisk($contents, $stored['bytes'])]);
                    $new->named();
                });

                return 'built';
            }
        } catch (Throwable $e) {
            Log::warning('Upload sizes: cannot write', ['upload' => $upload->cuid, 'error' => $e->getMessage()]);
        }
        $new?->giveUp();
        $report("Skipped {$upload->path}: the versions could not be built");

        return 'skipped';
    }

    /**
     * The size of the original and what the image takes with its versions (#1909)
     *
     * @return array{size_bytes: int, stored_bytes: int}
     */
    private static function sizeOnDisk(string $contents, int $versions = 0): array
    {
        return ['size_bytes' => strlen($contents), 'stored_bytes' => strlen($contents) + $versions];
    }
}
