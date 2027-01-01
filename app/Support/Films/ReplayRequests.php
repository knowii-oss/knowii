<?php

namespace App\Support\Films;

use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiEventReplayState;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplayAnswer;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Jobs\WriteRemoval;
use App\Models\Event;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Removals\RemovalLine;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * "I am in this replay and did not agree" (#1941, ADR 0104, point 11): the rules of a request. Each writer has the row of the event locked.
 *
 * A request is about the replay of an event, and not about one film of it: it keeps its own day while the film is made again, or has its last
 * day (FilmsThatGo), or another link takes the place of a link. While the film is made, it has no answer (`canAnswer`). It ends with an answer, when a link takes the place of a film, and when no
 * replay is left.
 *
 * It is a claim and no proof. So the replay stays online for `DAYS`, goes offline then, and is never deleted for it. One person has one open
 * request for an event, none about a film where the answer was "not in it", `OPEN_IN_COMMUNITY` in one community whose days are not over, and
 * `PER_DAY` in a day. A request over its day does not count: people who never answer do not keep somebody from the next one.
 */
final class ReplayRequests
{
    public const int DAYS = 7;

    // Everybody who runs the event hears it this long before the end: the host can be away
    public const int REMINDER_DAYS = 2;

    public const int PER_DAY = 10;

    public const int OPEN_IN_COMMUNITY = 5;

    public const int MAX_LENGTH = 300;

    /**
     * What a request of now is about: this film, this link, or a film that is made (empty). Null: no replay is there, and none comes
     */
    public static function about(?Replay $replay): ?string
    {
        return match (true) {
            $replay?->source === null => null,
            $replay->path !== null => FilmResponse::version($replay),
            $replay->source === KnowiiReplaySource::Link => substr(hash('sha256', (string) $replay->url), 0, 16),
            $replay->state === KnowiiReplayState::Failed && $replay->failed_reason !== KnowiiFilmProblem::Broken => null,
            default => '',
        };
    }

    /**
     * A member who can watch the replay, or could until it was made again, and is not in its list. And a person who went out, whatever their
     * access is now. Whoever runs the event acts themselves
     *
     * @param  ?bool  $isOut  Null: they said yes to no recording of this event. False: a yes of theirs counts
     * @param  Collection<int, ReplayRequest>  $requests  All of theirs about this event
     */
    public static function mayAsk(User $user, Event $event, bool $isInFilm, ?bool $isOut, Collection $requests): bool
    {
        $about = self::about($event->replay);
        if ($about === null || $isInFilm || $requests->contains(static fn (ReplayRequest $one): bool => $one->answered_at === null || ($one->answer === KnowiiReplayAnswer::NotInIt && $one->replay === $about))) {
            return false;
        }
        $state = $event->replayState();
        $isWatched = $state === KnowiiEventReplayState::Published;
        $gate = Gate::forUser($user);

        return ($isOut === true
            // The members have it, or a film of this recording is there or comes: both are "not published" for this person
            ? $isWatched || $event->replay?->source === KnowiiReplaySource::Recording
            // A link is about something that this server never had, unless this person asked about what was there before it
            : (($isWatched && ($event->replay?->path !== null || $requests->isNotEmpty())) || ($state === KnowiiEventReplayState::Again && $isOut === null)) && $gate->allows('viewReplay', $event))
            && $gate->denies('manageReplay', $event);
    }

    /**
     * Whether somebody can answer now: about a film that is there, or a link. While the film is made, nobody can look who is in it. The days of
     * the request go on
     */
    public static function canAnswer(?Replay $replay): bool
    {
        return $replay === null || $replay->source === KnowiiReplaySource::Link || $replay->path !== null;
    }

    /**
     * Whether the days of a request are over without an answer: nobody publishes the replay before it, and no member has it
     */
    public static function isHeld(Event $event): bool
    {
        return $event->openReplayRequests()->where('due_at', '<=', now())->exists();
    }

    /**
     * The same as a part of another query, for Event::replay: each reader of the replay gets the answer with its row
     *
     * @param  literal-string  $event  The column with the event
     */
    public static function overOf(string $event): QueryBuilder
    {
        return ReplayRequest::query()->toBase()->selectRaw('true')->whereColumn('event_id', $event)->whereNull('answered_at')->where('due_at', '<=', now())->limit(1);
    }

    /**
     * What a change of the replay does with the open requests, in the transaction of this change. Nobody is asked again about another link in
     * the place of a link: the person waits for the same answer, until the same day
     */
    public static function follow(Event $locked, ?KnowiiReplaySource $sourceBefore): void
    {
        $isLinkForAFilm = $locked->replay?->source === KnowiiReplaySource::Link && $sourceBefore !== KnowiiReplaySource::Link;
        if ($isLinkForAFilm || self::about($locked->replay) === null) {
            $locked->openReplayRequests()->get()->each(static fn (ReplayRequest $request) => self::close($request, $locked, KnowiiReplayAnswer::Gone));
            // The row knows whether a request is over its day, and now none is
            $locked->unsetRelation('replay');
        }
    }

    public static function close(ReplayRequest $request, Event $locked, KnowiiReplayAnswer $answer, ?string $reason = null): void
    {
        $request->update([
            'answered_at' => now(), 'answer' => $answer, 'reason' => $reason, 'at_ms' => null, 'sentence' => null,
            // The same person does not ask twice about what this answer is about. The other answers are about something that is not there any more
            'replay' => $answer === KnowiiReplayAnswer::NotInIt ? (string) self::about($locked->replay) : '',
        ]);
        // After a restore the request is open again, and its day can be over. When the replay is gone, it closes by itself
        $answer === KnowiiReplayAnswer::Gone ? null : WriteRemoval::soon(RemovalLine::request($request->cuid, $answer));
        $locked->openReplayRequests()->doesntExist() ? app(PrunesNotifications::class)->forEventFilm($locked, FilmMessages::KEY_OF_REQUESTS) : null;
    }

    /**
     * Each minute: a film that waited and never comes ends the requests about it
     */
    public static function settle(): void
    {
        foreach (Event::query()->whereHas('openReplayRequests')->with('replay')->orderBy('id')->lazy()->filter(static fn (Event $event): bool => self::about($event->replay) === null) as $event) {
            rescue(static fn () => DB::transaction(static fn () => self::follow(Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail(), $event->replay?->source), 3));
        }
    }
}
