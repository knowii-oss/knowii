<?php

namespace App\Contracts\Uploads;

interface ComparesStorage
{
    /**
     * Compares the rows of the files with the files on the disks (#1909, ADR 0089): the uploaded images with their smaller
     * versions, the files of the courses and the images of the captured articles. It logs what is different, with the paths of the
     * first ones, and it writes and deletes nothing. What is younger than one day is left out: an upload or a delete can be on its
     * way. An image without a measured size (`uploads:measure`) counts for its file only.
     *
     * A place that is closed says nothing for sure, so nothing of it counts: the answer names it with its problem (#1943). The files
     * without a row of an added place come by name, because the operator deletes them there.
     *
     * @return array{missing_files: int, files_without_row: int, other_sizes: int, not_compared?: array<string, string>, at_added_places?: array<string, list<string>>} The rows without a file, the files without a row, and the rows whose files take another size
     */
    public function compare(): array;
}
