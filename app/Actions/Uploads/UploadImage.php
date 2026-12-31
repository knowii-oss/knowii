<?php

namespace App\Actions\Uploads;

use App\Constants;
use App\Contracts\Uploads\UploadsImages;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\TechnicalException;
use App\Models\Community;
use App\Models\Upload;
use App\Models\User;
use App\Support\Files\FilePlaces;
use App\Support\ImageProcessor;
use App\Support\PlainText;
use App\Support\StorageUse;
use App\Support\UploadSizes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;
use Visus\Cuid2\Cuid2;

class UploadImage implements UploadsImages
{
    /**
     * Store an image for a post or a comment: checked, re-encoded (no metadata), scaled down, with its alt text. A community
     * without room refuses it (#1909).
     */
    final public function upload(User $user, Community $community, array $input): Upload
    {
        Gate::forUser($user)->authorize('uploadImage', $community);

        PlainText::clean($input, ['alt']);
        /** @var array{file: UploadedFile, alt: string} $validated */
        $validated = Validator::make($input, [
            // WARNING: aligned with uploadFormSchema (upload.schema.ts)
            'file' => ['required', 'file', 'max:'.Constants::MAX_UPLOAD_SIZE_KILOBYTES, 'mimetypes:image/jpeg,image/png,image/webp,image/gif'],
            'alt' => ['required', 'string', 'min:1', 'max:'.Constants::MAX_LENGTH_UPLOAD_ALT],
        ])->validate();

        // Before the work on the image: a full community answers at once
        StorageUse::assertRoom($community, $user, KnowiiStorageKind::Images);

        $image = ImageProcessor::process($validated['file']->getRealPath());

        $cuid = (new Cuid2)->toString();
        $path = sprintf('uploads/%s/%s/%s.%s', $community->cuid, now()->format('Y/m'), $cuid, $image['extension']);
        $new = FilePlaces::forNew($community, KnowiiFileKind::Images, $path, ...UploadSizes::pathsFor($path, $image['width']));

        try {
            if (! $new->write($image['contents'])) {
                throw new TechnicalException('We could not store the image');
            }
            // The smaller versions (#1207): a small image has none
            $smaller = UploadSizes::store($new, $image['contents'], $image['width']);
            $bytes = strlen($image['contents']) + $smaller['bytes'];

            $upload = StorageUse::reserve($community, $user, KnowiiStorageKind::Images, $bytes, static function () use ($cuid, $community, $user, $new, $image, $bytes, $validated, $smaller): Upload {
                $upload = Upload::create([
                    'cuid' => $cuid,
                    'community_id' => $community->id,
                    'user_id' => $user->id,
                    'disk' => $new->place,
                    'path' => $new->path,
                    'mime_type' => $image['mime_type'],
                    'width' => $image['width'],
                    'height' => $image['height'],
                    'size_bytes' => strlen($image['contents']),
                    'stored_bytes' => $bytes,
                    'alt' => trim($validated['alt']),
                    'sizes' => $smaller['widths'],
                ]);
                $new->named();

                return $upload;
            });
        } catch (Throwable $e) {
            // No row holds these files: without room, or after an error, they go
            $new->giveUp();

            throw $e;
        }

        Log::info('Image uploaded', ['upload' => $upload->cuid, 'community' => $community->cuid]);

        return $upload;
    }
}
