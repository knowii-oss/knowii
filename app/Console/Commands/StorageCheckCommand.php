<?php

namespace App\Console\Commands;

use App\Contracts\Files\ChecksPlaces;
use App\Support\ByteSizes;
use App\Support\Files\FilePlaces;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlaceState;
use App\Support\Files\StorageCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Tries an added place for the files of the members, and opens it (#1943, ADR 0100, SELF_HOSTING.md, "Another disk for the files")
 */
#[Signature('storage:check {place : The name of the place in STORAGE_PLACES} {--take : The files of this folder are ours, but its mark is not the one of the database (a backup that came back, a new address of the instance)}')]
#[Description('Check another place for the files of the members, and open it')]
class StorageCheckCommand extends Command
{
    public function handle(ChecksPlaces $checks): int
    {
        $place = $this->argument('place');
        $take = (bool) $this->option('take');
        // Without a folder there is nothing to take: the check says why
        if ($take && FilePlaces::isAdded($place) && PlaceState::of($place)->opens) {
            ['there' => $there, 'named' => $named, 'whose' => $whose] = $checks->filesThere($place);
            $this->line('The folder has '.number_format($there).' of the '.number_format($named)." files that the database names at the place \"{$place}\".");
            if ($whose !== '') {
                $this->warn($whose);
            }
            if (! $this->confirm('Take this folder as the place "'.$place.'"? The instance writes and deletes there from now on.')) {
                $this->line('Nothing changed.');

                return self::FAILURE;
            }
        }

        ['problem' => $problem, 'isFirst' => $isFirst, 'seconds' => $seconds] = $checks->check($place, $take);
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $folder = PlaceFolder::of($place);
        [$total, $free] = [$folder?->totalBytes(), $folder?->freeBytes()];
        $this->info("The place \"{$place}\" is open".($total === null || $free === null ? '' : ': '.ByteSizes::inWords($total).', '.ByteSizes::inWords($free).' free').'. It took a file of 32 MB in '.number_format($seconds, 1).' seconds.');
        $warning = StorageCheck::warning($place);
        if ($warning !== null) {
            $this->warn($warning);
        }
        if ($isFirst) {
            $this->line("Next: STORAGE_COURSE_FILES={$place} and STORAGE_FILMS={$place} send the files of new communities there. The communities that exist stay where they are.");
        }

        return self::SUCCESS;
    }
}
