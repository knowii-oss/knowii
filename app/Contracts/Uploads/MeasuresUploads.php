<?php

namespace App\Contracts\Uploads;

use Closure;

interface MeasuresUploads
{
    /**
     * Writes what the files of before #1909 take: the images whose `stored_bytes` is null, and the images of the captured
     * articles whose `captured_images_bytes` is null (ADR 0089). It reads the files, and it changes none. A file that is
     * missing or cannot be read is reported and skipped, and its row stays as it is.
     *
     * With $dryRun nothing is written, and the counts are what a real run would do.
     *
     * @param  (Closure(string): void)|null  $report  Called with one line for each row that is skipped
     * @return array{images: int, articles: int, skipped: int, bytes: int} The rows that were measured, the rows that were skipped, and what the measured files take
     */
    public function measure(bool $dryRun = false, ?Closure $report = null): array;
}
