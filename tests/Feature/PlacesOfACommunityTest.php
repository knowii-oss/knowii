<?php

use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\StorageUnavailableException;
use App\Exceptions\TechnicalException;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\ResourceCapture;
use App\Models\Space;
use App\Models\User;
use App\Support\ArticleImages;
use App\Support\Files\FilePlaces;
use App\Support\ResourceImages;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * The row of a community says where its new files go (#1943, ADR 0100). Two communities have places of their own here. Each file is made
 * by the code that a member or a manager uses, and it is at its place and nowhere else.
 */

const TWO_PLACES = [
    'garden' => ['images_place' => 'gardenimages', 'course_files_place' => 'gardenfiles', 'films_place' => 'gardenfiles'],
    'meadow' => ['images_place' => 'meadowimages', 'course_files_place' => 'local', 'films_place' => 'meadowfilms'],
];

beforeEach(function () {
    foreach (['gardenimages' => ['images'], 'gardenfiles' => ['course_files', 'films'], 'meadowimages' => ['images'], 'meadowfilms' => ['films']] as $place => $kinds) {
        config()->set("filesystems.places.{$place}", $kinds);
    }
    foreach (array_keys(config('filesystems.places')) as $place) {
        config()->set("filesystems.disks.{$place}", ['driver' => 'local', 'root' => Storage::fake($place)->path('')]);
    }
    $this->garden = communityWithMembers();
    $this->meadow = communityWithMembers();
    foreach (TWO_PLACES as $name => $places) {
        DB::table('communities')->where('id', $this->{$name}['community']->id)->update($places);
    }
});

/**
 * One file of each kind for a community: how it is made, its kind, and the kind of the storage that counts it. Gives its paths
 *
 * @return array<string, array{KnowiiFileKind, ?KnowiiStorageKind, Closure(array{community: Community, owner: User, member: User}): list<string>}>
 */
function makersOfEachKind(): array
{
    $article = static fn (array $c) => StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources), 1);

    return [
        'an image with its smaller versions' => [KnowiiFileKind::Images, KnowiiStorageKind::Images, static function (array $c): array {
            $image = StorageFiles::image($c['member'], $c['community']);
            expect($image->disk)->toBe(DB::table('communities')->where('id', $c['community']->id)->value('images_place'));

            return [$image->path, $image->sizePath(640), $image->sizePath(1280)];
        }],
        'an image of an article' => [KnowiiFileKind::Images, KnowiiStorageKind::ArticleImages, static function (array $c) use ($article): array {
            $made = $article($c)->fresh();
            preg_match('~\]\(/files/(.+?)\)~', (string) $made?->capture->markdown, $match);
            expect($made?->captured_images_disk)->toBe(DB::table('communities')->where('id', $c['community']->id)->value('images_place'));

            return [$match[1]];
        }],
        'a file of a course' => [KnowiiFileKind::CourseFiles, KnowiiStorageKind::CourseFiles, static function (array $c): array {
            $material = StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course));
            expect($material->disk)->toBe(DB::table('communities')->where('id', $c['community']->id)->value('course_files_place'));

            return [(string) $material->path];
        }],
        // Nobody writes a film yet: the maker of the films and the upload of a film ask the door (#1939, #1944). A recording counts as a
        // replay, and its files are never at a place
        'a film' => [KnowiiFileKind::Films, KnowiiStorageKind::Replays, static function (array $c): array {
            $new = FilePlaces::forNew($c['community'], KnowiiFileKind::Films, "films/{$c['community']->cuid}/film1.mp4");
            expect($new->write('a film'))->toBeTrue();

            return [$new->path];
        }],
        'the picture of an account' => [KnowiiFileKind::Pictures, null, static fn (array $c): array => [
            (string) app(UpdatesAvatars::class)->update($c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)])->avatar_path,
        ]],
        'the cover and the icon of a web page' => [KnowiiFileKind::Pictures, null, static function (array $c) use ($article): array {
            $page = StorageFiles::elsewhere('gardenimages', static fn () => $article($c))->resource;
            array_map(static fn (string $place) => Storage::disk($place)->deleteDirectory('community-resources'), ['public', 'gardenimages', 'meadowimages']);
            ResourceImages::store($page, StorageFiles::png(), StorageFiles::png());

            return [(string) $page->cover_image_path, (string) $page->favicon_path];
        }],
    ];
}

