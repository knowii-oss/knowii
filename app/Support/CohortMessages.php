<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCohortState;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Jobs\TellAboutCohort;
use App\Mail\CohortNews;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\Notification;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Visus\Cuid2\Cuid2;

/**
 * Who is told what about a cohort (#2064, ADR 0108, design 13.1): a place that is kept for a person, a host who comes after the entry of a
 * person, and a person who was taken out.
 *
 * Each line is written in the transaction of what it tells, under the lock of the cohort: a host has no right that the people are not told
 * of, and no retry tells a thing twice. The job TellAboutCohort then sends the emails. They are notification emails with the group `cohorts`:
 * the pause, the quiet hours, the weekly budget and the stop of a community apply. No choice turns the line in the application off.
 */
final class CohortMessages
{
    /**
     * The kinds with an email. A person who was taken out gets none
     */
    private const array MAILED = [KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost];

    /**
     * Each of these people with a kept place has one line about it. Nobody is told of a cohort that is not open. The caller holds the cohort
     *
     * @param  ?list<int>  $userIds  The people with a new place. Null when the cohort opens: everybody with a place
     */
    public static function places(Cohort $cohort, ?array $userIds = null): void
    {
        if ($cohort->state !== KnowiiCohortState::Open || $cohort->hasEnded()) {
            return;
        }
        $places = CohortPlace::query()->where('cohort_id', $cohort->id)->whereNull('declined_at')
            ->when($userIds !== null, static fn (Builder $some): Builder => $some->whereIn('user_id', $userIds ?? []))
            ->orderBy('id')->get(['user_id', 'given_by_id', 'given_at']);
        // A name that the reader does not want to see is not in the line
        $blocks = DB::table('user_blocks')->whereIn('blocker_id', $places->pluck('user_id'))->whereIn('blocked_id', $places->pluck('given_by_id')->filter())
            ->selectRaw("blocker_id || ':' || blocked_id as pair")->pluck('pair')->all();
        self::once($cohort, KnowiiNotificationKind::CohortPlace, '', array_values($places->map(static fn (CohortPlace $place): array => [
            'user_id' => $place->user_id,
            'actor_id' => in_array($place->user_id.':'.$place->given_by_id, $blocks, true) ? null : $place->given_by_id,
        ])->all()), $places->mapWithKeys(static fn (CohortPlace $place): array => [$place->user_id => $place->given_at])->all());
    }

    /**
     * No list has the line while nobody keeps a place (Notification::scopeNeedingYou). It stays, so the same place is not news again
     */
    public static function placeTakenBack(Cohort $cohort, int $userId): void
    {
        NotificationEvents::changed(Notification::query()->where('cohort_id', $cohort->id)->where('kind', KnowiiNotificationKind::CohortPlace)->where('user_id', $userId)->get(['id', 'cuid', 'user_id', 'community_id']), isNews: false);
    }

    /**
     * These hosts are new: the people who are in it learn who reads what they did. The caller holds the cohort
     *
     * @param  list<int>  $hostIds
     */
    public static function hosts(Cohort $cohort, array $hostIds): void
    {
        $people = CohortMember::query()->where('cohort_id', $cohort->id)->whereNull('ended_at')->orderBy('id')->get(['user_id']);
        foreach ($hostIds as $hostId) {
            self::once($cohort, KnowiiNotificationKind::CohortHost, ':'.$hostId, array_values($people->map(static fn (CohortMember $person): array => ['user_id' => $person->user_id, 'cohort_host_id' => $hostId])->all()));
        }
    }

    public static function takenOut(Cohort $cohort, int $userId): void
    {
        self::once($cohort, KnowiiNotificationKind::CohortTakenOut, '', [['user_id' => $userId]]);
    }

