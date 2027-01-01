<?php

namespace App\Actions\Cohorts;

use App\Actions\AccessGroups\AccessDateRules;
use App\Constants;
use App\Enums\KnowiiCohortEntry;
use App\Enums\KnowiiCohortRefusal;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Cohort;
use App\Models\User;
use App\Rules\KnownTimeZone;
use App\Rules\WholeNumber;
use App\Support\PlanGate;
use App\Support\ProgramLocks;
use App\Support\RightOfNow;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * The fields of a cohort, its days, and the locks of a change (#2062, ADR 0108): the community first, then the program, then the cohort
 */
final class CohortInputRules
{
    /** What a request can write of a cohort, but for its hosts and its state */
    public const array FIELDS = ['title', 'starts_on', 'ends_on', 'entry', 'entry_until', 'time_zone', 'places'];

    public const string FIELD_VERSION_AT = 'version_at';

    public const string ENDS_BEFORE_ITS_START = 'The last day cannot be before the first day';

    public const string IS_TOO_LONG = 'A cohort has at most '.Constants::MAX_DAYS_PER_COHORT.' days';

    public const string ENTRY_AFTER_THE_END = 'The last day of the entry cannot be after the last day of the cohort';

    public const string A_DAY = 'Write a day as 2027-03-01';

    /** The entry by the door stays open for this many days after the first day, when nobody says something else */
    public const int DAYS_OF_ENTRY = 7;

    /**
     * @return array<string, list<string|Enum|ValidationRule>>
     */
    public static function fields(bool $isNew): array
    {
        $presence = $isNew ? ['required'] : ['sometimes', 'required'];
        $day = ['string', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2100-01-01'];

        return [
            'title' => [...$presence, 'string', 'max:'.Constants::MAX_LENGTH_COHORT_TITLE],
            'starts_on' => [...$presence, 'bail', ...$day],
            'ends_on' => [...$presence, 'bail', ...$day],
            'time_zone' => ['sometimes', 'required', 'string', new KnownTimeZone],
            'entry' => ['sometimes', 'required', 'string', Rule::enum(KnowiiCohortEntry::class)],
            'entry_until' => ['sometimes', 'nullable', 'bail', ...$day],
            'places' => ['sometimes', 'nullable', 'bail', new WholeNumber, 'integer', 'between:1,'.Constants::MAX_PLACES_PER_COHORT],
        ];
    }

    /**
     * The words for a day that is no day. The name of the field is the key of the error
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return array_fill_keys(['starts_on.string', 'ends_on.string', 'entry_until.string', 'date_format', 'after', 'before'], self::A_DAY);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function versionAt(): array
    {
        return [self::FIELD_VERSION_AT => AccessDateRules::instant('sometimes')];
    }

    /**
     * The days of a cohort after this request. The last day of the entry goes with the first day of the cohort while the request does not
     * name it, and never after the last one
     *
     * @param  array{starts_on?: string, ends_on?: string, entry_until?: string|null}  $validated
     * @return array{starts_on: string, ends_on: string, entry_until: string|null}
     *
     * @throws BusinessException
     */
    public static function days(array $validated, ?Cohort $before = null): array
    {
        $start = $validated['starts_on'] ?? $before?->starts_on->toDateString() ?? '';
        $end = $validated['ends_on'] ?? $before?->ends_on->toDateString() ?? '';
        if ($end < $start) {
            throw self::wrongDay('ends_on', self::ENDS_BEFORE_ITS_START);
        }
        $first = CarbonImmutable::parse($start, 'UTC');
        if ($first->diffInDays(CarbonImmutable::parse($end, 'UTC')) >= Constants::MAX_DAYS_PER_COHORT) {
            throw self::wrongDay('ends_on', self::IS_TOO_LONG);
        }

        if (array_key_exists('entry_until', $validated)) {
            $until = $validated['entry_until'];
            if ($until !== null && $until > $end) {
                throw self::wrongDay('entry_until', self::ENTRY_AFTER_THE_END);
            }
        } else {
            $until = $before === null
                ? $first->addDays(self::DAYS_OF_ENTRY)->toDateString()
                : $before->entry_until?->addDays((int) CarbonImmutable::parse($before->starts_on->toDateString(), 'UTC')->diffInDays($first))->toDateString();
            $until = $until === null ? null : min($until, $end);
        }

        return ['starts_on' => $start, 'ends_on' => $end, 'entry_until' => $until];
    }

    /**
     * The stored cohort for a change, with the gate of the plan and the right of now. Inside a transaction only. The program is locked too: it
     * keeps its state until the commit
     *
     * @return array{Cohort, PlanGate}
     *
     * @throws AuthorizationException
     */
    public static function lock(User $user, Cohort $cohort): array
    {
        $gate = PlanGate::lockForPlan($cohort->community, asksRight: true);
        $program = ProgramLocks::program($cohort->program)->setRelation('community', $gate->community);
        $stored = self::lockRow($cohort)->setRelation('program', $program)->setRelation('community', $gate->community);
        Gate::forUser(RightOfNow::person($user))->authorize('change', $stored);

        return [$stored, $gate];
    }

    public static function lockRow(Cohort $cohort): Cohort
    {
        return Cohort::query()->whereKey($cohort->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws ConflictException
     */
    public static function ensureNotChanged(Cohort $stored, ?string $versionAt): void
    {
        // A day or an hour that does not exist is no moment of this cohort
        $read = $versionAt === null ? null : rescue(static fn () => CarbonImmutable::parse($versionAt), report: false);
        if ($versionAt !== null && $read?->equalTo($stored->updated_at) !== true) {
            throw KnowiiCohortRefusal::Changed->exception();
        }
    }

    private static function wrongDay(string $field, string $message): BusinessException
    {
        return new BusinessException($message, errors: [$field => [$message]]);
    }
}
