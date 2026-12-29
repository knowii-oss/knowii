<?php

namespace App\Actions\Users;

use App\Constants;
use App\Contracts\Users\UpdatesAvatars;
use App\Exceptions\BusinessException;
use App\Exceptions\TechnicalException;
use App\Models\User;
use App\Support\Files\FilePlaces;
use App\Support\ImageProcessor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;
use Visus\Cuid2\Cuid2;

class UpdateAvatar implements UpdatesAvatars
{
    /**
     * Store an avatar (#109, ADR 0021): checked, re-encoded without metadata, cropped to the centered square and scaled
     * to AVATAR_SIZE pixels. Each new avatar gets a new file name (no stale browser cache); the old file is deleted.
     *
     * @throws ValidationException
     * @throws BusinessException When the file is not a readable image
     * @throws TechnicalException When the disk does not take the file: the avatar of before stays
     */
    final public function update(User $user, array $input): User
    {
        /** @var array{file: UploadedFile} $validated */
        $validated = Validator::make($input, [
            'file' => ['required', 'file', 'max:'.Constants::MAX_UPLOAD_SIZE_KILOBYTES, 'mimetypes:image/jpeg,image/png,image/webp,image/gif'],
        ])->validate();

        $image = ImageProcessor::process($validated['file']->getRealPath(), Constants::AVATAR_SIZE, true);

        $disk = FilePlaces::diskOfNewImages();
        $path = sprintf('avatars/%s/%s.%s', $user->cuid, (new Cuid2)->toString(), $image['extension']);

        try {
            if (! Storage::disk($disk)->put($path, $image['contents'], ['visibility' => 'public'])) {
                throw new TechnicalException('We could not store the picture');
            }
            $previous = $this->replace($user, $path, $disk);
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }
        // Outside the try: the row names the new file now, so nothing that happens here deletes it
        self::deletePrevious($previous);

        Log::info('Avatar updated', ['user' => $user->cuid]);

        return $user;
    }

    final public function delete(User $user): User
    {
        self::deletePrevious($this->replace($user, null, null));

        Log::info('Avatar removed', ['user' => $user->cuid]);

        return $user;
    }

    /**
     * The row takes the new avatar, or none. Gives the row of before
     */
    private function replace(User $user, ?string $path, ?string $disk): User
    {
        return DB::transaction(static function () use ($user, $path, $disk): User {
            // A new avatar needs its account: the deletion of the account waits for this lock, or ends first (404)
            $stored = User::query()->whereKey($user->id)->lock('for no key update')->firstOrFail(['id', 'avatar_path', 'avatar_disk']);
            // The row can be newer than this model: what is stored now goes, and both columns are written
            $user->forceFill($stored->only(['avatar_path', 'avatar_disk']))->syncOriginalAttributes(['avatar_path', 'avatar_disk']);
            $user->forceFill(['avatar_path' => $path, 'avatar_disk' => $disk])->save();

            return $stored;
        });
    }

    /**
     * The file of the avatar of before goes from its own disk after the commit
     */
    private static function deletePrevious(User $previous): void
    {
        DB::afterCommit(static fn () => FilePlaces::deleteFile($previous->avatar_disk, $previous->avatar_path));
    }
}
