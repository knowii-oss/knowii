<?php

namespace App\Actions\Communities;

use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use App\Models\User;
use App\Support\PersonalCommunities;
use App\Support\PlanGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateCommunityJoinPolicy implements UpdatesCommunityJoinPolicy
{
    /**
     * Change who can join a shared community (PATCH): by invitation (the default) or open (#1486, ADR 0044). The owner
     * and the admins, like the rights of the moderators. Never for a personal community: nobody joins it. On an instance with plans,
     * "by invitation" needs a plan that has it (#1910), and a community that is by invitation stays so on every plan.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    final public function update(User $user, Community $community, array $input): Community
    {
        Gate::forUser($user)->authorize('manageJoinPolicy', $community);

        /** @var array{join_policy: string} $validated */
        $validated = Validator::make($input, [
            'join_policy' => ['required', Rule::enum(KnowiiCommunityJoinPolicy::class)],
        ])->validate();

        $policy = KnowiiCommunityJoinPolicy::from($validated['join_policy']);

        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            throw ValidationException::withMessages(['join_policy' => PersonalCommunities::NO_JOINS]);
        }

        // The community of now: another person can have changed it since this request read it
        $community = DB::transaction(static function () use ($user, $community, $policy): Community {
            $gate = PlanGate::lockToChange($community);
            // Its owner and its admins of now too
            Gate::forUser($user)->authorize('manageJoinPolicy', $gate->community);
            if ($policy === KnowiiCommunityJoinPolicy::Invitation) {
                $gate->byInvitation($user);
            }
            $gate->community->update(['join_policy' => $policy]);

            return $gate->community;
        });

        Log::info('Community join policy updated', ['community' => $community->cuid, 'join_policy' => $policy->value]);

        return $community;
    }
}
