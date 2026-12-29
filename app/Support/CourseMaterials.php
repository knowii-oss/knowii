<?php

namespace App\Support;

use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\CourseMaterial;
use App\Models\Page;
use App\Models\Space;
use App\Support\Files\FilePlaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rules that the course material actions share (#1336, ADR 0037): where the files go, which files are accepted,
 * and which lesson or section a material belongs to.
 */
final class CourseMaterials
{
    /**
     * Documents, not media and nothing that a browser runs: the type is detected from the content of the file.
     * WARNING: aligned with COURSE_MATERIAL_EXTENSIONS (constants.ts)
     */
    public const array MIME_TYPES = [
        'application/pdf',
        'application/zip',
        'application/x-zip-compressed',
        'application/epub+zip',
        'application/json',
        'text/plain',
        'text/markdown',
        'text/csv',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'image/png',
        'image/jpeg',
        'image/webp',
    ];

    public const array EXTENSIONS = ['pdf', 'zip', 'epub', 'json', 'txt', 'md', 'csv', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'png', 'jpg', 'jpeg', 'webp'];

    /**
     * The private disk of the material files
     */
    public static function disk(): string
    {
        $disk = config('courses.materials_disk');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    public static function maxKilobytes(): int
    {
        $megabytes = config('courses.materials_max_megabytes');

        return max(1, is_numeric($megabytes) ? (int) $megabytes : 50) * 1024;
    }

    /**
     * @throws BusinessException
     */
    public static function assertCourseSpace(Space $space): void
    {
        if ($space->type !== KnowiiSpaceType::Course) {
            throw new BusinessException('Materials belong to course spaces');
        }
    }

    /**
     * The section or the lesson whose cuid is given, in this space; null for the whole course.
     *
     * @throws ValidationException
     */
    public static function target(Space $space, ?string $pageCuid): ?Page
    {
        if ($pageCuid === null || $pageCuid === '') {
            return null;
        }

        return $space->pages()->where('cuid', $pageCuid)->first()
            ?? throw ValidationException::withMessages(['page' => 'This lesson or section is not in this course.']);
    }

    /**
     * The materials of one target: the whole course (no page), a section or a lesson.
     *
     * @return Builder<CourseMaterial>
     */
    public static function of(Space $space, ?Page $page): Builder
    {
        $query = CourseMaterial::query()->where('space_id', $space->id);

        return $page === null ? $query->whereNull('page_id') : $query->where('page_id', $page->id);
    }

    /**
     * The name that members see and download: no path, and one line of plain text (ADR 0069): no control character and no
     * character that changes the direction of the text, so the end of the name is the end that the member reads.
     */
    public static function displayName(string $original): string
    {
        $name = PlainText::oneLine(basename(str_replace('\\', '/', $original))) ?? '';
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $name));

        return $name === '' ? 'file' : mb_substr($name, 0, 200);
    }

    /**
     * The file of a material: an attachment, or a redirect to a temporary address of the storage service (5 minutes). The
     * caller checked who reads it, at this request
     */
    public static function download(CourseMaterial $material): Response
    {
        if (! $material->isFile() || $material->disk === null || $material->path === null) {
            abort(404);
        }

        $disk = FilePlaces::open($material->disk) ?? abort(404);
        $fileName = $material->file_name ?? 'file';
        // Never shown inside the Knowii origin: always an attachment, and the browser must not guess another type
        $headers = [
            'Content-Type' => $material->mime_type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];

        if (config('filesystems.disks.'.$material->disk.'.driver') !== 'local') {
            return redirect()->away($disk->temporaryUrl($material->path, now()->addMinutes(5), [
                'ResponseContentDisposition' => 'attachment; filename="'.addcslashes($fileName, '"\\').'"',
                'ResponseContentType' => $headers['Content-Type'],
            ]));
        }

        if (! $disk->exists($material->path)) {
            abort(404);
        }

        return $disk->download($material->path, $fileName, $headers);
    }
}
