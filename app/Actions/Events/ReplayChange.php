<?php

namespace App\Actions\Events;

use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\ConflictException;
use App\Jobs\TellThatAFilmIsGone;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmMessages;
use App\Support\Films\FilmResponse;
use App\Support\Films\ReplayRequests;
use App\Support\Rooms\OwnRecordings;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One change of the replay of an event (#1936), for SaveReplay and RemoveReplay, and for a film that is stored (FinishFilms). The change is
 * decided from the locked row of the event, as in UpdateEvent, AnswerEvent and the lines of the members (EventAnswerFanOut).
 *
 * A change can name the version that the person saw (`expected_version`, Event::replayVersion()). When the replay is another one
 * under the lock, nothing is saved, and the refusal (409) says what is there now.
 *
 * The live update of the space goes only when what the members read changes. Another change goes to the people who run the event, and
 * to nobody else (ReplayChanged). The members who answered Yes or Replay only are told when the
 * event has a published replay for the first time, once (`replay_notified_at`, #1482). The message about a film (#1940) goes with the
 * first change: somebody took care of it. Whoever went out of a film that could not be made again (#1941) is told when that film is gone,
 * whoever takes it away. The open requests of people who did not agree follow the change too (ReplayRequests::follow).
 */
final readonly class ReplayChange
{
    public const string FIELD_EXPECTED_VERSION = 'expected_version';

    /** @var list<string> */
    public const array EXPECTED_VERSION_RULES = ['sometimes', 'string', 'max:64'];

    public const string CHANGED_MEANWHILE = 'The replay was changed in another place, and nothing was saved.';

    /**
     * A film comes by itself (#1940): nobody changed it
     */
    public const string FILM_CAME_MEANWHILE = 'The replay changed meanwhile, and nothing was saved.';

    public const string NEXT_CHANGED_MEANWHILE = 'The new replay or the replay of now changed meanwhile, and nothing was saved. Look at both again.';

    /**
     * @param  bool  $isRead  The members read something else than before
     * @param  list<int>  $out  Who went out and whose page speaks of a replay that is gone now: only the team still had it, or it was made again
     */
    private function __construct(public Event $event, private bool $isRead, private bool $isChanged, private array $out) {}

    /**
     * @param  ?string  $expectedVersion  The version that the person saw; null: none was sent
     * @param  Closure(Event, ?Replay): void  $write  Gets the locked event and its replay of now
     * @param  bool  $isNext  The change is about the newer film (MakeNextReplay), and the version is the one of both
     *
     * @throws ConflictException
     */
    public static function of(User $user, Event $event, ?string $expectedVersion, Closure $write, bool $isNext = false): Event
    {
        $change = DB::transaction(static function () use ($user, $event, $expectedVersion, $write, $isNext): self {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== null && ! hash_equals($isNext ? $locked->nextReplayVersion() : $locked->replayVersion(), $expectedVersion)) {
                throw new ConflictException($isNext ? self::NEXT_CHANGED_MEANWHILE : self::whatIsThere($locked->replay));
            }
            $change = self::in($locked, $write, $user);
            $event->setRawAttributes($locked->getAttributes(), true);
            $event->setRelation('replay', $locked->replay)->setRelation('nextReplay', $locked->nextReplay);

            return $change;
        });
        $change->tell();

        return $event;
    }

    /**
     * The change itself, in the transaction of a caller that has locked this row of the event. After the commit the caller calls `tell`
     *
     * @param  Closure(Event, ?Replay): void  $write
     * @param  ?User  $user  Who made the change. Null: a film came by itself
     */
    public static function in(Event $locked, Closure $write, ?User $user = null): self
    {
        $before = self::whatMembersRead($locked);
        [$versionBefore, $bothBefore, $nextBefore] = [$locked->replayVersion(), $locked->nextReplayVersion(), [$locked->nextReplay?->id, $locked->nextReplay?->path]];
        [$filmBefore, $sourceBefore] = [$locked->replay?->path, $locked->replay?->source];
        $out = $locked->replay === null ? [] : OwnRecordings::goneFrom($locked->replay);
        $write($locked, $locked->replay);
        $locked->unsetRelation('replay')->unsetRelation('nextReplay');
        ReplayRequests::follow($locked, $sourceBefore);
        $out = $locked->replay?->path === $filmBefore ? [] : $out;
        if ($out !== []) {
            TellThatAFilmIsGone::dispatch($locked->id, $out, substr(hash('sha256', (string) $filmBefore), 0, 16));
        }
        if ($locked->replay === null && $sourceBefore === KnowiiReplaySource::Recording) {
            $out = OwnRecordings::outOfEvent($locked);
        }
        if ($locked->replay_notified_at === null && $locked->hasPublishedReplay()) {
            // The date of the event stays: nothing of the event itself changed, and its calendar file holds that date
            $locked->timestamps = false;
            $locked->update(['replay_notified_at' => now()]);
            // Queued with its mark, so there is no mark without its message
            app(Notifies::class)->notifyAnswers($locked, KnowiiEventNotice::Replay, $user?->id);
        }
        if ($locked->replayVersion() !== $versionBefore) {
            app(PrunesNotifications::class)->forEventFilm($locked);
        }
        if ([$locked->nextReplay?->id, $locked->nextReplay?->path] !== $nextBefore) {
            app(PrunesNotifications::class)->forEventFilm($locked, FilmMessages::KEY_OF_NEXT);
        }

        return new self($locked, self::whatMembersRead($locked) !== $before, $locked->nextReplayVersion() !== $bothBefore, $out);
    }

    public function tell(): void
    {
        // The space of a draft hears nothing: its replay is a matter of the people who run it
        if ($this->isRead && ! $this->event->isDraft()) {
            event(SpaceContentChanged::forEvent(SpaceContentChanged::EVENT_UPDATED, $this->event));
        } elseif ($this->isChanged) {
            event(ReplayChanged::for($this->event, $this->out));
        }
    }

    /**
     * The state of now in one sentence, for the person who saw another one
     */
    private static function whatIsThere(?Replay $replay): string
    {
        if ($replay?->source === KnowiiReplaySource::Recording && ($replay->published_at === null || $replay->state !== KnowiiReplayState::Ready)) {
            return self::FILM_CAME_MEANWHILE.' '.match (true) {
                // It shows somebody who went out (#1941)
                $replay->taken_out_at !== null => 'A person went out of it. It cannot be published any more, and it has a last day.',
                $replay->failed_reason === KnowiiFilmProblem::TakenOut => 'It is deleted now, because a person went out of it.',
                $replay->state === KnowiiReplayState::Ready => 'It is ready to check, and not published.',
                $replay->state === KnowiiReplayState::Failed => 'It could not be made.',
                default => 'We are making it.',
            };
        }

        return self::CHANGED_MEANWHILE.' '.match (true) {
            $replay === null => 'There is no replay yet.',
            $replay->state === KnowiiReplayState::None => 'It says now that there will be no replay.',
            $replay->published_at !== null => 'It is published now.',
            default => 'It is not published now.',
        };
    }

    /**
     * @return array{string, ?string, ?string, ?string, bool}
     */
    private static function whatMembersRead(Event $event): array
    {
        $replay = $event->publishedReplay();

        // From the day of a request on the members have it no more, and the pages that are open still show it until it is taken offline
        $isHeld = $event->replay?->published_at !== null && $event->replay->isHeld();

        return [$event->replayState()->value, $replay?->url, FilmResponse::version($replay), $replay?->published_at?->toJSON(), $isHeld];
    }
}
