<?php

use App\Support\Files\FilePlaces;
use App\Support\Films\FilmWork;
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
    'app/Support/Files/PlaceFolder.php' => ['the folder of a place, the first byte of a file, to know whether its disk still gives it, and the files of a folder that goes', ['"filesystems.disks', 'base_path', 'storage_path(', 'public_path(']],
    'app/Support/Files/PlaceMark.php' => ['the mark of an added place, which is no file of a member'],
    'app/Actions/Files/CheckPlace.php' => ['the owner of the folder of the instance, before the check of an added place', ['storage_path(']],
    'app/Support/Files/PlaceTrial.php' => ['the files of the check of an added place, which go at its end'],

    // A file that is at its place, for a reader whose right was asked
    'app/Http/Controllers/StoredFileController.php' => ['an image, with the path that the door gave'],
    'app/Support/Files/StoredFiles.php' => ['the path of an image, for its controller', ['readablePath(']],
    'app/Support/Films/FilmPart.php' => ['a part of a film, with the path that the door gave'],
    'app/Support/Films/FilmResponse.php' => ['the path of a film, for the web server or for a part', ['pathOnThisServer(', 'readablePath(']],
    'app/Support/Films/MediaDisk.php' => ['the free space at the place of the films, and where they are made', ['pathOnThisServer(', '$disk']],

    // No files of a member
    'app/Support/BackupsCheck.php' => ['what the script of the backups wrote about its last run', ["'local'"]],
    'app/Actions/Communities/ExportCommunity.php' => ['the archive of an export, in its ExportFolder. A film goes into it from its place', ['readablePath(']],
    'app/Actions/Retention/PruneExpiredData.php' => ['the export files whose time is over', ['ExportFolder::DISK']],
    'app/Actions/Users/ExportUser.php' => ['the archive of an export, in its ExportFolder'],
    'app/Support/ArticleImages.php' => ['the downloaded image in the temporary folder, before it is an image of the instance'],
    'app/Support/AudienceImports/AudienceFile.php' => ['the lines of a list, in memory'],
    'app/Support/ExportFolder.php' => ['the files of an export while it works, and its archive after it', ['self::DISK']],
    'app/Support/ExportRoom.php' => ['the free space where an export works', ['ExportFolder::DISK']],
    'app/Support/Films/FilmMakerCheck.php' => ['the marks of the recorder and of the film maker', ['$disk']],
    'app/Support/Films/FilmWork.php' => ['the folder where the film maker works, and whether this server has it, never a place: the film that is done asks the door', ['self::DISK', "'filesystems.disks"]],
    'app/Support/ImageProcessor.php' => ['the pixels of an image, in memory'],
    'app/Support/JsonExportFile.php' => ['a part of an export file'],
    'app/Support/Removals/RemovalList.php' => ['the list of what people deleted or took out', ['self::DISK']],
    'app/Support/ResourceImages.php' => ['the downloaded image in the temporary folder, before it is an image of the instance'],
    'app/Support/ServerUser.php' => ['the owner of the folder of the instance', ["'local'"]],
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
 * What gives the path of a folder or of a file of the server
 */
const ONE_DOOR_PATHS = '/\b((?:storage_path|public_path|storagePath|publicPath|pathOnThisServer|readablePath)\()|([\'"]filesystems\.disks\b)|(DOCUMENT_ROOT)/';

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
    '/\bsink\(|[\'"]sink[\'"]\s*=>|\bCURLOPT_FILE\b/',
    // The path of a folder or of a file of the server: who has it can read and write there
    ONE_DOOR_PATHS,
    // An answer that sends a file of the server
    '/\b(BinaryFileResponse|readfile)\b|[\'"]X-Accel-Redirect[\'"]|\bresponse\(\)->(file|download)\(/',
    // An image or a document that writes itself
    '/\b(Imagick|XMLWriter|DOMDocument)\b.*->(writeImages?|openUri|save|saveHTMLFile)\(|\bimage(bmp|gd|gd2|wbmp|xbm)\(/s',
    '/\(\)\[\s*[\'"]files[\'"]\s*\]/',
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
        $isDoor = in_array($file, ['app/Support/Files/FilePlaces.php', 'app/Support/Files/NewFile.php', 'app/Support/Files/PlacedFile.php'], true);
        foreach ($isDoor ? [] : [ONE_DOOR_PATHS, '/\b(base_path|app_path|basePath)\(|[\'"](filesystem(?:\.disk|\.cloud)?)[\'"]/'] as $words) {
            preg_match_all($words, $text, $names, PREG_SET_ORDER);
            foreach (array_unique(array_map(static fn (array $name): string => $name[array_key_last($name)], $names)) as $name) {
                if (! in_array($name, ONE_DOOR_FILES[$file][1] ?? [], true)) {
                    $problems[] = "{$file} names a folder or a disk of the server ({$name}): ask FilePlaces where this file goes.";
                }
            }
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
    'a reader that sends a file of the server' => ['return response()->download(storage_path("app/course-materials/a.pdf"));'],
    'a reader that sends a path of the door' => ['return new BinaryFileResponse($file);'],
    'a reader that prints a file' => ['readfile($file);'],
    'a file for the web server' => ['return response("", 200, ["X-Accel-Redirect" => $file]);'],
    'the path of a place' => ['$image->save(FilePlaces::pathOnThisServer("public", $file));'],
    'the folder of a disk in the configuration' => ['$image->save(config("filesystems.disks.public.root")."/a.webp");'],
    'the files of the application, as a list' => ['app()["files"]->put($file, "x");'],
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
    'a folder of the server' => ['file_put_contents(storage_path("app/public/a"), "x");', 'names a folder or a disk of the server (storage_path()'],
    'the path of a place' => ['rename($disk, FilePlaces::pathOnThisServer("replays", "films/a/b.mp4"));', 'names a folder or a disk of the server (pathOnThisServer()'],
    'the path of a file that is there' => ['rename($disk, FilePlaces::readablePath("replays", "films/a/b.mp4"));', 'names a folder or a disk of the server (readablePath()'],
    'the folder of a disk in the configuration' => ['rename($disk, config("filesystems.disks.public.root")."/a");', 'names a folder or a disk of the server ("filesystems.disks'],
    'a folder of the application' => ['copy($disk, app()->storagePath("app/public/a"));', 'names a folder or a disk of the server (storagePath()'],
    'the manager of the application' => ['app("filesystem")->disk("public")->put("a", "x");', 'names a folder or a disk of the server (filesystem)'],
    'a disk in a variable' => ['Storage::disk($disk)->put("a", "x");', 'Storage::disk($disk)'],
    'the disk without a name' => ['Storage::put("a", "x");', 'Storage::put('],
]);

