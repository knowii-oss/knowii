<?php

namespace App\Actions\Communities;

use App\Constants;
use App\Contracts\Communities\PausesJoins;
use App\Models\Community;
use App\Models\User;
use App\Support\PersonalCommunities;
use App\Support\PlanGate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PauseJoins implements PausesJoins
{
    /**
     * Nobody new can join the community by themselves for JOIN_PAUSE_DAYS days (PUT, #1910, ADR 0044, "Who can join", point 8). The owner
     * and the admins, on every plan and without plans. An invitation by email of the team still works. During a pause, it starts
     * again from now. It takes the lock that a join takes: a person is in before the pause, or cannot join.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    final public function pause(User $user, Community $community): Community
    {
        // Each text says the hour and the minute of the end: the pause ends at this minute, and not some seconds after it
        return $this->change($user, $community, CarbonImmutable::now()->addDays(Constants::JOIN_PAUSE_DAYS)->ceilMinute());
    }

    /**
     * People can join again, as "Who can join" says (DELETE). Without a pause, nothing changes.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    final public function end(User $user, Community $community): Community
    {
        return $this->change($user, $community, null);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function change(User $user, Community $community, ?CarbonImmutable $until): Community
    {
        Gate::forUser($user)->authorize('manageJoinPolicy', $community);
        PersonalCommunities::refuse($community, PersonalCommunities::NO_JOINS);

        [$community, $isChanged] = DB::transaction(static function () use ($user, $community, $until): array {
            $gate = PlanGate::lockToChange($community);
            // Its owner and its admins of now too
            Gate::forUser($user)->authorize('manageJoinPolicy', $gate->community);
            $isChanged = $until !== null || $gate->community->joinsPausedUntil() !== null;
            if ($isChanged) {
                $gate->community->update(['joins_paused_until' => $until]);
            }

            return [$gate->community, $isChanged];
        });

        if ($isChanged) {
            Log::info('Community pause of joins updated', ['community' => $community->cuid, 'until' => $until?->toIso8601ZuluString(), 'by' => $user->cuid]);
        }

        return $community;
    }
}
