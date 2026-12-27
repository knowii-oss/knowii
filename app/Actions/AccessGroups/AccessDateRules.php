<?php

namespace App\Actions\AccessGroups;

use App\Actions\InviteLinks\InviteLinkInputRules;
use App\Constants;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The start and the end that a manager gives an access by hand (#1452, ADR 0088): instants with their time zone, as the other
 * dates of the API. The screen sends the end of a day in the time zone of the account of the manager
 */
final class AccessDateRules
{
    public const string TOO_SOON = 'The end must be at least a minute from now';

    public const string TOO_FAR = 'An access starts and ends at most '.Constants::MAX_ACCESS_YEARS.' years from now';

    public const string END_BEFORE_START = 'The end must be after the start';

    /**
     * @return list<string>
     */
    public static function instant(string $presence): array
    {
        return [$presence, 'nullable', 'string', 'regex:'.InviteLinkInputRules::ISO_TIME_PATTERN];
    }

    /**
     * The start. A moment that passed means now
     *
     * @throws ValidationException
     */
    public static function start(?string $value): ?CarbonImmutable
    {
        $start = self::read('starts_at', $value);

        return $start !== null && $start->isFuture() ? $start : null;
    }

    /**
     * The end, later than now and than the start. The minute is for the write: an end that passes meanwhile breaks the check of
     * the table. The refusal comes before anybody looks for the person, so it says nothing of an email address
     *
     * @throws ValidationException
     */
    public static function end(?string $value, ?CarbonImmutable $start): ?CarbonImmutable
    {
        $end = self::read('ends_at', $value);
        if ($end !== null && $end->lessThan(CarbonImmutable::now()->startOfSecond()->addMinute())) {
            throw ValidationException::withMessages(['ends_at' => self::TOO_SOON]);
        }
        if ($end !== null && $start !== null && $end->lessThanOrEqualTo($start)) {
            throw ValidationException::withMessages(['ends_at' => self::END_BEFORE_START]);
        }

        return $end;
    }

    /**
     * The filter `ends_before` of a list, null without it
     *
     * @throws ValidationException
     */
    public static function endsBefore(Request $request): ?CarbonImmutable
    {
        /** @var array{ends_before?: string|null} $validated */
        $validated = Validator::make($request->query(), ['ends_before' => self::instant('sometimes')])->validate();

        return self::read('ends_before', $validated['ends_before'] ?? null);
    }

    /**
     * In UTC and in whole seconds, as the columns
     *
     * @throws ValidationException
     */
    private static function read(string $field, ?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        try {
            $moment = CarbonImmutable::parse($value)->utc()->startOfSecond();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'This must be a time']);
        }
        // One day more: the last day that a screen offers ends later than this moment
        if ($moment->greaterThan(CarbonImmutable::now()->addYears(Constants::MAX_ACCESS_YEARS)->addDay())) {
            throw ValidationException::withMessages([$field => self::TOO_FAR]);
        }

        return $moment;
    }
}
