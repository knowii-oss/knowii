<?php

namespace App\Actions\CourseMaterials;

use App\Contracts\CourseMaterials\DeletesCourseMaterials;
use App\Models\CourseMaterial;
use App\Models\User;
use App\Support\ContentFiles;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Delete a course material and its file (#1336, data rule 8).
 */
class DeleteCourseMaterial implements DeletesCourseMaterials
{
    /**
     * @throws AuthorizationException
     */
    final public function delete(User $user, CourseMaterial $material): void
    {
        Gate::forUser($user)->authorize('managePages', $material->space);

        DB::transaction(static function () use ($user, $material): void {
            RightOfNow::lockSpace($user, $material->space, 'managePages');
            // Another delete at the same moment ends first: this one then finds nothing (404)
            CourseMaterial::query()->whereKey($material->id)->lockForUpdate()->firstOrFail(['id']);
            $files = ContentFiles::ofCourseMaterial($material);
            $material->delete();
            $files->go();
        });

        Log::info('Course material deleted', ['material' => $material->cuid]);
    }
}
