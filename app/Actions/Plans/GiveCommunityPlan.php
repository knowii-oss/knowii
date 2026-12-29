<?php

namespace App\Actions\Plans;

use App\Constants;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanEndKind;
use App\Exceptions\BusinessException;
use App\Mail\PlanNotice;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\Features;
use App\Support\InstanceAdministrators;
use App\Support\PlainText;
use App\Support\Plans\Plans;
use App\Support\Plans\PlansCheck;
use App\Support\Plans\PlansFile;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class GiveCommunityPlan implements GivesCommunityPlans
{
    /**
     * Give a plan of the file, or `all` for an exemption, with a reason that the owner reads and an optional last day (#1910, ADR
     * 0090). The plan of now goes on beside it, and the larger one counts. The same plan again takes the place of the one that
     * runs, in one step, so a new last day never makes the community lose something. The owner gets an email after the commit.
     *
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ValidationException
     */
    final public function give(User $administrator, Community $community, array $input): CommunityPlanGrant
    {
        InstanceAdministrators::authorize($administrator);

        return $this->write($administrator, $community, $input);
    }

    /**
     * @throws BusinessException
     * @throws ValidationException
     */
    final public function giveFromTheServer(Community $community, array $input): CommunityPlanGrant
    {
        return $this->write(null, $community, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function write(?User $administrator, Community $community, array $input): CommunityPlanGrant
    {
        if (! Features::exists(KnowiiFeature::Plans)) {
            throw new BusinessException('This instance has no plans.');
        }
        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            throw ValidationException::withMessages(['community' => 'A personal community has no plan of its own']);
        }
        ['plan' => $plan, 'reason' => $reason, 'until' => $until] = $this->validated($input);
        PlansCheck::refuseWhenMissing();

        $grant = DB::transaction(static function () use ($administrator, $community, $plan, $reason, $until): CommunityPlanGrant {
            // The lock first: two acts for one community come one after the other. A community that is gone is a 404
            Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail(['id']);
            // It ends what is over since the last run, so what is left is running
            CommunityPlan::settle($community);
            CommunityPlanGrant::query()->where('community_id', $community->id)->where('plan_key', $plan)->whereNull('ended_at')
                ->update(['ended_at' => now(), 'end_kind' => KnowiiPlanEndKind::Replaced, 'ended_by_id' => $administrator?->id]);
            $grant = CommunityPlanGrant::query()->create([
                'community_id' => $community->id,
                'plan_key' => $plan,
                'reason' => $reason,
                'given_by_id' => $administrator?->id,
                'starts_on' => CarbonImmutable::now('UTC')->toDateString(),
                'ends_on' => $until,
            ]);
            CommunityPlan::settle($community);

            return $grant;
        });

        Log::info('A plan was given by hand', ['community' => $community->cuid, 'grant' => $grant->cuid, 'plan' => $plan]);
        PlanNotice::tell($community, $grant);

        return $grant;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{plan: string, reason: string, until: string|null}
     */
    private function validated(array $input): array
    {
        PlainText::clean($input, ['reason']);
        $until = $input['until'] ?? null;
        if (is_string($until) && trim($until) === '') {
            // The rules below do not read an empty text, and it is no way to say "no last day"
            throw ValidationException::withMessages(['until' => 'Write the last day as 2027-06-30']);
        }
        $keys = [...array_slice(PlansCheck::keysOf(Plans::all()), 1), PlansFile::EVERYTHING];
        $first = Plans::first();
        Validator::make($input, [
            'plan' => ['bail', 'required', 'string', static function (string $attribute, string $value, \Closure $fail) use ($keys, $first): void {
                if ($value === $first->key) {
                    $fail("Every community has the plan \"{$first->key}\" already");
                } elseif (! in_array($value, $keys, true)) {
                    $fail('This instance has no such plan. It can be: '.implode(', ', $keys).' ("'.PlansFile::EVERYTHING.'" is everything, as an exemption)');
                }
            }],
            'reason' => ['required', 'string', 'max:'.Constants::MAX_LENGTH_PLAN_REASON],
            'until' => ['nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.CarbonImmutable::now('UTC')->toDateString()],
        ], [
            'reason.required' => 'Write a reason. The owner of the community reads it',
            'until.date_format' => 'Write the last day as 2027-06-30',
            'until.after_or_equal' => 'The last day is today or later, in UTC',
        ])->validate();

        /** @var array{plan: string, reason: string, until?: string|null} $input */
        return ['plan' => $input['plan'], 'reason' => $input['reason'], 'until' => $input['until'] ?? null];
    }
}
