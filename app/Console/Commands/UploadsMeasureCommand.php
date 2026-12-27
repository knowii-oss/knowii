<?php

namespace App\Console\Commands;

use App\Contracts\Uploads\MeasuresUploads;
use App\Support\ByteSizes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Measures the files that were stored before the storage of a community was counted (#1909, ADR 0089). Run it once after the
 * migration, and again when a file was skipped.
 */
#[Signature('uploads:measure {--dry-run : Read the files and count, without writing anything}')]
#[Description('Measure the images that have no size yet, for the storage of the communities')]
class UploadsMeasureCommand extends Command
{
    public function handle(MeasuresUploads $measurer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = $measurer->measure($dryRun, fn (string $line) => $this->line($line));

        // The sum reads the indexes only when the table is vacuumed: after many written rows, this keeps it fast
        if (! $dryRun && $counts['images'] + $counts['articles'] > 0 && DB::transactionLevel() === 0) {
            DB::statement('VACUUM (ANALYZE) uploads');
            DB::statement('VACUUM (ANALYZE) community_resources');
        }

        $this->table(['Files', $dryRun ? 'To do' : 'Done'], [
            ['Images measured', $counts['images']],
            ['Articles measured', $counts['articles']],
            ['Skipped (missing or unreadable file)', $counts['skipped']],
            ['What the measured files take', ByteSizes::inWords($counts['bytes'])],
        ]);

        return self::SUCCESS;
    }
}
