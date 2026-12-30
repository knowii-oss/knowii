<?php

/*
 * One function says where a new file of a member goes, and one class reads and deletes it there (#1943, ADR 0100). This test reads the
 * code of the application and finds each file that can touch a disk in another way. It does not know what such a file does: a person
 * writes the reason below.
 */

/**
 * The files that touch a disk by themselves: why, and the disks that each one may name. An allow list: a file of a member is never a
 * reason
 *
 * @var array<string, array{0: string, 1?: list<string>}>
 */
const ONE_DOOR_FILES = [
    // They ask the door from the next commits on
    'app/Actions/CourseMaterials/CreateCourseMaterial.php' => ['a file of a course', ['CourseMaterials::disk()', '$disk']],
    'app/Actions/Uploads/BuildUploadSizes.php' => ['the sizes of an image', ['$upload->disk']],
    'app/Actions/Uploads/CompareStorage.php' => ['the comparison'],
    'app/Actions/Uploads/MeasureUploads.php' => ['the measure', ['$upload->disk', '$name']],
    'app/Actions/Uploads/UploadImage.php' => ['an image', ['$disk']],
    'app/Actions/Users/UpdateAvatar.php' => ['a picture', ['$disk']],
    'app/Support/Files/StoredFiles.php' => ['an image on this server', ['$disk']],
    'app/Support/Films/FilmResponse.php' => ['a film', ['(string) $film->disk']],
    'app/Support/Films/MediaDisk.php' => ['the free space', ['self::DISK']],
    'app/Support/UploadSizes.php' => ['the sizes of an image', ['$disk']],

    // The door
    'app/Support/Files/FilePlaces.php' => ['the door', ['$disk']],

    // No files of a member
    'app/Actions/Communities/ExportCommunity.php' => ['the export file, made in a folder of its own and then kept in the folder of the exports', ['self::DISK', '$film->disk']],
    'app/Actions/Retention/PruneExpiredData.php' => ['the export files whose time is over', ['ExportCommunity::DISK']],
    'app/Actions/Users/ExportUser.php' => ['the export file, made in a folder of its own and then kept in the folder of the exports', ['self::DISK']],
    'app/Support/ArticleImages.php' => ['the downloaded image in the temporary folder, before it is an image of the instance', ['$disk']],
    'app/Support/AudienceImports/AudienceFile.php' => ['the lines of a list, in memory'],
    'app/Support/ImageProcessor.php' => ['the pixels of an image, in memory'],
    'app/Support/JsonExportFile.php' => ['a part of an export file'],
    'app/Support/ResourceImages.php' => ['the downloaded image in the temporary folder, before it is an image of the instance', ['$disk']],
    'app/Support/Rooms/RecorderCheck.php' => ['the mark of the recorder', ['RecordingList::DISK']],
    'app/Support/Rooms/RecordingList.php' => ['the files of a recording, never at a place: the film that is made of them asks the door', ['self::DISK']],
    'app/Support/Rooms/RecordingParts.php' => ['the files of a recording, never at a place: the film that is made of them asks the door', ['RecordingList::DISK']],
];

/**
 * The files of the list that another branch brings: they are allowed to be missing (#1939)
 */
const ONE_DOOR_COMING = ['app/Support/Rooms/RecordingParts.php'];

/**
 * What can touch a disk
 */
const ONE_DOOR_WORDS = [
    '/\bStorage::/',
    '/\b(Filesystem|FilesystemManager|FilesystemAdapter|FilesystemOperator|LocalFilesystemAdapter|S3Client)\b/',
    '/[\'"]filesystem(\.disk|\.cloud)?[\'"]/',
    // A file of a request that goes to a disk by itself. The recorder has a function with this name too
    '/(?<!\$this)(?<!\bRecorder::class\))->(store|storeAs|storePublicly|storePubliclyAs|move|moveTo)\(/',
    // The facade File
    '/\bFile::(put|copy|move|delete|append|prepend|replace|replaceInFile|link|relativeLink|chmod|makeDirectory|ensureDirectoryExists|moveDirectory|copyDirectory|deleteDirectory|deleteDirectories|cleanDirectory)\(/',
    // The functions and the classes of PHP that write, move or delete
    '/(?<![\w>:$])(?<!function )\\\\?(fopen|fwrite|fputs|fputcsv|file_put_contents|ftruncate|stream_copy_to_stream|copy|rename|unlink|mkdir|rmdir|touch|chmod|chown|symlink|link|tempnam|tmpfile|move_uploaded_file|imagewebp|imagepng|imagejpeg|imagegif|imageavif|exec|shell_exec|system|passthru|proc_open|popen)\(/',
    '/\b(ZipArchive|PharData|SplFileObject|SplTempFileObject)\b/',
];

/**
 * The code without its comments and without its `use` lines: they name a class and touch nothing
 */
function oneDoorClean(string $php): string
{
    $code = implode('', array_map(
        static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token->text,
        PhpToken::tokenize($php),
    ));

    return (string) preg_replace('/^use [^;]+;/m', '', $code);
}

/**
 * The code of the application by its path from the root
 *
 * @return array<string, string>
 */
