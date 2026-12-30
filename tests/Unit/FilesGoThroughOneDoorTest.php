<?php

use App\Support\Files\FilePlaces;
use App\Support\Rooms\RecordingList;

/*
 * One function says where a new file of a member goes, and one class reads and deletes it there (#1943, ADR 0100). This test reads the
 * code of the application and finds the files that use one of the words below. It does not know what such a file does: a person writes
 * the reason.
 */

/**
 * The files that touch a disk by themselves: why, and the disks that each one may name. An allow list: a file of a member is never a
 * reason
 *
 * @var array<string, array{0: string, 1?: list<string>}>
 */
const ONE_DOOR_FILES = [
    // The door
    'app/Support/Files/FilePlaces.php' => ['the door', ['$place']],
    'app/Support/Files/NewFile.php' => ['a new file, with the disk that the door gave it'],
    'app/Support/Files/PlacedFile.php' => ['a file that is there, with the disk that the door gave it'],

    // No files of a member
    'app/Actions/Communities/ExportCommunity.php' => ['the export file, made in a folder of its own and then kept in the folder of the exports', ['self::DISK']],
    'app/Actions/Retention/PruneExpiredData.php' => ['the export files whose time is over', ['ExportCommunity::DISK']],
    'app/Actions/Users/ExportUser.php' => ['the export file, made in a folder of its own and then kept in the folder of the exports', ['self::DISK']],
    'app/Support/ArticleImages.php' => ['the downloaded image in the temporary folder, before it is an image of the instance'],
    'app/Support/AudienceImports/AudienceFile.php' => ['the lines of a list, in memory'],
    'app/Support/ImageProcessor.php' => ['the pixels of an image, in memory'],
    'app/Support/JsonExportFile.php' => ['a part of an export file'],
    'app/Support/ResourceImages.php' => ['the downloaded image in the temporary folder, before it is an image of the instance'],
    'app/Support/Rooms/RecorderCheck.php' => ['the mark of the recorder', ['RecordingList::DISK']],
    'app/Support/Rooms/RecordingList.php' => ['the files of a recording, never at a place: the film that is made of them asks the door', ['self::DISK']],
    'app/Traits/FetchUrl.php' => ['a page or an image of another site, in memory, with a limit'],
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
    '/\b(app|resolve|make|get)\(\s*[\'"]files[\'"]/',
    // A file of a request that goes to a disk by itself. The recorder has a function with this name too
    '/(?<!\$this)(?<!\bRecorder::class\))->(store|storeAs|storePublicly|storePubliclyAs|move|moveTo)\(/',
    // The facade File
    '/\bFile::(put|copy|move|delete|append|prepend|replace|replaceInFile|link|relativeLink|chmod|makeDirectory|ensureDirectoryExists|moveDirectory|copyDirectory|deleteDirectory|deleteDirectories|cleanDirectory)\(/',
    // The functions and the classes of PHP that write, move or delete
    '/(?<![\w>:$])(?<!function )\\\\?(fopen|fwrite|fputs|fputcsv|file_put_contents|ftruncate|stream_copy_to_stream|copy|rename|unlink|mkdir|rmdir|touch|chmod|chown|symlink|link|tempnam|tmpfile|move_uploaded_file|imagewebp|imagepng|imagejpeg|imagegif|imageavif|exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec|gzopen|bzopen|error_log)\(/',
    '/\b(array_map|array_walk|call_user_func|call_user_func_array)\(\s*[\'"]\\\\?(copy|rename|unlink|mkdir|rmdir|touch|file_put_contents)[\'"]/',
    '/->(openFile|asXML)\(/',
    '/\b(ZipArchive|PharData|SplFileObject|SplTempFileObject)\b/',
    // Another program, and an answer of another site that goes to a file
    '/\b(Process::|PendingProcess\b)/',
    '/\bsink\(|[\'"]sink[\'"]\s*=>/',
];

/**
 * What a `use` line says: a class that has a disk or runs a program, and a facade under another name
 */
const ONE_DOOR_USES = [
    '/^use \\\\?Illuminate\\\\(Contracts\\\\Filesystem|Filesystem|Process|Contracts\\\\Process)\b/m',
    '/^use \\\\?Symfony\\\\Component\\\\(Process|Filesystem)\b/m',
    // The size and the time of a file, as the door gives them
    '/^use \\\\?League\\\\Flysystem\\\\(?!FileAttributes;)/m',
    '/^use [^;]*\bFacades\\\\(\{[^}]*\b)?(Storage|File|Process) as /m',
];

