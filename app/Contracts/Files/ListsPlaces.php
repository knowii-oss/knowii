<?php

namespace App\Contracts\Files;

interface ListsPlaces
{
    /**
     * Each place for the files of the members (#1943, ADR 0100): the ones of today, the added ones, and the ones that only a row still
     * names.
     *
     * @return list<array{name: string, isAdded: bool, state: 'open'|'only reads'|'closed', problem: ?string, files: int, bytes: int, communities: int, settings: list<string>, freeBytes: ?int, totalBytes: ?int, canGo: bool}> `settings`: the ones for new communities that send files there. `canGo`: nothing names an added place
     */
    public function list(): array;

    /**
     * The number of communities whose new files go to another place than the settings for new communities say, by their kind of file
     *
     * @return array{course_files: int, films: int}
     */
    public function communitiesElsewhere(): array;
}