function oneDoorCode(): array
{
    $root = dirname(__DIR__, 2);
    $code = [];
    foreach (['app', 'routes', 'bootstrap'] as $folder) {
        foreach (applicationPhpFiles($root.'/'.$folder) as $path) {
            $name = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if (! str_starts_with($name, 'bootstrap/cache/')) {
                $code[$name] = oneDoorClean((string) file_get_contents($path));
            }
        }
    }
    ksort($code);

    return $code;
}

function oneDoorTouchesADisk(string $code): bool
{
    return array_any(ONE_DOOR_WORDS, static fn (string $words): bool => preg_match($words, $code) === 1);
}

/**
 * The sentences for the developer, one for each file that goes around the door
 *
 * @param  array<string, string>  $code
 * @return list<string>
 */
function oneDoorProblems(array $code): array
{
    $problems = [];
    foreach ($code as $file => $text) {
        if (! oneDoorTouchesADisk($text)) {
            continue;
        }
        if (! isset(ONE_DOOR_FILES[$file])) {
            $problems[] = "{$file} touches a disk by itself: ask FilePlaces::forNew(\$community, \$kind, \$path) where a new file of a member goes, or add {$file} to ONE_DOOR_FILES in this test with the reason why it is no file of a member.";

            continue;
        }
        preg_match_all('/\bStorage::(\w+)\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)/', $text, $calls, PREG_SET_ORDER);
        foreach ($calls as [, $function, $disk]) {
            if ($function !== 'disk' || ! in_array(trim($disk), ONE_DOOR_FILES[$file][1] ?? [], true)) {
                $problems[] = "{$file} uses a disk that its line in ONE_DOOR_FILES does not name (Storage::{$function}({$disk})): ask FilePlaces where this file goes, or add the disk to that line.";
            }
        }
    }

    return $problems;
}

test('only the files of this list touch a disk, and each one its own disks', function () {
    expect(oneDoorProblems(oneDoorCode()))->toBe([]);
});

test('the list has no file that touches no disk any more', function () {
    $code = oneDoorCode();
    $touch = array_keys(array_filter($code, oneDoorTouchesADisk(...)));

    expect(array_values(array_diff(array_keys(ONE_DOOR_FILES), $touch, array_diff(ONE_DOOR_COMING, array_keys($code)))))->toBe([]);
});

test('a new writer reads one sentence that says what to do', function (string $line) {
    $problems = oneDoorProblems(['app/Actions/Films/StoreFilm.php' => "<?php\nfinal class StoreFilm { public function store(\$file, \$disk): void { {$line} } }"]);

    expect($problems)->toBe(['app/Actions/Films/StoreFilm.php touches a disk by itself: ask FilePlaces::forNew($community, $kind, $path) where a new file of a member goes, or add app/Actions/Films/StoreFilm.php to ONE_DOOR_FILES in this test with the reason why it is no file of a member.']);
})->with([
    'the facade' => ['Storage::disk("public")->put("a.webp", "x");'],
    'the facade with its whole name' => ['\Illuminate\Support\Facades\Storage::put("a.webp", "x");'],
    'the manager of the application' => ['app("filesystem")->disk("public")->put("a.webp", "x");'],
    'the class of the manager' => ['app(FilesystemManager::class)->put("a.webp", "x");'],
    'a file of a request' => ['$file->storeAs("films", "a.mp4");'],
    'a file of a request that moves' => ['$file->move(storage_path("app"), "a.mp4");'],
    'the facade File' => ['File::put($file, "x");'],
    'a function of PHP' => ['file_put_contents($file, "x");'],
    'a function of PHP with its whole name' => ['\copy($file, $disk);'],
    'a function of PHP that hides its errors' => ['@rename($file, $disk);'],
    'a stream' => ['fopen($file, "wb");'],
    'an image' => ['imagewebp($file, $disk);'],
    'another program' => ['exec("cp a b");'],
]);

test('what only looks like a disk is no problem', function (string $line) {
    $code = oneDoorClean("<?php\nuse Illuminate\\Support\\Facades\\Storage;\nfinal class Shelf {\n{$line}\n}");

    expect(oneDoorProblems(['app/Models/Shelf.php' => $code]))->toBe([]);
})->with([
    'a function with the name of one of PHP' => ['public function link(): void { $this->link(); self::copy(); }'],
    'the recorder' => ['public function start(): void { app(Recorder::class)->store("recording", 1); }'],
    'its own function' => ['public function put(): void { $this->store(1); $this->move(1); }'],
    'a comment' => ['/** Storage::disk("public") */ private int $a = 1; // unlink($a)'],
    'a reader of the facade File' => ['public function read(): string { return File::get("a"); }'],
]);

test('a file of the list keeps to its disks', function (string $line, string $said) {
    $problems = oneDoorProblems(['app/Support/Rooms/RecordingList.php' => "<?php\nfinal class RecordingList { public function a(\$disk): void { {$line} } }"]);

    expect($problems)->toHaveCount(1)->and($problems[0])->toContain('app/Support/Rooms/RecordingList.php', $said, 'ask FilePlaces where this file goes');
})->with([
    'another disk' => ['Storage::disk("public")->put("a", "x");', 'Storage::disk("public")'],
    'a disk in a variable' => ['Storage::disk($disk)->put("a", "x");', 'Storage::disk($disk)'],
    'the disk without a name' => ['Storage::put("a", "x");', 'Storage::put('],
]);
