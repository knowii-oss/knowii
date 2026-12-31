<?php

use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiSpaceType;
use App\Models\LooseFile;
use App\Support\Files\PlacesInUse;
use App\Support\Files\StorageCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * What names a place (#1943, ADR 0100). A place that something names must stay in the settings, so nothing may be forgotten here
 */

afterEach(fn () => OtherDisk::clean());

test('each column of the database that names a place is known', function () {
    $columns = array_map(static fn (object $column): string => $column->table_name.'.'.$column->column_name, DB::select(<<<'SQL'
        select table_name, column_name from information_schema.columns
        where table_schema = current_schema() and data_type in ('character varying', 'text') and column_name ~ '(^|_)(disk|place)$'
        order by 1, 2
        SQL));
    $known = [
        ...array_map(static fn (array $file): string => $file[0].'.'.$file[1], PlacesInUse::FILES),
        ...array_map(static fn (KnowiiFileKind $kind): string => 'communities.'.$kind->column(), array_filter(KnowiiFileKind::cases(), static fn (KnowiiFileKind $kind): bool => $kind->column() !== null)),
        // A deleted file that is still there: it counts as a file
        'loose_files.place',
        // Where an event takes place, in the words of its host
        'events.place',
    ];

    expect($columns)->toEqualCanonicalizing($known);
});

test('it counts the rows, the bytes and the communities of each place', function () {
    foreach (['public', 'local', 'replays'] as $disk) {
        Storage::fake($disk);
    }
    $c = communityWithMembers();
    communityWithMembers();
    $image = StorageFiles::image($c['member'], $c['community']);
    $material = StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course));
    StorageFiles::film(StorageFiles::event($c['community']));
    DB::table('communities')->where('id', $c['community']->id)->update(['course_files_place' => 'disk2', 'films_place' => 'disk2']);
    DB::table('course_materials')->update(['disk' => 'disk2']);
    $total = DB::table('communities')->count();
    // A deleted file that waits counts, and one that is gone does not
    foreach ([['disk2', null], ['disk2', now()], ['left', null]] as $number => [$place, $goneAt]) {
        LooseFile::query()->create(['place' => $place, 'path' => "films/a/{$number}.mp4", 'state' => LooseFile::GOING, 'gone_at' => $goneAt, 'next_try_at' => now()]);
    }

    $all = PlacesInUse::all();
    expect($all['disk2'])->toBe(['files' => 2, 'bytes' => $material->size_bytes, 'communities' => 1])
        ->and($all['left'])->toBe(['files' => 1, 'bytes' => 0, 'communities' => 0])
        ->and($all['public'])->toBe(['files' => 1, 'bytes' => $image->fresh()->stored_bytes, 'communities' => $total])
        ->and($all['local'])->toBe(['files' => 0, 'bytes' => 0, 'communities' => $total - 1])
        ->and($all['replays'])->toBe(['files' => 1, 'bytes' => 30 * 1024, 'communities' => $total - 1])
        ->and(PlacesInUse::inWords($all['disk2']))->toBe('2 files and 1 community')->and(PlacesInUse::inWords(null))->toBeNull();
});

test('the health check names a place that left the settings while files are there', function () {
    OtherDisk::open();
    config()->set('filesystems.added_places', []);
    config()->set('filesystems.places', array_diff_key(config('filesystems.places'), ['disk2' => 0]));
    expect(StorageCheck::applies())->toBeFalse()->and(StorageCheck::problem())->toBeNull();

    DB::table('communities')->where('id', communityWithMembers()['community']->id)->update(['films_place' => 'disk2']);
    expect(StorageCheck::applies())->toBeTrue()->and(StorageCheck::problem())->toBe('The place "disk2" is not in the settings, and 1 community names it. Write it in STORAGE_PLACES again. Is it in .env already? With Docker, make the containers again (up -d --wait). Without Docker, run php artisan config:cache.');
});
