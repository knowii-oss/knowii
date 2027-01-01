<?php

use App\Support\Files\FilePlaces;
use App\Support\Files\PlaceSettings;

// More places for the files of the members: another disk of this server (#1943, SELF_HOSTING.md, "Another disk for the files"). A wrong
// value closes its place and never stops the start
$added = PlaceSettings::read(static fn (string $name): string|bool|int|float|null => env($name));

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    /*
    | The places of the files of the members (#1943, ADR 0100), and the kinds of files that each one holds. A place is a disk of this
    | file. The row of a file names its place, and the row of a community names the places of its new files (App\Support\Files\FilePlaces).
    | A disk that is not in this list holds no file of a member.
    |
    | The ones of today: "public" has images and pictures, "local" has files of courses, "replays" has films. One more disk is one more
    | line: 'archive' => ['course_files', 'films'], or 'archive' => ['images', 'pictures']. Never of both groups: files of courses and
    | films ask for a right. A disk that is not on this server holds files of courses only.
    */
    'places' => [
        ...FilePlaces::OF_TODAY,
        ...$added->kinds(),
    ],

    /*
    | The added places by their names, each with its group and with what is wrong in its settings, and the problems of names that can be
    | no place.
    */
    'added_places' => $added->places,
    'place_problems' => $added->problems,

    /*
    | Where the files of a new community go (App\Support\Files\PlacesOfNewCommunities). Empty: the places of today. The communities that
    | exist stay where they are. Images have no other place in this version.
    */
    'places_of_new_communities' => [
        'course_files' => env('STORAGE_COURSE_FILES'),
        'films' => env('STORAGE_FILMS'),
        'images' => env('STORAGE_IMAGES'),
    ],

    /*
    | Settings of before the places (#1943). Only the migrations read them: an instance that still uses one reads at its update what to
    | do (SELF_HOSTING.md, "The places of the files").
    */
    'settings_of_before' => [
        'UPLOADS_DISK' => env('UPLOADS_DISK'),
        'COURSE_MATERIALS_DISK' => env('COURSE_MATERIALS_DISK'),
        'UPLOADS_PUBLIC_URL' => env('UPLOADS_PUBLIC_URL'),
    ],

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'throw' => false,
        ],

        /*
        | The volume that the application shares with the recorder of the live rooms (#1938, ADR 0094). Private, and outside
        | storage/app: the files of a recording are in no backup, and no address leads to them.
        */
        'media-work' => [
            'driver' => 'local',
            'root' => storage_path('media-work'),
            'throw' => false,
        ],

        // The volume where the film maker works (#1939): one folder for each film that is made. Private, and in no backup
        'media-films' => [
            'driver' => 'local',
            'root' => storage_path('media-films'),
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/files',
            'visibility' => 'public',
            'throw' => false,
        ],

        // The films of the replays (#1937, ADR 0096), in a place of their own: a row of a replay and the address of the web server
        // name nothing but a film. Private: the application asks the right before each part
        'replays' => [
            'driver' => 'local',
            'root' => storage_path('app/replays'),
            'throw' => false,
        ],

        // The list of what people deleted or took out (#1941, ADR 0104): a restore takes the newest one, whatever the day of the database is
        'removals' => [
            'driver' => 'local',
            'root' => storage_path('app/removals'),
            'throw' => false,
        ],

        ...$added->disks(storage_path(PlaceSettings::FOLDER)),

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        // The address of a stored image (#1945, ADR 0098), WARNING: aligned with App\Support\Files\FileAddress
        public_path('files') => storage_path('app/public'),
    ],

];
