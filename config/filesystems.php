<?php

use App\Enums\KnowiiFileKind;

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
    | Disk of the new images of the members (#1178). Each row names the disk of its image, and the address of an image is one of the
    | instance (#1945, ADR 0098). A disk with the driver "local": the application sends the images that are not on "public".
    */
    'uploads_disk' => env('UPLOADS_DISK', 'public'),

    /*
    | The places of the files of the members (#1943, ADR 0100), and the kinds of files that each one holds. A place is a disk of this
    | file. The row of a file names its place, and the row of a community names the places of its new files (App\Support\Files\FilePlaces).
    | A disk that is not in this list holds no file of a member.
    |
    | A place holds files that ask for a right (courses, films), or images and pictures, and never both: the web server sends the
    | files of "public" by itself.
    */
    'places' => [
        'public' => [KnowiiFileKind::Images->value, KnowiiFileKind::Pictures->value],
        'local' => [KnowiiFileKind::CourseFiles->value],
        'replays' => [KnowiiFileKind::Films->value],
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

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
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

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
        ],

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
        // The address of before: for the pages that are open during the update
        public_path('storage') => storage_path('app/public'),
    ],

];
