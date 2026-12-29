<?php

namespace App\Actions\CourseMaterials;

use App\Constants;
use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Enums\KnowiiCourseMaterialKind;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\BusinessException;
use App\Exceptions\StorageFullException;
use App\Exceptions\TechnicalException;
use App\Models\CourseMaterial;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Support\CourseMaterials;
use App\Support\PlainText;
use App\Support\StorageUse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use Visus\Cuid2\Cuid2;

/**
 * Add a file or a link to a course, a section or a lesson (#1336, ADR 0037): the managers of the course (the owner,
 * the admins and the moderators who can read the space).
 */
class CreateCourseMaterial implements CreatesCourseMaterials
{
    /**
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws StorageFullException
     * @throws TechnicalException
     * @throws ValidationException
     */
    final public function create(User $user, Space $space, array $input): CourseMaterial
    {
        Gate::forUser($user)->authorize('managePages', $space);
        CourseMaterials::assertCourseSpace($space);

        /** @var array{kind: string} $kindInput */
        $kindInput = Validator::make($input, ['kind' => ['required', Rule::enum(KnowiiCourseMaterialKind::class)]])->validate();
        $kind = KnowiiCourseMaterialKind::from($kindInput['kind']);

        // WARNING: aligned with courseMaterialFormSchema (course-material.schema.ts)
        $rules = [
            'title' => ['required', 'string', 'min:'.Constants::MIN_LENGTH_COURSE_MATERIAL_TITLE, 'max:'.Constants::MAX_LENGTH_COURSE_MATERIAL_TITLE],
            'page' => ['sometimes', 'nullable', 'string'],
        ];
        if ($kind === KnowiiCourseMaterialKind::Link) {
            $rules['url'] = ['required', 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_SPACE_URL];
        } else {
            // The type comes from the content of the file, and the extension must be on the list too
            $rules['file'] = ['required', 'file', 'max:'.CourseMaterials::maxKilobytes(), 'mimetypes:'.implode(',', CourseMaterials::MIME_TYPES), 'extensions:'.implode(',', CourseMaterials::EXTENSIONS)];
        }

        PlainText::clean($input, ['title']);
        /** @var array{title: string, page?: string|null, url?: string, file?: UploadedFile} $validated */
        $validated = Validator::make($input, $rules)->validate();

        $page = CourseMaterials::target($space, $validated['page'] ?? null);
        if (CourseMaterials::of($space, $page)->count() >= Constants::MAX_COURSE_MATERIALS_PER_TARGET) {
            throw new BusinessException('A course, a section or a lesson can have at most '.Constants::MAX_COURSE_MATERIALS_PER_TARGET.' materials');
        }

        $cuid = (new Cuid2)->toString();
        $attributes = [
            'cuid' => $cuid,
            'community_id' => $space->community_id,
            'space_id' => $space->id,
            'page_id' => $page?->id,
            'title' => trim($validated['title']),
            'kind' => $kind,
        ];

        if ($kind === KnowiiCourseMaterialKind::Link) {
            $attributes['url'] = trim((string) ($validated['url'] ?? ''));
            $material = DB::transaction(static fn (): CourseMaterial => self::write($attributes, $space, $page));
        } else {
            $file = $validated['file'] ?? throw ValidationException::withMessages(['file' => 'The file is required.']);
            $material = $this->addFile($user, $space, $page, $file, $attributes);
        }

        Log::info('Course material added', ['material' => $material->cuid, 'space' => $space->cuid, 'kind' => $kind->value]);

        return $material;
    }

    /**
     * The file, then its row when the community has room for it (#1909). Without room, or after an error, the file goes
     *
     * @param  array{cuid: string, community_id: int, space_id: int, page_id: int|null, title: string, kind: KnowiiCourseMaterialKind}  $attributes
     *
     * @throws StorageFullException
     * @throws TechnicalException
     */
    private function addFile(User $user, Space $space, ?Page $page, UploadedFile $file, array $attributes): CourseMaterial
    {
        $bytes = (int) $file->getSize();
        StorageUse::assertRoom($space->community, $user, KnowiiStorageKind::CourseFiles, $bytes);

        try {
            $stored = $this->store($file, $space, $attributes['cuid']);

            return StorageUse::reserve(
                $space->community, $user, KnowiiStorageKind::CourseFiles, $bytes,
                static fn (): CourseMaterial => self::write([...$attributes, ...$stored], $space, $page),
            );
        } catch (Throwable $e) {
            Storage::disk(CourseMaterials::disk())->deleteDirectory(self::directory($space, $attributes['cuid']));

            throw $e;
        }
    }

    /**
     * @param  array<string, KnowiiCourseMaterialKind|int|string|null>  $attributes
     */
    private static function write(array $attributes, Space $space, ?Page $page): CourseMaterial
    {
        return CourseMaterial::create([...$attributes, 'position' => self::nextPosition($space, $page)]);
    }

    /**
     * The folder that only this material uses
     */
    private static function directory(Space $space, string $cuid): string
    {
        return sprintf('course-materials/%s/%s', $space->community->cuid, $cuid);
    }

    /**
     * The position after the last material of the course, the section or the lesson (0 when there is none).
     */
    private static function nextPosition(Space $space, ?Page $page): int
    {
        $max = CourseMaterials::of($space, $page)->max('position');

        return is_numeric($max) ? ((int) $max) + 1 : 0;
    }

    /**
     * Put the file on the private disk, under a folder that only this material uses.
     *
     * @return array{disk: string, path: string, file_name: string, mime_type: string, size_bytes: int}
     *
     * @throws TechnicalException
     */
    private function store(UploadedFile $file, Space $space, string $cuid): array
    {
        $disk = CourseMaterials::disk();
        $displayName = CourseMaterials::displayName($file->getClientOriginalName());
        $extension = strtolower($file->getClientOriginalExtension());
        $storedName = (Str::slug(pathinfo($displayName, PATHINFO_FILENAME)) ?: 'file').'.'.$extension;

        $path = Storage::disk($disk)->putFileAs(self::directory($space, $cuid), $file, $storedName, ['visibility' => 'private']);
        if (! is_string($path)) {
            throw new TechnicalException('We could not store the file');
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'file_name' => $displayName,
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'size_bytes' => (int) $file->getSize(),
        ];
    }
}