test('only the lines of a delete take the file of a row', function () {
    $callers = array_keys(array_filter(oneDoorCode(), static fn (string $code): bool => preg_match('/\bFilePlaces::take\(/', $code) === 1));

    expect($callers)->toBe(['app/Support/Files/LooseFiles.php'],
        'A delete never takes the file of a row by itself: call LooseFiles::going([$place => [$path]]) in the transaction of the delete, after the row. The file goes once it commits, also when its disk is away.');
});

/**
 * The writers whose row is written by another class, which then calls `named`
 */
const ONE_DOOR_ROWS = ['app/Support/ArticleImages.php' => 'app/Actions/Resources/CaptureResourcePage.php'];

/**
 * The sentences for the developer, one for each writer that does not say how its new file ends
 *
 * @param  array<string, string>  $code
 * @return list<string>
 */
function oneDoorOpenEnds(array $code): array
{
    $problems = [];
    foreach ($code as $file => $text) {
        if ($file === 'app/Support/Files/FilePlaces.php' || preg_match('/::(forNew|forNewPicture|beside)\(/', $text) !== 1) {
            continue;
        }
        foreach (['named' => $code[ONE_DOOR_ROWS[$file] ?? $file] ?? '', 'giveUp' => $text] as $function => $where) {
            if (preg_match('/->'.$function.'\(\)/', $where) !== 1) {
                $problems[] = "{$file} adds a file of a member and never calls {$function}(): call \$new->named() in the transaction that writes its row, after the last write, and \$new->giveUp() when no row comes. Without them the file goes an hour later, or stays without a row.";
            }
        }
    }

    return $problems;
}

test('each writer says how its new file ends', function () {
    $code = oneDoorCode();
    $writers = array_keys(array_filter($code, static fn (string $text): bool => preg_match('/::(forNew|forNewPicture|beside)\(/', $text) === 1));

    expect(oneDoorOpenEnds($code))->toBe([])->and($writers)->toBe([
        'app/Actions/CourseMaterials/CreateCourseMaterial.php', 'app/Actions/Films/FinishFilms.php', 'app/Actions/Uploads/BuildUploadSizes.php', 'app/Actions/Uploads/UploadImage.php', 'app/Actions/Users/UpdateAvatar.php',
        'app/Support/ArticleImages.php', 'app/Support/ResourceImages.php',
    ], 'A new writer of files: add it here, and add it to the writers of NewFilesTest, which stops each one by force at each step.');
});

test('a new writer without an end reads one sentence that says what to do', function (string $lines, string $function) {
    $problems = oneDoorOpenEnds(['app/Actions/Films/StoreFilm.php' => "<?php\nfinal class StoreFilm { public function store(\$community, \$file): void { {$lines} } }"]);

    expect($problems)->toBe(["app/Actions/Films/StoreFilm.php adds a file of a member and never calls {$function}(): call \$new->named() in the transaction that writes its row, after the last write, and \$new->giveUp() when no row comes. Without them the file goes an hour later, or stays without a row."]);
})->with([
    'the row does not end the line' => ['$new = FilePlaces::forNew($community, $kind, $path); try { $new->write($file); } catch (Throwable $e) { $new->giveUp(); }', 'named'],
    'an error leaves the file' => ['$new = FilePlaces::forNew($community, $kind, $path); $new->write($file); DB::transaction(fn () => $new->named());', 'giveUp'],
]);

test('only the door makes a new file and its lines', function () {
    $makers = array_keys(array_filter(oneDoorCode(), static fn (string $code): bool => preg_match('/\bnew (NewFile|NewLines)\(/', $code) === 1));

    expect($makers)->toBe(['app/Support/Files/FilePlaces.php'], 'Ask FilePlaces::forNew($community, $kind, $path): it says where the file goes, and gives it a line.');
});

test('the disks of the recordings and of the work on a film are no places', function () {
    expect(FilePlaces::OF_TODAY)->not->toHaveKey(RecordingList::DISK)->not->toHaveKey(FilmWork::DISK)->and([RecordingList::DISK, FilmWork::DISK])->toBe(['media-work', 'media-films']);
});