/**
 * @return array<string, list<string>> The files of each place that has one
 */
function filesByPlace(): array
{
    $files = [];
    foreach (array_keys(config('filesystems.places')) as $place) {
        $files[$place] = Storage::disk($place)->allFiles();
    }

    return array_filter($files);
}

test('a new file is at the place of its community and nowhere else', function (string $kind, string $name) {
    [$fileKind, , $make] = makersOfEachKind()[$kind];

    $paths = $make($this->{$name});

    sort($paths);
    $column = $fileKind->column();
    expect(filesByPlace())->toBe([$column === null ? 'public' : TWO_PLACES[$name][$column] => $paths]);
})->with(array_keys(makersOfEachKind()))->with(array_keys(TWO_PLACES));

test('each kind of file, and each kind of the storage, has a line above', function () {
    $makers = makersOfEachKind();

    expect(array_values(array_unique(array_map(static fn (array $maker): string => $maker[0]->value, $makers))))->toEqualCanonicalizing(array_column(KnowiiFileKind::cases(), 'value'))
        ->and(array_values(array_filter(array_map(static fn (array $maker): ?string => $maker[1]?->value, $makers))))->toEqualCanonicalizing(array_column(KnowiiStorageKind::cases(), 'value'));
});

test('a writer asks the row of now, and not the community that it read before', function () {
    $read = $this->garden['community'];
    expect($read->fresh()->images_place)->toBe('gardenimages');
    DB::table('communities')->where('id', $read->id)->update(['images_place' => 'meadowimages']);

    expect(StorageFiles::image($this->garden['member'], $read)->disk)->toBe('meadowimages')
        ->and(array_keys(filesByPlace()))->toBe(['meadowimages']);
});

test('a place takes only the kinds that it holds', function (string $place, KnowiiFileKind $kind) {
    $community = $this->garden['community'];
    $path = match ($kind) {
        KnowiiFileKind::CourseFiles => "course-materials/{$community->cuid}/material1/a.pdf",
        KnowiiFileKind::Films => "films/{$community->cuid}/film1.mp4",
        default => "uploads/{$community->cuid}/2026/12/image1.webp",
    };
    DB::table('communities')->where('id', $community->id)->update([(string) $kind->column() => $place]);
    $holds = config('filesystems.places')[$place] ?? null;

    $ask = static fn () => FilePlaces::forNew($community, $kind, $path);

    match (true) {
        // No place at all: an operator can have taken it out of the settings
        $holds === null => expect($ask)->toThrow(StorageUnavailableException::class),
        in_array($kind->value, $holds, true) => expect($ask())->place->toBe($place)->path->toBe($path),
        default => expect($ask)->toThrow(InvalidArgumentException::class, "The place \"{$place}\" does not hold files of the kind {$kind->value}"),
    };
})->with(['public', 'local', 'replays', 'gardenfiles', 'gardenimages', 'media-work', 's3', 'nowhere', ''])
    ->with([[KnowiiFileKind::Images], [KnowiiFileKind::CourseFiles], [KnowiiFileKind::Films]]);

test('a wrong list of places never puts files that ask for a right beside images', function (string $place, array $kinds, KnowiiFileKind $kind) {
    config()->set("filesystems.places.{$place}", $kinds);
    $community = $this->garden['community'];
    DB::table('communities')->update(['course_files_place' => $place, 'images_place' => $place]);
    $path = $kind === KnowiiFileKind::Images ? "uploads/{$community->cuid}/2026/12/a.webp" : "course-materials/{$community->cuid}/material1/a.pdf";

    expect(fn () => FilePlaces::forNew($community, $kind, $path))->toThrow(InvalidArgumentException::class, 'does not hold files of the kind');
})->with([
    'a file of a course, both groups' => ['gardenfiles', ['images', 'course_files'], KnowiiFileKind::CourseFiles],
    'an image, both groups' => ['gardenfiles', ['images', 'course_files'], KnowiiFileKind::Images],
    'a file of a course, the public place' => ['public', ['course_files'], KnowiiFileKind::CourseFiles],
]);

