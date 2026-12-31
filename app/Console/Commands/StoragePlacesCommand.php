<?php

namespace App\Console\Commands;

use App\Contracts\Files\ListsPlaces;
use App\Models\LooseFile;
use App\Support\ByteSizes;
use App\Support\Files\PlacesInUse;
use App\Support\Files\PlacesOfNewCommunities;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The places for the files of the members, and what still names each one (#1943, ADR 0100)
 */
#[Signature('storage:places')]
#[Description('List the places for the files of the members: open or closed, their files, their free space, and what still names them')]
class StoragePlacesCommand extends Command
{
    public function handle(ListsPlaces $lists): int
    {
        $places = $lists->list();
        $this->table(['Place', 'State', 'Files', 'Size', 'Space left', 'New files of'], array_map(static fn (array $place): array => [
            $place['name'],
            $place['state'],
            number_format($place['files']),
            ByteSizes::inWords($place['bytes']),
            $place['freeBytes'] === null ? '' : ByteSizes::inWords($place['freeBytes']).' of '.ByteSizes::inWords((int) $place['totalBytes']),
            implode(', ', [...($place['communities'] === 0 ? [] : [PlacesInUse::inWords(['files' => 0, 'bytes' => 0, 'communities' => $place['communities']])]), ...array_map(static fn (string $setting): string => "new ones ({$setting})", $place['settings'])]),
        ], $places));
        foreach ($places as $place) {
            if ($place['problem'] !== null) {
                $this->warn($place['problem']);
            }
            $waiting = LooseFile::query()->stillThere()->where('place', $place['name'])->count();
            if ($waiting > 0) {
                $this->line("Deleted files that wait at the place \"{$place['name']}\", counted above: ".number_format($waiting).'. They go by themselves (storage:settle).');
            }
            $new = LooseFile::query()->where('state', LooseFile::NEW)->where('place', $place['name'])->count();
            if ($new > 0) {
                $this->line("Files that somebody adds now at the place \"{$place['name']}\", counted above: ".number_format($new).'. What a process left that stopped goes after an hour (storage:settle).');
            }
            if ($place['canGo']) {
                $this->line("Nothing names the place \"{$place['name']}\": no file, no community and no setting for new communities. When storage:compare lists no file there, its name can go out of STORAGE_PLACES.");
            }
        }
        foreach (PlacesOfNewCommunities::problems() as $problem) {
            $this->warn($problem);
        }
        $elsewhere = array_filter($lists->communitiesElsewhere());
        foreach ($elsewhere as $kind => $count) {
            $this->line(number_format($count).($count === 1 ? ' community sends its' : ' communities send their').' new '.($kind === 'films' ? 'films' : 'files of courses').' to another place than a new community does.');
        }

        return self::SUCCESS;
    }
}
