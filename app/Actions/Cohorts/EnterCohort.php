<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\EntersCohorts;
use App\Enums\KnowiiCohortEnd;
use App\Enums\KnowiiCohortRefusal;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\CohortMessages;
use App\Support\CohortNotice;
use App\Support\CohortPeople;
use App\Support\CohortSeat;
use App\Support\ProgramLocks;
use App\Support\StartedProgram;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * A person enters a cohort, leaves it, or says "No, thank you" (#2063, ADR 0108, design 5). Only the person does it for themself. As with the
 * progress of a program, no log line says it.
 */
class EnterCohort implements EntersCohorts
{
    /** The word of the notice that the person read (CohortNotice::key) */
    public const string FIELD_NOTICE_KEY = 'notice_key';

    /**
     * The yes, its row, the access and the start of the program come together or not at all
     */
    final public function enter(User $user, Cohort $cohort, array $input): Cohort
    {
        /** @var array{notice_key: string} $validated */
        $validated = Validator::make($input, [self::FIELD_NOTICE_KEY => ['required', 'string', 'max:64']])->validate();

        return DB::transaction(static function () use ($user, $cohort, $validated): Cohort {
            $stored = CohortPeople::lock($user, $cohort, 'view');
            CohortSeat::load($user->withoutRelations(), new Collection([$stored]));
            if ($stored->seat?->isIn() === true) {
                return $stored;
            }
            $refusal = $stored->seat?->refusal;
            if ($refusal === null && ! hash_equals(CohortNotice::key($stored), $validated[self::FIELD_NOTICE_KEY])) {
                $refusal = KnowiiCohortRefusal::NoticeChanged;
            }
            if ($refusal !== null) {
                throw $refusal->exception();
            }

            // A step that the person marks at this moment comes before the whole entry or after it, so the program is complete when all is done
            ProgramLocks::member($user, $stored->community_id);
            // One statement: `retention:prune` deletes an ended row without the lock of the cohort
            CohortMember::query()->upsert([
                'cohort_id' => $stored->id,
                'user_id' => $user->id,
                'community_id' => $stored->community_id,
                'notice_at' => now(),
                'notice_version' => CohortNotice::VERSION,
                'entered_at' => now(),
                'ended_at' => null,
                'end_reason' => null,
            ], ['cohort_id', 'user_id'], ['notice_at', 'notice_version', 'entered_at', 'ended_at', 'end_reason']);
            CohortPlace::query()->where('cohort_id', $stored->id)->where('user_id', $user->id)->delete();
            CohortMessages::settle($stored, [$user->id]);
            AccessGroupMemberships::give($stored->accessGroup, $user, AccessReason::cohort($stored->id));
            StartedProgram::begin($user, $stored->community_id, $stored->program_id);

            CohortPeople::tellAboutSpaces($stored);
            CohortPeople::tell($stored);

            return $stored;
        }, AccessGroupMemberships::ATTEMPTS);
    }

    final public function leave(User $user, Cohort $cohort): void
    {
        DB::transaction(static function () use ($user, $cohort): void {
            CohortPeople::end(CohortPeople::lock($user, $cohort, 'view'), $user->id, KnowiiCohortEnd::Left);
        }, AccessGroupMemberships::ATTEMPTS);
    }

    final public function decline(User $user, Cohort $cohort): void
    {
        DB::transaction(static function () use ($user, $cohort): void {
            $stored = CohortPeople::lock($user, $cohort, 'view');
            if (CohortPlace::query()->where('cohort_id', $stored->id)->where('user_id', $user->id)->whereNull('declined_at')->update(['declined_at' => now()]) > 0) {
                CohortMessages::settle($stored, [$user->id]);
                CohortPeople::tell($stored, [$user->id]);
            }
        }, AccessGroupMemberships::ATTEMPTS);
    }
}