test('a file of a course is never at the place of the images', function () {
    $course = StorageFiles::space($this->garden['community'], KnowiiSpaceType::Course);
    DB::table('communities')->update(['course_files_place' => 'public']);

    expect(fn () => StorageFiles::material($this->garden['owner'], $course))->toThrow(InvalidArgumentException::class)
        ->and(filesByPlace())->toBe([])
        ->and(DB::table('course_materials')->count())->toBe(0);
});

test('a new file has a path of its kind, in the folder of its community', function (KnowiiFileKind $kind, string $path) {
    $path = strtr($path, ['{own}' => $this->garden['community']->cuid, '{other}' => $this->meadow['community']->cuid]);

    expect(fn () => FilePlaces::forNew($this->garden['community'], $kind, $path))->toThrow(InvalidArgumentException::class, 'cannot have the path');
})->with([
    'the folder of another community' => [KnowiiFileKind::CourseFiles, 'course-materials/{other}/material1/a.pdf'],
    'up, and into another community' => [KnowiiFileKind::CourseFiles, 'course-materials/{own}/../{other}/material1/a.pdf'],
    'up, and out of the place' => [KnowiiFileKind::Films, 'films/{own}/../../../a.mp4'],
    'a path of another kind' => [KnowiiFileKind::Films, 'course-materials/{own}/material1/a.mp4'],
    'the root of the server' => [KnowiiFileKind::Images, '/uploads/{own}/2026/12/a.webp'],
]);

test('a picture asks no community, and a kind of a community has no other way', function () {
    expect(fn () => FilePlaces::forNew($this->garden['community'], KnowiiFileKind::Pictures, 'avatars/a/b.webp'))->toThrow(InvalidArgumentException::class, 'ask forNewPicture')
        ->and(fn () => FilePlaces::forNewPicture("uploads/{$this->garden['community']->cuid}/2026/12/a.webp"))->toThrow(InvalidArgumentException::class, 'cannot have the path')
        ->and(FilePlaces::forNewPicture('avatars/a/b.webp')->place)->toBe('public');
});

test('a community that is gone has no place', function () {
    $community = $this->garden['community'];
    DB::table('communities')->where('id', $community->id)->delete();

    expect(fn () => FilePlaces::forNew($community, KnowiiFileKind::Images, "uploads/{$community->cuid}/2026/12/a.webp"))->toThrow(ModelNotFoundException::class);
});

test('a smaller version is beside its image, at the place of the image', function () {
    $image = StorageFiles::image($this->garden['member'], $this->garden['community']);
    // The new images go to another place now
    DB::table('communities')->update(['images_place' => 'public']);

    expect(FilePlaces::beside($image->disk, $image->path)->also($image->sizePath(640)))->place->toBe('gardenimages')->path->toBe($image->sizePath(640))
        ->and(fn () => FilePlaces::beside($image->disk, $image->path)->also('uploads/a/2026/12/other-640.webp'))->toThrow(InvalidArgumentException::class, 'is not beside')
        ->and(fn () => FilePlaces::beside('gardenfiles', $image->path))->toThrow(InvalidArgumentException::class, 'does not hold');
});

/*
 * A place that refuses
 */

test('a full disk keeps no part of a file, and no row', function (Closure $make, string $table) {
    // A real "no space left": the file is a link to a device that is always full
    foreach (['gardenimages', 'gardenfiles', 'public'] as $name) {
        $real = Storage::disk($name);
        Storage::set($name, new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
        {
            public function put($path, $contents, $options = [])
            {
                @mkdir(dirname($this->path($path)), recursive: true);
                symlink('/dev/full', $this->path($path));

                return parent::put($path, $contents, $options);
            }
        });
    }
    $before = DB::table($table)->count();

    rescue(fn () => $make($this->garden), report: false);

    foreach (['gardenimages', 'gardenfiles', 'public'] as $name) {
        expect(glob(Storage::disk($name)->path('').'{*/*,*/*/*,*/*/*/*,*/*/*/*/*}.{webp,pdf,png}', GLOB_BRACE))->toBe([]);
    }
    expect(DB::table($table)->count())->toBe($before);
})->with([
    'an image' => [fn (array $c) => StorageFiles::image($c['member'], $c['community']), 'uploads'],
    'a file of a course' => [fn (array $c) => StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course)), 'course_materials'],
    'an image of an article' => [fn (array $c) => StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources), 1), 'uploads'],
    'a picture' => [fn (array $c) => app(UpdatesAvatars::class)->update($c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]), 'uploads'],
    'a cover and an icon' => [fn (array $c) => ResourceImages::store(StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources), 1)->resource, StorageFiles::png(), StorageFiles::png()), 'uploads'],
]);