/**
 * The code without its comments, and without the `use` lines that only name a class
 */
function oneDoorClean(string $php): string
{
    $code = implode('', array_map(
        static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token->text,
        PhpToken::tokenize($php),
    ));

    return (string) preg_replace_callback('/^use [^;]+;/m', static fn (array $line): string => array_any(ONE_DOOR_USES, static fn (string $words): bool => preg_match($words, $line[0]) === 1) ? $line[0] : '', $code);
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
    return array_any([...ONE_DOOR_WORDS, ...ONE_DOOR_USES], static fn (string $words): bool => preg_match($words, $code) === 1);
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
        // A file of the list writes to its disk, to memory or to the temporary folder, and to no other folder of the server
        if (! str_starts_with($file, 'app/Support/Files/') && preg_match('/\b(storage_path|public_path|base_path|app_path)\(|[\'"](filesystem(?:\.disk|\.cloud)?)[\'"]/', $text, $other) === 1) {
            $problems[] = "{$file} names a folder or a disk of the server ({$other[array_key_last($other)]}): ask FilePlaces where this file goes.";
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
    'another program, with the facade' => ['Process::run(["cp", $file, $disk]);'],
    'the files of the application' => ['app("files")->put($file, "x");'],
    'a function of PHP by its name' => ['array_map("unlink", [$file]);'],
    'a packed file' => ['gzopen($file, "wb");'],
    'a file as an object' => ['$file->openFile("w");'],
    'an answer of another site' => ['Http::sink($file)->get($disk);'],
    'an answer of another site, as an option' => ['$client->get($disk, ["sink" => $file]);'],
]);

test('a new writer with a disk that somebody gave it reads the same sentence', function (string $use, string $line) {
    $code = oneDoorClean("<?php\nnamespace App\\Actions\\Films;\n{$use}\nfinal class StoreFilm { public function __construct(private readonly Files \$files) {} public function store(\$film): void { {$line} } }");

    expect(oneDoorProblems(['app/Actions/Films/StoreFilm.php' => $code]))->toHaveCount(1);
})->with([
    'the contract' => ['use Illuminate\Contracts\Filesystem\Factory as Files;', '$this->files->disk("public")->put("a.mp4", $film);'],
    'the contract of one disk' => ['use Illuminate\Contracts\Filesystem\Filesystem;', '$this->files->put("a.mp4", $film);'],
    'the contract of a service' => ['use Illuminate\Contracts\Filesystem\Cloud;', '$this->files->put("a.mp4", $film);'],
    'the class of the disks' => ['use Illuminate\Filesystem\FilesystemManager as Files;', '$this->files->disk("public")->put("a.mp4", $film);'],
    'the files of the framework' => ['use Illuminate\Filesystem\Filesystem as Files;', '$this->files->put("a.mp4", $film);'],
    'another program' => ['use Symfony\Component\Process\Process as Files;', '$this->files->mustRun();'],
    'another program of the framework' => ['use Illuminate\Process\Factory as Files;', '$this->files->run(["ffmpeg"]);'],
    'the library of the disks' => ['use League\Flysystem\FilesystemWriter as Files;', '$this->files->write("a.mp4", $film);'],
    'the facade under another name' => ['use Illuminate\Support\Facades\Storage as Disks;', 'Disks::disk("public")->put("a.mp4", $film);'],
    'the facade under another name, in a group' => ['use Illuminate\Support\Facades\{DB, Storage as Disks};', 'Disks::disk("public")->put("a.mp4", $film);'],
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
    'a folder of the server' => ['file_put_contents(storage_path("app/public/a"), "x");', 'names a folder or a disk of the server (storage_path)'],
    'the manager of the application' => ['app("filesystem")->disk("public")->put("a", "x");', 'names a folder or a disk of the server (filesystem)'],
    'a disk in a variable' => ['Storage::disk($disk)->put("a", "x");', 'Storage::disk($disk)'],
    'the disk without a name' => ['Storage::put("a", "x");', 'Storage::put('],
]);

test('the disk of the recordings is no place', function () {
    expect(RecordingList::DISK)->toBe('media-work')->and(FilePlaces::OF_TODAY)->not->toHaveKey(RecordingList::DISK);
});
