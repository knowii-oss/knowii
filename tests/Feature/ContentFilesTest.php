<?php

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Uploads\UploadsImages;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Replay;
use App\Models\Resource;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\StorageUse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class]);
    Storage::fake('public');
    $this->c = communityWithMembers();
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create(['type' => KnowiiSpaceType::Resources]);
});

function resourceWithImages(Space $space): Resource
{
    $item = CommunityResource::factory()->create(['space_id' => $space->id]);
    $resource = $item->resource;
    Storage::disk('public')->put("resources/{$resource->cuid}/cover.webp", 'image');

    return $resource;
}

function shareIn(Resource $resource, Community $community): void
{
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => KnowiiSpaceType::Resources]);
    CommunityResource::factory()->create(['space_id' => $space->id, 'resource_id' => $resource->id]);
}

test('deleting a community deletes the files of its uploads and of the resources only it shares (#1265)', function () {
    $upload = app(UploadsImages::class)->upload($this->c['member'], $this->c['community'], ['file' => UploadedFile::fake()->image('a.jpg', 20, 20), 'alt' => 'A']);
    $own = resourceWithImages($this->space);
    $shared = resourceWithImages($this->space);
    shareIn($shared, Community::factory()->create());

    app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community']);

    Storage::disk('public')->assertMissing($upload->path);
    Storage::disk('public')->assertMissing("resources/{$own->cuid}/cover.webp");
    expect(Resource::query()->whereKey($own->id)->exists())->toBeFalse();
    Storage::disk('public')->assertExists("resources/{$shared->cuid}/cover.webp");
    expect(Resource::query()->whereKey($shared->id)->exists())->toBeTrue();
});

test('deleting a resources space deletes the images of the resources no community uses any more (#1265)', function () {
    $own = resourceWithImages($this->space);
    $shared = resourceWithImages($this->space);
    shareIn($shared, Community::factory()->create());

    app(DeletesSpaces::class)->delete($this->c['owner'], $this->space);

    Storage::disk('public')->assertMissing("resources/{$own->cuid}/cover.webp");
    Storage::disk('public')->assertExists("resources/{$shared->cuid}/cover.webp");
    expect(Resource::query()->whereKey($own->id)->exists())->toBeFalse()
        ->and(Resource::query()->whereKey($shared->id)->exists())->toBeTrue();
});

test('deleting an account deletes the files of the communities it owns (#1265)', function () {
    $user = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $user->id]);
    $upload = app(UploadsImages::class)->upload($user, $community, ['file' => UploadedFile::fake()->image('a.jpg', 20, 20), 'alt' => 'A']);

    $this->actingAs($user)->delete('/user', ['password' => 'password']);

    expect(Community::query()->whereKey($community->id)->exists())->toBeFalse();
    Storage::disk('public')->assertMissing($upload->path);
});

/**
 * Two films of one community, in two spaces: the first one goes in a test, the second one stays
 *
 * @return array{Replay, Replay}
 */
function twoFilms(Community $community): array
{
    Storage::fake('replays');
    $films = [StorageFiles::film(StorageFiles::event($community)), StorageFiles::film(StorageFiles::event($community))];
    expect(Storage::disk('replays')->allFiles())->toHaveCount(2);

    return $films;
}

test('a film goes with its replay, its event and its space, and nothing else does (#1937)', function (Closure $delete) {
    [$film, $other] = twoFilms($this->c['community']);

    $delete($this->c, $film->event);

    expect(Storage::disk('replays')->allFiles())->toBe([$other->path])
        ->and(Replay::query()->pluck('id')->all())->toBe([$other->id])
        ->and(StorageUse::of($this->c['community']))->toBe($other->size_bytes);
})->with([
    'the replay' => [fn (array $c, EventModel $event) => app(RemovesReplays::class)->remove($c['owner'], $event)],
    'the event, by its host' => [function (array $c, EventModel $event): void {
        $event->update(['host_id' => $c['member']->id, 'created_by' => $c['member']->id, 'state' => KnowiiEventState::Cancelled]);
        app(DeletesEvents::class)->delete($c['member'], $event->fresh());
    }],
    'the event, with a rule' => [fn (array $c, EventModel $event) => app(DeletesEvents::class)->delete($c['owner'], $event, ['ground' => KnowiiModerationGround::PolicySpam->value])],
    'the space' => [fn (array $c, EventModel $event) => app(DeletesSpaces::class)->delete($c['owner'], $event->space)],
]);

test('the films go with their community, and the ones of another community stay (#1937)', function () {
    twoFilms($this->c['community']);
    $other = StorageFiles::film(StorageFiles::event(Community::factory()->create()));

    app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community']);

    // The folder of the community goes with them, and the one of the other community stays
    expect(Storage::disk('replays')->allFiles())->toBe([$other->path])
        ->and(Storage::disk('replays')->directories('films'))->toBe([dirname((string) $other->path)]);
});

test('the folder of the films goes with the community, also when its last film went before (#1937)', function () {
    [$one, $two] = twoFilms($this->c['community']);
    foreach ([$one, $two] as $film) {
        app(RemovesReplays::class)->remove($this->c['owner'], $film->event);
    }

    app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community']);

    expect(Storage::disk('replays')->directories('films'))->toBe([]);
});

test('a community takes no other folder with it, whatever its identifier is (#1937)', function (string $cuid) {
    [, , $other] = [...twoFilms($this->c['community']), Replay::factory()->film()->create()];
    Storage::disk('replays')->put((string) $other->path, 'film');
    $files = Storage::disk('replays')->allFiles();
    Replay::query()->where('community_id', $this->c['community']->id)->delete();
    DB::table('communities')->where('id', $this->c['community']->id)->update(['cuid' => $cuid]);

    app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community']->fresh());

    expect(Storage::disk('replays')->allFiles())->toBe($files);
})->with(['..', '.', '/', '../films']);

test('a delete that is taken back keeps the film (#1937)', function () {
    [$film] = twoFilms($this->c['community']);

    try {
        DB::transaction(function () use ($film): void {
            app(RemovesReplays::class)->remove($this->c['owner'], $film->event);
            app(DeletesSpaces::class)->delete($this->c['owner'], $film->event->space);
            throw new RuntimeException('The end of the work around it');
        });
    } catch (RuntimeException) {
        // Nothing happened
    }

    expect(Storage::disk('replays')->allFiles())->toContain($film->path)->and($film->fresh())->not->toBeNull();
});

test('a film that its disk does not delete is an error in the log, and the replay is gone (#1937)', function () {
    [$film] = twoFilms($this->c['community']);
    Log::spy();
    Storage::set('replays', $disk = Mockery::mock(Storage::disk('replays'))->makePartial());
    $disk->shouldReceive('delete')->andReturnFalse();

    app(RemovesReplays::class)->remove($this->c['owner'], $film->event);

    expect($film->fresh())->toBeNull();
    Log::shouldHaveReceived('error')->with('Files that a delete could not take are still on their disk', ['disk' => 'replays', 'path' => $film->path, 'reason' => 'The disk refused', 'files' => 1]);
});