    /**
     * These people answered, or are not in it any more. The line of a place is seen with the answer. It stays, and so do the ones about the hosts:
     * no list has them while they are not true (Notification::scopeNeedingYou), and the same thing is not news again. That somebody was taken
     * out goes: after a new yes it is not true, and the next time is another thing
     *
     * @param  list<int>  $userIds
     */
    public static function settle(Cohort $cohort, array $userIds): void
    {
        $lines = Notification::query()->where('cohort_id', $cohort->id)->whereIn('user_id', $userIds)->orderBy('id')->lockForUpdate()->get(['id', 'cuid', 'user_id', 'community_id', 'kind']);
        Notification::query()->whereKey($lines->where('kind', KnowiiNotificationKind::CohortTakenOut)->modelKeys())->delete();
        // toBase: the date of the line orders the list
        Notification::query()->whereKey($lines->where('kind', KnowiiNotificationKind::CohortPlace)->modelKeys())->whereNull('seen_at')->toBase()->update(['seen_at' => now()]);
        NotificationEvents::changed($lines, isNews: false);
    }

    /**
     * The open pages hear of these lines, and each one that nobody saw gets its one email. A second run sends nothing twice
     *
     * @param  list<int>  $lineIds
     */
    public static function tell(array $lineIds, bool $isNews = true): void
    {
        $lines = Notification::query()->whereKey($lineIds)->orderBy('id')->get();
        NotificationEvents::changed($lines, $isNews);
        foreach ($lines as $line) {
            self::mail($line);
        }
    }

    /**
     * The email of a line, for the next moment that every rule allows. One for each line: a second one only after one that did not go
     */
    public static function mail(Notification $line): void
    {
        DB::transaction(static function () use ($line): void {
            $user = User::query()->whereKey($line->user_id)->lock('for no key update')->first();
            if ($user === null || ! self::waits($line)
                || MailDelivery::query()->where('status', '<>', KnowiiMailDeliveryStatus::Skipped)->whereHas('items', static fn (Builder $items) => $items->where('notification_id', $line->id))->exists()) {
                return;
            }
            $choices = NotificationMailChoices::of($user);
            if (ModerationNotices::mailRefusal($user) !== null || NotificationMailGate::refusalOfGroups($choices, [KnowiiNotificationEmailGroup::Cohorts], $line->community_id) !== null) {
                return;
            }

            $now = CarbonImmutable::now();
            $moment = NotificationMailHistory::of($user->id, $now)->firstMoment($now, $choices);
            $mail = new CohortNews($user, $line);
            $moment->greaterThan($now) ? Mail::to($user)->later($moment, $mail) : Mail::to($user)->queue($mail);
            MailDelivery::query()->where('cuid', $mail->deliveryCuid)->first()?->items()->create(['notification_id' => $line->id, 'through_item_id' => $line->cohort_id]);
        });
    }

    /**
     * Whether an email about this line has something to say now: nobody saw the line, it is still true, and the instance has cohorts
     */
    public static function waits(Notification $line): bool
    {
        if (! Features::exists(KnowiiFeature::Cohorts)) {
            return false;
        }
        // needingYou: a host keeps the place, and the person is in the cohort
        $stored = Notification::query()->whereKey($line->id)->whereIn('kind', self::MAILED)->whereNull('seen_at')->whereNull('read_at')->needingYou()->with('cohort')->first();

        return $stored?->cohort !== null && match ($stored->kind) {
            KnowiiNotificationKind::CohortPlace => $stored->cohort->state === KnowiiCohortState::Open && ! $stored->cohort->hasEnded(),
            default => CohortHost::query()->where('cohort_id', $stored->cohort_id)->where('user_id', $stored->cohort_host_id)->exists(),
        };
    }

    /**
     * Whether the settings of this person have the switch of these emails: they are in a cohort, or a place was kept for them. Nobody else reads
     * that there is such an email, and a place in a draft is nothing that they know of
     */
    public static function concern(User $user): bool
    {
        return Features::exists(KnowiiFeature::Cohorts)
            && (CohortPlace::query()->where('user_id', $user->id)->whereRelation('cohort', 'state', '!=', KnowiiCohortState::Draft)->exists() || CohortMember::query()->where('user_id', $user->id)->exists());
    }