test('a file that is shorter than its content is refused', function () {
    $real = Storage::disk('gardenfiles');
    Storage::set('gardenfiles', new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
    {
        public function put($path, $contents, $options = [])
        {
            return parent::put($path, 'short', $options);
        }
    });
    $community = $this->garden['community'];
    $new = FilePlaces::forNew($community, KnowiiFileKind::Films, "films/{$community->cuid}/film1.mp4");

    expect($new->write('a longer film'))->toBeFalse()->and(filesByPlace())->toBe([]);
});

/**
 * A disk that takes a part of each file, and then answers as this test wants
 */
function diskThatTakesAPart(string $name, Closure $answer): void
{
    $real = Storage::disk($name);
    Storage::set($name, new class($real->getDriver(), $real->getAdapter(), $real->getConfig(), $answer) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, array $config, private readonly Closure $answer)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function put($path, $contents, $options = [])
        {
            parent::put($path, 'short', $options);

            return ($this->answer)();
        }
    });
}

test('a file of a course that is not whole at its place is refused, and its folder goes too', function () {
    diskThatTakesAPart('gardenfiles', static fn (): bool => true);
    $course = StorageFiles::space($this->garden['community'], KnowiiSpaceType::Course);

    expect(fn () => StorageFiles::material($this->garden['owner'], $course))->toThrow(TechnicalException::class, 'We could not store the file')
        ->and(filesByPlace())->toBe([])
        ->and(Storage::disk('gardenfiles')->directories('course-materials/'.$this->garden['community']->cuid))->toBe([])
        ->and(DB::table('course_materials')->count())->toBe(0);
});

test('a place that stops with an error keeps no part of the file', function () {
    diskThatTakesAPart('public', static fn () => throw new RuntimeException('The disk went away'));

    expect(fn () => FilePlaces::forNewPicture('avatars/a/b.webp')->write('a picture'))->toThrow(RuntimeException::class, 'The disk went away')
        ->and(filesByPlace())->toBe([]);
});

test('a folder that cannot be made is an error, and nothing stays', function () {
    $course = StorageFiles::space($this->garden['community'], KnowiiSpaceType::Course);
    $blocker = 'course-materials/'.$this->garden['community']->cuid;
    Storage::disk('gardenfiles')->put($blocker, 'a file where the folder should be');

    expect(fn () => StorageFiles::material($this->garden['owner'], $course))->toThrow(Throwable::class)
        ->and(filesByPlace())->toBe(['gardenfiles' => [$blocker]])
        ->and(DB::table('course_materials')->count())->toBe(0);
});

test('a file whose row is refused goes from the place of its community, with its folder', function (string $table, Closure $make) {
    $course = StorageFiles::space($this->garden['community'], KnowiiSpaceType::Course);
    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT test_no_row CHECK (false) NOT VALID");

    expect(fn () => DB::transaction(fn () => $make($this->garden, $course)))->toThrow(QueryException::class, 'test_no_row')
        ->and(filesByPlace())->toBe([])
        ->and(Storage::disk('gardenfiles')->allDirectories('course-materials/'.$this->garden['community']->cuid))->toBe([]);
})->with([
    'an image with its smaller versions' => ['uploads', fn (array $c) => StorageFiles::image($c['member'], $c['community'])],
    'a file of a course' => ['course_materials', fn (array $c, Space $course) => StorageFiles::material($c['owner'], $course)],
    'a picture' => ['users', fn (array $c) => app(UpdatesAvatars::class)->update($c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)])],
]);

