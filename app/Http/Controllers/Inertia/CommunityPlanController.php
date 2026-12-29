<?php

namespace App\Http\Controllers\Inertia;

use App\Http\Resources\CommunityPlanResource;
use App\Models\Community;
use App\Support\CommunityPlanPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The page "Plan" of a community (#1910): what it can use, how much it uses, and the plans of the instance. For the owner and the admins
 * of a shared community. For everybody else the page does not exist: a 403 would say that there is a plan.
 */
class CommunityPlanController extends Controller
{
    public function show(Request $request, string $communitySlug): Response
    {
        $community = Community::query()->where('slug', $communitySlug)->firstOrFail();
        abort_unless(Gate::check('viewPlan', $community), 404);
        JsonResource::withoutWrapping();

        // WARNING: aligned with the props of the page
        return Jetstream::inertia()->render($request, 'Communities/Plan', [
            'community' => $community->toResource(),
            'plan' => CommunityPlanResource::make(CommunityPlanPage::of($community)),
            // The owner asks for another plan
            'isOwner' => $community->owner_id === $request->user()?->id,
        ]);
    }
}
