<?php

namespace App\Http\Controllers\Inertia;

use App\Http\Resources\CommunityStorageResource;
use App\Models\Community;
use App\Models\User;
use App\Support\CommunityStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The page "Storage" of a community (#1909): how much its files take, and the largest ones. For the owner and the admins; the
 * others get the page without access, as for the settings.
 */
class CommunityStorageController extends Controller
{
    public function show(Request $request, string $communitySlug): Response
    {
        $community = Community::query()->where('slug', $communitySlug)->firstOrFail();
        abort_unless(Gate::check('viewStorage', $community), 403);
        JsonResource::withoutWrapping();
        /** @var User $user */
        $user = $request->user();

        // WARNING: aligned with the props of the page
        return Jetstream::inertia()->render($request, 'Communities/Storage', [
            'community' => $community->toResource(),
            'storage' => CommunityStorageResource::make(CommunityStorage::for($community, $user)),
        ]);
    }
}
