<?php

namespace App\Support;

use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\MailDelivery;
use Carbon\CarbonImmutable;

/**
 * The moments of the notification emails that one account got, or can have got, in the last 7 days (#1393, ADR 0084): the ones
 * by the rhythm, the weekly summaries, the ones about new reports (#1480), the others. Account mail has another kind, so it is not in it. The gate and the planner
 * read it, so they always agree.
 */
final readonly class NotificationMailHistory
{
    /**
     * @param  list<CarbonImmutable>  $rhythm
     * @param  list<CarbonImmutable>  $summaries
     * @param  list<CarbonImmutable>  $others
     * @param  list<CarbonImmutable>  $reports
     */
    public function __construct(public array $rhythm = [], public array $summaries = [], public array $others = [], public array $reports = []) {}

    /**
     * @param  string|null  $deliveryCuid  the row of an email that never counts against itself
     */
    public static function of(int $userId, CarbonImmutable $now, ?string $deliveryCuid = null): self
    {
        return self::ofMany([$userId], $now, $deliveryCuid)[$userId] ?? new self;
    }

    /**
     * The history of the accounts that have one, by account, with one query
     *
     * @param  list<int>  $userIds
     * @return array<int, self>
     */
    public static function ofMany(array $userIds, CarbonImmutable $now, ?string $deliveryCuid = null): array
    {
        $rows = MailDelivery::query()
            ->whereIn('user_id', $userIds)
            ->where('claimed_at', '>', NotificationMailBudget::windowStart($now))
            ->whereIn('status', NotificationMailGate::COUNTED)
            ->whereIn('kind', [...array_map(KnowiiMailKind::ofGroup(...), KnowiiNotificationEmailGroup::cases()), KnowiiMailKind::NewReport, KnowiiMailKind::AccessEndsSoon])
            ->when($deliveryCuid !== null, static fn ($query) => $query->where('cuid', '<>', $deliveryCuid))
            ->get(['user_id', 'kind', 'claimed_at']);

        $rhythmKinds = array_map(KnowiiMailKind::ofGroup(...), NotificationMailChoices::RHYTHM_GROUPS);
        $moments = [];
        foreach ($rows as $row) {
            if ($row->claimed_at === null || $row->user_id === null) {
                continue;
            }
            $list = match (true) {
                in_array($row->kind, $rhythmKinds, true) => 'rhythm',
                $row->kind === KnowiiMailKind::WeeklySummary => 'summaries',
                $row->kind === KnowiiMailKind::NewReport => 'reports',
                default => 'others',
            };
            $moments[$row->user_id][$list][] = $row->claimed_at->toImmutable();
        }

        return array_map(static fn (array $lists): self => new self($lists['rhythm'] ?? [], $lists['summaries'] ?? [], $lists['others'] ?? [], $lists['reports'] ?? []), $moments);
    }

    /**
     * The first moment from this one with a place in the weekly budget
     */
    public function budgetFrom(CarbonImmutable $moment, bool $isSummary): CarbonImmutable
    {
        return NotificationMailBudget::next($moment, $isSummary, $this->summaries, [...$this->rhythm, ...$this->others, ...$this->reports]);
    }

    /**
     * Now, or the first later moment after the pause and the quiet hours with a place in the weekly budget, for an email that has
     * no rhythm: each rule can move the moment into the time of another one
     */
    public function firstMoment(CarbonImmutable $moment, NotificationMailChoices $choices): CarbonImmutable
    {
        do {
            $before = $moment;
            if ($choices->pausedUntil !== null && $choices->pausedUntil->greaterThan($moment)) {
                $moment = $choices->pausedUntil;
            }
            $moment = $this->budgetFrom(NotificationMailRhythm::afterQuietHours($moment, $choices), false);
        } while (! $moment->equalTo($before));

        return $moment;
    }

    /**
     * When the email about what waits goes: the rhythm and the weekly budget together. Now, later, or null for never
     */
    public function nextMoment(CarbonImmutable $waitingSince, CarbonImmutable $now, NotificationMailChoices $choices): ?CarbonImmutable
    {
        $moment = NotificationMailRhythm::next($waitingSince, $now, $choices, $this->rhythm);
        while ($moment !== null) {
            // A place in the week can come at night: the rule of the day and of the quiet hours looks at that moment again
            $place = $this->budgetFrom($moment, false);
            if ($place->equalTo($moment)) {
                return $moment;
            }
            $moment = NotificationMailRhythm::allowedFrom($place, $choices, $this->rhythm);
        }

        return null;
    }

    /**
     * The same history with an email that goes at this moment
     */
    public function withRhythmMail(CarbonImmutable $moment): self
    {
        return new self([...$this->rhythm, $moment], $this->summaries, $this->others, $this->reports);
    }
}