test('all images of one capture go to one place, also when the community gets another one in between', function () {
    $article = CommunityResource::factory()->create(['space_id' => StorageFiles::space($this->garden['community'], KnowiiSpaceType::Resources)->id]);
    $images = 0;
    $text = '';

    ArticleImages::during($article, static function () use ($article, &$images, &$text): void {
        $text = ArticleImages::store($article, "![One](https://cdn.example.com/1.png)\n\n![Two](https://cdn.example.com/2.png)", static function () use (&$images): string {
            if (++$images === 2) {
                DB::table('communities')->update(['images_place' => 'meadowimages']);
            }

            return StorageFiles::png();
        });
        ResourceCapture::factory()->create(['community_resource_id' => $article->id, 'markdown' => $text]);
    });

    preg_match_all('~\]\((/files/.+?)\)~', $text, $addresses);
    expect($addresses[1])->toHaveCount(2)->and(array_map('count', filesByPlace()))->toBe(['gardenimages' => 2])
        ->and($article->fresh()?->captured_images_disk)->toBe('gardenimages');
    foreach ($addresses[1] as $address) {
        $this->get($address)->assertOk();
    }
});

test('the row of an article names the place of its community before the capture ends', function () {
    $article = CommunityResource::factory()->create(['space_id' => StorageFiles::space($this->garden['community'], KnowiiSpaceType::Resources)->id]);

    // A worker that is killed here leaves no text
    ArticleImages::store($article, '![One](https://cdn.example.com/1.png)', static fn (): string => StorageFiles::png());

    expect($article->fresh()?->captured_images_disk)->toBe('gardenimages')->and($article->fresh()?->captured_images_bytes)->toBe(StorageFiles::bytesOnDisk(['gardenimages']));
});

test('an image of an article that its place refuses is a text, and takes no room', function () {
    diskThatTakesAPart('gardenimages', static fn (): bool => false);
    $article = CommunityResource::factory()->create(['space_id' => StorageFiles::space($this->garden['community'], KnowiiSpaceType::Resources)->id]);

    expect(ArticleImages::store($article, '![One](https://cdn.example.com/1.png)', static fn (): string => StorageFiles::png()))->toBe('One')
        ->and($article->fresh()?->captured_images_bytes)->toBe(0)->and(filesByPlace())->toBe([]);
});

test('the comparison of the night looks at each place, also at one that no row names', function () {
    Storage::disk('gardenimages')->put('uploads/gone/2026/01/a.webp', 'x');
    Storage::disk('gardenimages')->put('community-resources/gone/images/a.webp', 'x');
    Storage::disk('gardenfiles')->put('course-materials/gone/material/a.pdf', 'x');
    Storage::disk('meadowfilms')->put('films/gone/a.mp4', 'x');
    $this->travel(2)->days();

    expect(app(ComparesStorage::class)->compare())->toBe(['missing_files' => 0, 'files_without_row' => 4, 'other_sizes' => 0]);
});

test('a private file has the mode of a private file, and an image the one of an open file', function () {
    Storage::fake('public', ['visibility' => 'public']);
    foreach (['an image with its smaller versions', 'an image of an article', 'a file of a course', 'a film', 'the picture of an account'] as $kind) {
        makersOfEachKind()[$kind][2]($this->garden);
    }
    $modes = static fn (string $place): array => array_values(array_unique(array_map(static fn (string $path): string => decoct((int) fileperms(Storage::disk($place)->path($path)) & 0777).' in '.decoct((int) fileperms(dirname(Storage::disk($place)->path($path))) & 0777), Storage::disk($place)->allFiles())));

    // The public place is open for the web server, with its folders
    expect($modes('gardenfiles'))->toBe(['600 in 700'])->and($modes('gardenimages'))->toBe(['644 in 700'])->and($modes('public'))->toBe(['644 in 755']);
});

test('the comparison of the night knows the files of each place', function () {
    foreach (['garden', 'meadow'] as $name) {
        StorageFiles::image($this->{$name}['member'], $this->{$name}['community']);
        StorageFiles::material($this->{$name}['owner'], StorageFiles::space($this->{$name}['community'], KnowiiSpaceType::Course));
        StorageFiles::article(StorageFiles::space($this->{$name}['community'], KnowiiSpaceType::Resources), 1);
    }
    $this->travel(2)->days();
    Log::spy();

    expect(array_values(app(ComparesStorage::class)->compare()))->toBe([0, 0, 0]);
});
