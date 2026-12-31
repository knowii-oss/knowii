<?php

namespace Tests;

use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Contracts\Uploads\UploadsImages;
use App\Enums\KnowiiCourseMaterialKind;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiResourceType;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\Page;
use App\Models\Replay;
use App\Models\ResourceCapture;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use App\Support\ArticleImages;
use App\Support\Files\NewFile;
use App\Support\Films\MediaDisk;
use App\Support\StorageUse;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Real files for the tests of the storage of a community (#1909): made by the code of the application, and counted on the disk
 */
final class StorageFiles
{
    public static function space(Community $community, KnowiiSpaceType $type): Space
    {
        return Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => $type]);
    }

    public static function lesson(Space $course): Page
    {
        return Page::factory()->inSpace($course)->create(['kind' => KnowiiPageKind::Page]);
    }

    /**
     * An image that has both smaller versions
     */
    public static function image(User $user, Community $community): Upload
    {
        return app(UploadsImages::class)->upload($user, $community, ['file' => UploadedFile::fake()->image('photo.jpg', 1500, 900), 'alt' => 'A photo']);
    }

    public static function material(User $user, Space $course, ?Page $page = null, int $kilobytes = 20): CourseMaterial
    {
        return app(CreatesCourseMaterials::class)->create($user, $course, [
            'kind' => KnowiiCourseMaterialKind::File->value,
            'title' => 'Cheat sheet',
            'page' => $page?->cuid,
            'file' => self::pdf($kilobytes),
        ]);
    }

    /**
     * What an act makes, with its images and its pictures at another place: the files that are new at the public place move there, and
     * their rows name it. The rows of before are like this, and an act of today makes no such row
     *
     * @template TMade
     *
     * @param  Closure(): TMade  $act
     * @return TMade
     */
    public static function elsewhere(string $place, Closure $act): mixed
    {
        $public = Storage::disk('public');
        $before = $public->allFiles();
        $made = $act();
        $paths = array_values(array_diff($public->allFiles(), $before));
        foreach ($paths as $path) {
            Storage::disk($place)->put($path, (string) $public->get($path));
            $public->delete($path);
        }
        foreach ([['uploads', 'path', 'disk'], ['users', 'avatar_path', 'avatar_disk'], ['resources', 'cover_image_path', 'cover_image_disk'], ['resources', 'favicon_path', 'favicon_disk']] as [$table, $path, $disk]) {
            DB::table($table)->whereIn($path, $paths)->update([$disk => $place]);
        }
        $articles = array_map(static fn (string $path): string => explode('/', $path)[1], array_filter($paths, static fn (string $path): bool => str_starts_with($path, 'community-resources/')));
        DB::table('community_resources')->whereIn('cuid', $articles)->update(['captured_images_disk' => $place]);

        return $made instanceof Model ? $made->refresh() : $made;
    }

    /**
     * The type of a file is read from its content
     */
    public static function pdf(int $kilobytes = 20): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Cheat sheet.pdf', "%PDF-1.4\n".str_repeat('0', $kilobytes * 1024));
    }

    /**
     * A captured article whose images are stored
     */
    public static function article(Space $space, int $images = 2): CommunityResource
    {
        $resource = CommunityResource::factory()->create(['space_id' => $space->id, 'type' => KnowiiResourceType::Article, 'curator_id' => null]);
        self::capture($resource, $images);

        return $resource;
    }

    /**
     * A capture of an article, from its images to its stored text: gives the text with the addresses of the copies
     */
    public static function capture(CommunityResource $resource, int $images): string
    {
        $markdown = implode("\n\n", array_map(static fn (int $i): string => "Text {$i} ![Chart {$i}](https://cdn.example.com/{$i}.png)", range(1, $images)));

        $text = '';
        ArticleImages::during($resource, static function (?NewFile &$stored) use ($resource, $markdown, &$text): void {
            $text = ArticleImages::store($resource, $markdown, static fn (): string => self::png(), $stored);
            $before = ResourceCapture::query()->where('community_resource_id', $resource->id)->first();
            $before === null
                ? ResourceCapture::factory()->create(['community_resource_id' => $resource->id, 'markdown' => $text])
                : $before->update(['markdown' => $text]);
            $stored?->named();
        });

        return $text;
    }

    /**
     * An event that is over
     */
    public static function event(Community $community, ?Space $space = null): Event
    {
        return Event::factory()->past()->create(['community_id' => $community->id, 'space_id' => ($space ?? self::space($community, KnowiiSpaceType::Events))->id]);
    }

    /**
     * The stored film of an event (#1937), counted as its writers do: a published one, unless the state says something else
     *
     * @param  array<string, mixed>  $more
     */
    public static function film(Event $event, int $kilobytes = 30, array $more = []): Replay
    {
        $replay = StorageUse::record($event->community, static function () use ($event, $kilobytes, $more): Replay {
            $film = Replay::factory()->of($event)->film()->create(['size_bytes' => $kilobytes * 1024, ...$more]);
            Storage::disk(MediaDisk::DISK)->put((string) $film->path, str_repeat('0123456789abcdef', $kilobytes * 64));

            return $film;
        });
        $event->unsetRelation('replay');

        return $replay;
    }

    public static function png(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(200, 150));

        return (string) ob_get_clean();
    }

    /**
     * What all the files of the disks take
     *
     * @param  list<string>  $disks
     */
    public static function bytesOnDisk(array $disks = ['public', 'local', 'replays']): int
    {
        return array_sum(array_map(static fn (string $disk): int => array_sum(array_map(Storage::disk($disk)->size(...), Storage::disk($disk)->allFiles())), $disks));
    }

    /**
     * @return list<string>
     */
    public static function paths(): array
    {
        return [...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles(), ...Storage::disk('replays')->allFiles()];
    }
}
