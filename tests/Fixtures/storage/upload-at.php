<?php

/*
 * One person who uploads an image at a given moment (#1909): StorageLimitTest starts several of these processes, so the uploads
 * run at the same time on real connections, with the code of the application and nothing in common but the database and the disk.
 *
 *   php upload-at.php <database> <root of the disk> <limit in bytes> <user> <community> <moment>
 *
 * Writes "stored", or "refused" with the reason.
 */

use App\Contracts\Uploads\UploadsImages;
use App\Exceptions\StorageFullException;
use App\Models\Community;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;

[, $database, $root, $limit, $user, $community, $moment] = $argv;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config()->set('database.connections.pgsql.database', $database);
config()->set('filesystems.uploads_disk', 'public');
config()->set('filesystems.disks.public.root', $root);
config()->set('communities.storage_bytes', (int) $limit);

$input = ['file' => UploadedFile::fake()->image('photo.jpg', 1500, 900), 'alt' => 'A photo'];
[$user, $community] = [User::query()->findOrFail($user), Community::query()->findOrFail($community)];

while (microtime(true) < (float) $moment) {
    usleep(500);
}

try {
    app(UploadsImages::class)->upload($user, $community, $input);
    echo 'stored';
} catch (StorageFullException $e) {
    echo 'refused '.($e->getMetadata()['reason'] ?? '');
}
