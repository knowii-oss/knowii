<?php

namespace App\Actions\Files;

use App\Contracts\Files\ChecksPlaces;
use App\Models\StoragePlace;
use App\Support\AdvisoryLocks;
use App\Support\ByteSizes;
use App\Support\Files\FilePlaces;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlacesInUse;
use App\Support\Files\PlaceState;
use App\Support\Files\PlaceTrial;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks an added place, and opens it (#1943, ADR 0100)
 */
final class CheckPlace implements ChecksPlaces
{
    public const int TRIAL_BYTES = 32 * ByteSizes::MB;

    private const int CHUNK = 1000;

    public function __construct(private readonly int $trialBytes = self::TRIAL_BYTES) {}

    final public function filesThere(string $place): array
    {
        $folder = PlaceFolder::of($place);
        $found = ['there' => 0, 'named' => 0];
        foreach (PlacesInUse::FILES as [$table, $disk, , $path]) {
            if ($path === null) {
                continue;
            }
            DB::table($table)->select(['id', "{$path} as path"])->where($disk, $place)->whereNotNull($path)->lazyById(self::CHUNK)
                ->each(static function (object $row) use ($folder, &$found): void {
                    /** @var object{path: string} $row */
                    $found['named']++;
                    if ($folder !== null && is_file($folder->root.'/'.$row->path) && $folder->holds($row->path)) {
                        $found['there']++;
                    }
                });
        }

        return $found;
    }

    final public function check(string $place, bool $take = false): array
    {
        $isFirst = StoragePlace::query()->where('name', $place)->doesntExist();
        $answer = $this->tryPlace($place, $take);
        // A place that was open stays in the list with its problem. A place that never was has nothing to store
        StoragePlace::query()->where('name', $place)->update($answer['problem'] === null
            ? ['problem' => null, 'problem_at' => null, 'problem_from' => null]
            : ['problem' => $answer['problem'], 'problem_at' => now(), 'problem_from' => (string) gethostname()]);

        return [...$answer, 'isFirst' => $isFirst];
    }

    /**
     * @return array{problem: ?string, seconds: float}
     */
    private function tryPlace(string $place, bool $take): array
    {
        $refused = static fn (string $problem): array => ['problem' => $problem, 'seconds' => 0.0];
        if (! FilePlaces::has($place) && ! isset(PlacesInUse::all()[$place])) {
            // A typing mistake: no file is lost
            $names = array_keys(config()->array('filesystems.added_places', []));

            return $refused("The place \"{$place}\" is not in the settings. ".($names === [] ? 'STORAGE_PLACES is empty.' : 'STORAGE_PLACES has: '.implode(', ', $names).'.'));
        }
        $state = PlaceState::of($place);
        $folder = PlaceFolder::of($place);
        if (! FilePlaces::isAdded($place) || ! $state->opens || $folder === null) {
            return $refused($state->problem ?? "The place \"{$place}\" is one of the places that each instance has. It needs no check.");
        }
        $row = StoragePlace::query()->where('name', $place)->first();
        $mark = PlaceMark::read($folder->root);
        $isNew = $row === null && $mark === null;
        if (! $state->writes && ! $isNew && (! $take || ($row !== null && $row->holds !== self::holds($place)))) {
            return $refused((string) $state->problem);
        }
        // From here, the place is right, new, or the operator takes it
        if (! $state->writes && ! $folder->isADiskOfItsOwn()) {
            return $refused("The place \"{$place}\" is not a disk of its own: it is on the disk of the server. The disk must be mounted at the folder of the place itself ({$folder->root}), not above it. With Docker, KNOWII_PLACES_DIR is the folder above the disk: stop the containers (down), mount the disk, start them again (up).");
        }
        $other = $mark === null ? null : StoragePlace::query()->where('name', '!=', $place)->get(['name', 'mark'])->first(static fn (StoragePlace $other): bool => $mark->is($other->mark));
        if ($other !== null) {
            return $refused("The folder of the place \"{$place}\" has the mark of the place \"{$other->name}\": it is the same disk, or a copy of it. One disk is one place.");
        }
        ['problem' => $problem, 'seconds' => $seconds] = PlaceTrial::run($folder, $this->trialBytes);
        if ($problem !== null) {
            return $refused("The place \"{$place}\" does not work: {$problem}. ".self::whatToDo($folder, $problem));
        }
        $problem = $state->writes ? null : self::open($place, $folder, $mark);

        return $problem === null ? ['problem' => null, 'seconds' => $seconds] : $refused($problem);
    }

    /**
     * Write the mark into the folder and into the database, one check at a time
     */
    private static function open(string $place, PlaceFolder $folder, ?PlaceMark $before): ?string
    {
        $new = Str::random(40);
        try {
            return DB::transaction(static function () use ($place, $folder, $before, $new): ?string {
                DB::select('select pg_advisory_xact_lock(?, ?)', [AdvisoryLocks::PLACE_CHECK, 0]);
                if (! PlaceMark::same(PlaceMark::read($folder->root), $before)) {
                    return "Another check of the place \"{$place}\" ran at the same time. Start this one again.";
                }
                if (! ($before === null ? PlaceMark::make($folder->root, $new) : PlaceMark::replace($folder->root, $new))) {
                    return "The place \"{$place}\" did not take the file with its mark. ".self::whatToDo($folder);
                }
                StoragePlace::query()->updateOrCreate(['name' => $place], ['holds' => self::holds($place), 'mark' => $new, 'opened_at' => now()]);

                return null;
            });
        } catch (Throwable $e) {
            if ($before === null && PlaceMark::read($folder->root)?->is($new) === true) {
                PlaceMark::remove($folder->root);
            }

            throw $e;
        }
    }

    private static function holds(string $place): string
    {
        return config()->string("filesystems.added_places.{$place}.holds");
    }

    private static function whatToDo(PlaceFolder $folder, string $problem = ''): string
    {
        if (str_contains($problem, 'Permission denied')) {
            return 'The user of the application must be able to write there. On the server: sudo chown '.posix_geteuid().':'.posix_getegid().' <the folder where the disk is mounted>';
        }
        $free = $folder->freeBytes();

        return ($free === null ? '' : 'The disk has '.ByteSizes::inWords($free).' free. ').'Look at it with findmnt, df and dmesg.';
    }
}
