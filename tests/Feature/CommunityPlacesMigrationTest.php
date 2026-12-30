<?php

use App\ApiRoutes;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\Upload;
use App\Support\ResourceImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * The communities that exist get the places that their files have today (#1943, ADR 0100), and every file keeps its address and its
 * bytes.
 */

const COMMUNITY_PLACES = ['images_place', 'course_files_place', 'films_place'];

beforeEach(function () {
    array_map(Storage::fake(...), ['public', 'local', 'replays']);
    $this->c = communityWithMembers();
    $this->migration = require database_path('migrations/2027_01_11_100000_give_each_community_its_places.php');
});

/**
 * @return list<string>
 */
function placesOf(int $community): array
{
    return array_values((array) DB::table('communities')->where('id', $community)->first(COMMUNITY_PLACES));
}

/**
 * The address of a file of each kind, for a member who can read it
 *
 * @return array<string, string>
 */
function addressesOfEachKind(): array
{
    ['community' => $community, 'member' => $member, 'owner' => $owner] = test()->c;
    $image = StorageFiles::image($member, $community);
    $user = app(UpdatesAvatars::class)->update($member, ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    $article = StorageFiles::article(StorageFiles::space($community, KnowiiSpaceType::Resources), 1);
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());
    preg_match('~\]\((/files/.+?)\)~', (string) $article->capture()->first()?->markdown, $match);
    $material = StorageFiles::material($owner, StorageFiles::space($community, KnowiiSpaceType::Course));
    $event = StorageFiles::event($community);
    StorageFiles::film($event);

    return [
        'image' => $image->url(),
        'smaller image' => $image->sizeUrl(640),
        'picture' => (string) $user->avatar_url,
        'image of an article' => $match[1],
        'cover' => '/files/'.$article->resource->cover_image_path,
        'icon' => '/files/'.$article->resource->favicon_path,
        'file of a course' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MATERIAL, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_SPACE => $material->space->cuid, ApiRoutes::PARAM_MATERIAL => $material->cuid]).'/download',
        'film' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]),
    ];
}

/**
 * What a member gets at each address: the status, the headers of the file and its bytes
 *
 * @param  array<string, string>  $addresses
 * @return array<string, array{int, array<string, ?string>, string}>
 */
function answersAt(array $addresses): array
{
    return array_map(static function (string $address): array {
        $answer = test()->actingAs(test()->c['member'])->get($address);
        ob_start();
        $answer->baseResponse->sendContent();
        $bytes = (string) ob_get_clean();
        expect($bytes)->not->toBe('');

        return [
            $answer->getStatusCode(),
            array_combine($names = ['Content-Type', 'Content-Length', 'Content-Disposition', 'Cache-Control', 'ETag', 'Accept-Ranges', 'X-Content-Type-Options'], array_map($answer->headers->get(...), $names)),
            hash('sha256', $bytes),
        ];
    }, $addresses);
}

test('a community that exists loses no file and no address', function () {
    $addresses = addressesOfEachKind();
    $this->migration->down();
    $rows = static fn (): array => array_map(static fn (string $table): string => json_encode(DB::table($table)->orderBy('id')->get(), JSON_THROW_ON_ERROR), ['uploads', 'users', 'community_resources', 'resources', 'course_materials', 'replays']);
    [$files, $before] = [StorageFiles::paths(), $rows()];

    $this->migration->up();

    expect($rows())->toBe($before)->and(StorageFiles::paths())->toBe($files);
    $answers = answersAt($addresses);
    expect(array_unique(array_column($answers, 0)))->toBe([200])->and(count(array_unique(array_column($answers, 2))))->toBeGreaterThan(4);

    // The addresses and the bytes are the ones of the files that were there before
    $this->migration->down();
    $this->migration->up();
    expect(answersAt($addresses))->toBe($answers);

    // Each image also has its address of before
    foreach ($addresses as $kind => $address) {
        if (str_starts_with($address, '/files/')) {
            $before = $this->get('/storage/'.substr($address, 7))->assertStatus(301)->headers->get('Location');
            expect(answersAt([$kind => (string) $before])[$kind])->toBe($answers[$kind]);
        }
    }
});

test('the communities that exist get the places of today, and nothing else of them changes', function () {
    $other = Community::factory()->create();
    $this->migration->down();
    $before = DB::table('communities')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    expect(Schema::hasColumns('communities', COMMUNITY_PLACES))->toBeFalse();

    $this->migration->up();

    foreach ([$this->c['community']->id, $other->id] as $id) {
        expect(placesOf($id))->toBe(['public', 'local', 'replays']);
    }
    $after = DB::table('communities')->orderBy('id')->get()->map(static fn (object $row): array => array_diff_key((array) $row, array_flip(COMMUNITY_PLACES)))->all();
    expect($after)->toBe($before);
});

test('the version of before can write a community, because an update that fails goes back to it', function () {
    $row = array_diff_key((array) DB::table('communities')->where('id', $this->c['community']->id)->first(), array_flip(['id', ...COMMUNITY_PLACES]));

    $id = DB::table('communities')->insertGetId([...$row, 'cuid' => 'oneofbefore', 'slug' => 'one-of-before', 'name' => 'One of before']);

    expect(placesOf($id))->toBe(['public', 'local', 'replays']);
});

test('a place is never empty, and no answer of the API shows one', function () {
    foreach (COMMUNITY_PLACES as $column) {
        $nullable = DB::table('information_schema.columns')->where(['table_name' => 'communities', 'column_name' => $column])->whereRaw('table_schema = current_schema()')->value('is_nullable');
        expect($nullable)->toBe('NO')->and((new Community)->isFillable($column))->toBeFalse();
    }
    expect(array_intersect(COMMUNITY_PLACES, array_keys($this->c['community']->refresh()->toArray())))->toBe([]);

    $answer = $this->actingAs($this->c['owner'])->getJson('api/v1/communities/'.$this->c['community']->cuid)->assertOk()->getContent();
    expect($answer)->not->toContain('_place"');
});

test('an address of an upload stays also when its community has another place now', function () {
    $image = StorageFiles::image($this->c['member'], $this->c['community']);
    DB::table('communities')->update(['images_place' => 'elsewhere']);

    $this->get(Upload::query()->sole()->url())->assertOk();
    expect($image->fresh()->disk)->toBe('public');
});
