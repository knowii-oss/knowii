<?php

namespace App\Http\Resources;

use App\Models\Cohort;
use App\Support\CohortNotice;
use App\Support\CohortSeat;
use Illuminate\Http\Request;

/**
 * A cohort of a program (#2062, ADR 0108). The dates are days of `time_zone`. CohortAccess::load() sets who reads it, and what it is for this
 * person (#2063). Its access group is in no answer, and the people are in no answer but the one of who may see them.
 *
 * WARNING: aligned with cohortSchema (cohort.schema.ts)
 *
 * @mixin Cohort
 */
class CohortResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Cohort $cohort */
        $cohort = $this->resource;
        $seat = $this->seat;
        $canEnter = $seat?->canEnter() === true;

        return [
            'cuid' => $this->cuid,
            'title' => $this->title,
            'slug' => $this->slug,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'entry_until' => $this->entry_until?->toDateString(),
            'time_zone' => $this->time_zone,
            'phase' => $this->phase()->value,
            'weeks' => $this->weeks(),
            // The week of today, while it runs
            'week' => $this->week(),
            'places' => $this->places,
            'places_left' => $this->places === null ? null : max(0, $this->places - ($seat->people ?? 0) - ($seat->kept ?? 0)),
            'hosts' => AuthorResource::collection($this->hosts),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'mine' => [
                'state' => $seat->state ?? CohortSeat::NONE,
                // The name of who keeps the place. It can be null: `state` says that a place is kept
                'kept_by' => $seat?->keptBy,
                'entered_at' => $seat?->enteredAt,
                'notice_at' => $seat?->noticeAt,
                'notice_version' => $seat?->noticeVersion,
                'can_enter' => $canEnter,
                'refusal' => $seat?->refusal === null ? null : ['reason' => $seat->refusal->value, 'message' => $seat->refusal->words()],
            ],
            // Before the yes: the text of now, with the word that the yes sends back. After it: the text that the person said yes to
            'notice' => match (true) {
                $canEnter => self::notice(CohortNotice::VERSION, CohortNotice::key($cohort)),
                $seat?->noticeVersion !== null => self::notice($seat->noticeVersion, null),
                default => null,
            },
            'people_count' => $this->when($this->readerRuns || $seat?->isIn() === true, $seat?->people),
            // For its hosts and the people who write the programs only
            'state' => $this->when($this->readerRuns, fn (): string => $this->state->value),
            'entry' => $this->when($this->readerRuns, fn (): string => $this->entry->value),
            'opened_at' => $this->when($this->readerRuns, fn () => $this->opened_at),
            'kept_count' => $this->when($this->readerRuns, $seat?->kept),
        ];
    }

    /**
     * @return array{version: int, key: ?string, title: string, lines: list<array{subject: string, text: string}>}
     */
    private static function notice(int $version, ?string $key): array
    {
        return ['version' => $version, 'key' => $key, 'title' => CohortNotice::TITLE, 'lines' => CohortNotice::lines($version)];
    }
}
