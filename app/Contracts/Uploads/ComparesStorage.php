<?php

namespace App\Contracts\Uploads;

interface ComparesStorage
{
    /**
     * Compares the rows of the files with the files on the disks (#1909, ADR 0089): the uploaded images with their smaller
     * versions, the files of the courses and the images of the captured articles. It logs what is different, with the paths of the
     * first ones, and it writes and deletes nothing. What is younger than one day is left out: an upload or a delete can be on its
     * way. With $withNew it counts too, for an instance that was just restored: nothing is on its way there. An image without a
     * measured size (`uploads:measure`) counts for its file only.
     *
     * A place that is closed says nothing for sure, so nothing of it counts: the answer names it with its problem (#1943). The missing
     * files and the files without a row of an added place come by name: the operator asks for the first ones, and deletes the second
     * ones. At a place that this instance only reads, the second ones can be of another instance: the answer has the reason and no name.
     *
     * @return array{missing_files: int, files_without_row: int, other_sizes: int, not_compared?: array<string, string>, only_read?: array<string, string>, at_added_places?: array<string, array{missing_files?: list<string>, files_without_row?: list<string>}>} The rows without a file, the files without a row, and the rows whose files take another size
     */
    public function compare(bool $withNew = false): array;
}
