<?php

namespace App\Actions\Plans;

use App\Constants;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanEndKind;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Mail\PlanNotice;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\Features;
use App\Support\InstanceAdministrators;
use App\Support\PlainText;
use App\Support\Plans\PlansCheck;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EndCommunityPlan implements EndsCommunityPlans
{
    /**
     * End a plan, or an exemption, that was given by hand, with a reason that the owner reads (#1910, ADR 0090). What the community
     * could do until now is kept, so nothing stops today. The owner gets an email after the commit. A plan that ended already is a
     * 409: nothing is written and nobody is told.
     *
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ConflictException
     * @throws ValidationException
     */
    final public function end(User $administrator, CommunityPlanGrant $grant, array $input): CommunityPlanGrant
    {
        InstanceAdministrators::authorize($administrator);

        return $this->write($administrator, $grant, $input);
    }

    /**
     * @throws BusinessException
     * @throws ConflictException
     * @throws ValidationException
     */
    final public function endFromTheServer(CommunityPlanGrant $grant, array $input): CommunityPlanGrant
    {
        return $this->write(null, $grant, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function write(?User $administrator, CommunityPlanGrant $grant, array $input): CommunityPlanGrant
    {
        if (! Features::exists(KnowiiFeature::Plans)) {
            throw new BusinessException('This instance has no plans.');
        }
        PlainText::clean($input, ['reason']);
        /** @var array{reason: string} $validated */
        $validated = Validator::make($input, ['reason' => ['required', 'string', 'max:'.Constants::MAX_LENGTH_PLAN_REASON]], ['reason.required' => 'Write a reason. The owner of the community reads it'])->validate();
        PlansCheck::refuseWhenMissing();

        $community = $grant->community;
        $ended = DB::transaction(static function () use ($administrator, $grant, $community, $validated): CommunityPlanGrant {
            Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail(['id']);
            // Under the lock: another act, or the end of the last day, can come first
            $row = CommunityPlanGrant::query()->whereKey($grant->id)->running()->first();
            if ($row === null) {
                throw new ConflictException('This plan ended already.');
            }
            $row->update(['ended_at' => now(), 'end_kind' => KnowiiPlanEndKind::ByHand, 'ended_by_id' => $administrator?->id, 'end_reason' => $validated['reason']]);
            CommunityPlan::settle($community);

            return $row;
        });

        Log::info('A plan that was given by hand ended', ['community' => $community->cuid, 'grant' => $ended->cuid, 'plan' => $ended->plan_key]);
        PlanNotice::tell($community, $ended);

        return $ended;
    }
}
