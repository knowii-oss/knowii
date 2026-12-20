<?php

namespace App\Http\Resources;

use App\Models\Space;
use App\Models\SpaceLockScreen;
use App\Models\User;
use App\Support\MarkdownUploads\StoredImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The lock screen of a space (#1421, ADR 0082). Every reader gets the locked shape of the space and the rendered text: the
 * members who see the space locked (`SpacePolicy::viewLocked`) and the people who write it. The people who write it
 * (`SpacePolicy::manageLockScreen`) also get the Markdown source, the image upload, the switch and the date, with the
 * large fields. A space without a written lock screen gives an unsaved model: the name of the space as the title, no text.
 *
 * @mixin SpaceLockScreen
 */
class SpaceLockScreenResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: the fields are described in the OpenAPI text of SpaceLockScreenApiController
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var SpaceLockScreen $lockScreen */
        $lockScreen = $this->resource;
        $space = $lockScreen->space;
        $image = $lockScreen->image_upload_id === null ? null : $lockScreen->image;
        $srcset = $image === null ? null : StoredImage::of($image)->srcset();
        $writer = $this->serializeLargeFields && self::writes($request, $space);

        return [
            // The locked shape of the space, for every reader: what a member who sees the space locked learns of it
            'space' => $space->toResource(LockedSpaceResource::class),
            // Never empty: the name of the space when no title is written
            'title' => filled($lockScreen->title) ? $lockScreen->title : $space->name,
            'body_html' => $lockScreen->body_html ?? '',
            'image' => $image === null ? null : [
                'url' => $image->url(),
                'width' => $image->width,
                'height' => $image->height,
                // Null when the upload has no smaller version
                'srcset' => $srcset,
                // The width that the image takes on the page, for the browser to choose in `srcset`: the one value of the
                // server for a single image. Null without `srcset`
                'sizes' => $srcset === null ? null : StoredImage::SIZES_SINGLE,
                // Empty: a decorative image
                'alt' => $lockScreen->image_alt ?? '',
            ],
            'ways_in' => array_map(static fn (array $wayIn): array => ['name' => $wayIn['name'], 'text' => $wayIn['text'], 'url' => $wayIn['url']], $lockScreen->ways_in),
            // For the people who write the lock screen only
            'body' => $this->when($writer, fn () => $lockScreen->body ?? ''),
            'image_upload_cuid' => $this->when($writer, fn () => $image?->cuid),
            'show_locked' => $this->when($writer, fn () => $space->show_locked),
            // Null when nothing was written yet
            'updated_at' => $this->when($writer, fn () => $lockScreen->exists ? $lockScreen->updated_at : null),
        ];
    }

    private static function writes(Request $request, Space $space): bool
    {
        $user = $request->user();

        return $user instanceof User && Gate::forUser($user)->allows('manageLockScreen', $space);
    }
}
