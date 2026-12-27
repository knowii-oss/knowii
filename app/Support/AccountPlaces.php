<?php

namespace App\Support;

use App\Enums\KnowiiFeature;
use App\Models\Community;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * In how many shared communities an account is, and whether it started a program in one of them (#1868): one query for a request,
 * whoever asks first, the bell and the main menu of each page or the dashboard
 */
final readonly class AccountPlaces
{
    private const string KEPT_AS = 'account_places';

    private function __construct(
        public int $communities,
        // Also one that is a draft again: "Your programs" is the place to leave it. Never on an instance without programs (#1908)
        public bool $hasPrograms,
    ) {}

    public static function of(Request $request, User $user): self
    {
        $kept = $request->attributes->get(self::KEPT_AS.$user->id);
        if ($kept instanceof self) {
            return $kept;
        }

        $query = Community::query()->sharedWith($user)->toBase()->selectRaw('count(*) AS communities');
        if (Features::exists(KnowiiFeature::Programs)) {
            $query->selectRaw('bool_or(EXISTS (SELECT 1 FROM program_enrolments WHERE program_enrolments.user_id = ? AND program_enrolments.community_id = communities.id)) AS has_programs', [$user->id]);
        }
        $row = $query->first();
        $places = new self(is_numeric($row?->communities) ? (int) $row->communities : 0, ($row->has_programs ?? null) === true);
        $request->attributes->set(self::KEPT_AS.$user->id, $places);

        return $places;
    }
}