    /**
     * The whole line [W]. Null for another kind. A name can have another direction than the sentence
     */
    public static function ofLine(Notification $line): ?string
    {
        $cohort = $line->cohort;
        if ($cohort === null) {
            return null;
        }
        $title = "\u{2068}{$cohort->title}\u{2069}";
        if ($line->kind === KnowiiNotificationKind::CohortHost) {
            $name = $line->cohortHost === null ? 'A person who is gone' : "\u{2068}{$line->cohortHost->name}\u{2069}";

            return match (true) {
                ! $cohort->hosts->contains('id', $line->cohort_host_id) => "{$name} was a host of {$title}",
                $cohort->isOverForItsHosts() => "{$name} is a host of {$title} now",
                default => "{$name} is a host of {$title} now, and sees which steps of its program you did",
            };
        }
        if ($line->kind === KnowiiNotificationKind::CohortTakenOut) {
            return "You are not in {$title} any more. Your program goes on";
        }

        return ($line->actor === null ? 'A host' : "\u{2068}{$line->actor->name}\u{2069}").($cohort->hasEnded() ? ' kept' : ' keeps')." a place for you in {$title}";
    }

    /**
     * What the client needs to open the line: the page of the cohort, or of its program for a person who was taken out
     *
     * @return array{program_slug?: string, cohort_slug?: string}
     */
    public static function targetOf(Notification $line): array
    {
        return match (true) {
            $line->cohort === null => [],
            $line->kind === KnowiiNotificationKind::CohortTakenOut => ['program_slug' => $line->cohort->program->slug],
            default => ['program_slug' => $line->cohort->program->slug, 'cohort_slug' => $line->cohort->slug],
        };
    }

    /**
     * One line and one email for each of these people. A line that is there stays as it is, whatever happened since: a thing that is done, taken
     * back and done again is one message. It is news again after the days in which the bell counts a line, and as many days after its email. The
     * caller holds the cohort
     *
     * @param  list<array{user_id: int, actor_id?: ?int, cohort_host_id?: int}>  $people
     * @param  array<int, CarbonInterface>  $since  By person: since when it is so. A line that says it already is no news again. None: since now
     */
    private static function once(Cohort $cohort, KnowiiNotificationKind $kind, string $which, array $people, array $since = []): void
    {
        $key = $kind->value.':'.$cohort->id.$which;
        $days = now()->subDays(Constants::NOTIFICATIONS_FOLD_DAYS);
        $lines = Notification::query()->where('cohort_id', $cohort->id)->where('dedupe_key', $key)->whereIn('user_id', array_column($people, 'user_id'))
            ->orderBy('id')->lockForUpdate()->get(['id', 'user_id', 'actor_id', 'created_at'])->keyBy('user_id');
        $old = $lines->filter(static fn (Notification $line): bool => $line->created_at->lessThan($days->min($since[$line->user_id] ?? now())));
        $mailed = MailDeliveryItem::query()->whereIn('notification_id', $old->modelKeys())
            ->whereRelation('mailDelivery', 'claimed_at', '>=', $days)->pluck('notification_id')->all();
        $over = $old->reject(static fn (Notification $line): bool => in_array($line->id, $mailed, true));
        Notification::query()->whereKey($over->modelKeys())->delete();

        $now = now();
        [$new, $there] = [[], []];
        foreach ($people as $person) {
            $line = $over->has($person['user_id']) ? null : $lines->get($person['user_id']);
            if ($line === null) {
                $new[] = ['cuid' => (new Cuid2(24))->toString(), 'community_id' => $cohort->community_id, 'kind' => $kind->value, 'cohort_id' => $cohort->id, 'dedupe_key' => $key, 'created_at' => $now, 'updated_at' => $now, ...$person];

                continue;
            }
            if (array_key_exists('actor_id', $person) && $line->actor_id !== $person['actor_id']) {
                // toBase: the date of the line orders the list
                Notification::query()->whereKey($line->id)->toBase()->update(['actor_id' => $person['actor_id']]);
            }
            $there[] = $line->id;
        }
        foreach (array_chunk($new, Constants::NOTIFICATIONS_FANOUT_CHUNK) as $some) {
            Notification::query()->insertOrIgnore($some);
            TellAboutCohort::dispatch(array_values(Notification::query()->whereIn('cuid', array_column($some, 'cuid'))->orderBy('id')->get(['id'])->map(static fn (Notification $line): int => $line->id)->all()));
        }
        foreach (array_chunk($there, Constants::NOTIFICATIONS_FANOUT_CHUNK) as $some) {
            TellAboutCohort::dispatch($some, false);
        }
    }
}
