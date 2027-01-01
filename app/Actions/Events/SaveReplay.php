<?php

namespace App\Actions\Events;

use App\Constants;
use App\Contracts\Events\SavesReplays;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\FilmWork;
use App\Support\Films\ReplayRequests;
use App\Support\Removals\ApplyRemovals;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Save the replay of an event (#1936, ADR 0096): its link, whether the members have it, or "there is no replay". For the
 * people who run the event (EventPolicy::manageReplay).
 *
 * A new link is published unless the request says no. A change of a link keeps it as it is, published or not. A link, a
 * publication and "there is no replay" need a published event that is over. To take a replay back is possible at any time.
 * A film (#1937) is published once it is ready, so the person who publishes it can watch it first.
 * A film that could not be made is tried again when they ask for it (#1940), as long as its recording is there.
 * A link takes the place of a film that somebody went out of (#1941), before its last day and after it: this is the talk without them.
 * With `expected_version`, only the replay that the person saw is changed (ReplayChange).
 * The server never opens the link.
 */
class SaveReplay implements SavesReplays
{
    public const string TOO_EARLY_MESSAGE = 'Add the replay once the event is published and over.';

    public const string LINK_MISSING_MESSAGE = 'Add the link of the replay first.';

    public const string NOT_READY_MESSAGE = 'Publish the replay once its film is ready.';

    public const string REMOVE_FIRST_MESSAGE = 'Remove the replay first.';

    public const string NOTHING_TO_MAKE_MESSAGE = 'There is no replay to make again.';

    public const string NEVER_A_FILM_MESSAGE = 'This recording cannot become a replay.';

    public const string TAKEN_OUT_MESSAGE = 'A person took themselves out of this replay, and it cannot be made again without them. It cannot be published any more.';

    public const string NOT_RESTORED_MESSAGE = 'This site went back to a backup, and a step about this replay is not done. It cannot get a link or be published until that is done. Write to the people who run this site.';

    public const string ANSWER_FIRST_MESSAGE = 'A person says that they are in this replay and did not agree, and their time is over. Answer them first.';

    public const string NO_FILMS_HERE_MESSAGE = 'This server does not make replays at the moment.';

    final public function save(User $user, Event $event, array $input): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        Log::info('Processing request to save the replay of an event', ['event' => $event->cuid]);

        /** @var array{url?: string, published?: bool|int|string, state?: string, expected_version?: string} $validated */
        $validated = Validator::make($input, [
            'url' => ['sometimes', 'required', 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_EVENT_REPLAY_URL],
            'published' => ['sometimes', 'required', 'boolean'],
            // "There is no replay" and "Try again" go alone
            'state' => ['sometimes', 'required', Rule::in([KnowiiReplayState::None->value, KnowiiReplayState::Waiting->value]), 'prohibits:url,published'],
            ReplayChange::FIELD_EXPECTED_VERSION => ReplayChange::EXPECTED_VERSION_RULES,
        ])->validate();
        $url = $validated['url'] ?? null;
        $published = isset($validated['published']) ? filter_var($validated['published'], FILTER_VALIDATE_BOOLEAN) : null;
        $seen = $validated['expected_version'] ?? null;

        return match (true) {
            ($validated['state'] ?? null) === KnowiiReplayState::Waiting->value => self::tryAgain($user, $event, $seen),
            isset($validated['state']) => self::sayNone($user, $event, $seen),
            $url !== null => self::link($user, $event, $seen, $url, $published),
            $published === true => self::publish($user, $event, $seen),
            $published === false => self::takeBack($user, $event, $seen),
            default => $event,
        };
    }

    private static function sayNone(User $user, Event $event, ?string $seen): Event
    {
        return ReplayChange::of($user, $event, $seen, static function (Event $locked, ?Replay $replay): void {
            self::assertOver($locked, 'state');
            if ($replay !== null && $replay->state !== KnowiiReplayState::None) {
                throw new BusinessException(self::REMOVE_FIRST_MESSAGE);
            }
            if ($replay === null) {
                $locked->replay()->create(['community_id' => $locked->community_id, 'state' => KnowiiReplayState::None]);
            }
        });
    }

    /**
     * The film has its three tries again (FilmMaking). Not for a recording where nothing can be read, and not without its files
     */
    private static function tryAgain(User $user, Event $event, ?string $seen): Event
    {
        return ReplayChange::of($user, $event, $seen, static function (Event $locked, ?Replay $replay): void {
            if ($replay?->source !== KnowiiReplaySource::Recording || $replay->state !== KnowiiReplayState::Failed) {
                throw new BusinessException(self::NOTHING_TO_MAKE_MESSAGE);
            }
            if ($replay->failed_reason !== KnowiiFilmProblem::Broken || FilmWork::recordingsWithFiles($replay)->doesntExist()) {
                throw new BusinessException(self::NEVER_A_FILM_MESSAGE);
            }
            if (! FilmMaking::isOn()) {
                throw new BusinessException(self::NO_FILMS_HERE_MESSAGE);
            }
            $replay->update(FilmMaking::fromTheStart());
        });
    }

    private static function link(User $user, Event $event, ?string $seen, string $url, ?bool $published): Event
    {
        return ReplayChange::of($user, $event, $seen, static function (Event $locked, ?Replay $replay) use ($user, $url, $published): void {
            self::assertOver($locked, 'url');
            throw_if($replay !== null && ApplyRemovals::holds($replay), new ConflictException(self::NOT_RESTORED_MESSAGE));
            $isReplaced = $replay !== null && ($replay->goes_at !== null || $replay->failed_reason === KnowiiFilmProblem::TakenOut);
            if ($replay?->source !== null && $replay->source !== KnowiiReplaySource::Link && ! $isReplaced) {
                throw new BusinessException(self::REMOVE_FIRST_MESSAGE);
            }
            if ($isReplaced) {
                FilmsThatGo::letGo($replay);
            }
            // Another link is no answer (ReplayRequests::follow)
            throw_if($published === true && $replay?->source === KnowiiReplaySource::Link && ReplayRequests::isHeld($locked), new ConflictException(self::ANSWER_FIRST_MESSAGE));
            $isPublished = $published ?? ($isReplaced || $replay?->source === null || $replay->published_at !== null);
            $locked->replay()->updateOrCreate([], [
                'community_id' => $locked->community_id,
                ...$isReplaced ? [...FilmsThatGo::NO_FILM, 'recordings' => null, 'failed_reason' => null] : [],
                'source' => KnowiiReplaySource::Link,
                'url' => $url,
                'state' => KnowiiReplayState::Ready,
                ...self::publication($user, $replay, $isPublished),
            ]);
        });
    }

    private static function publish(User $user, Event $event, ?string $seen): Event
    {
        return ReplayChange::of($user, $event, $seen, static function (Event $locked, ?Replay $replay) use ($user): void {
            self::assertOver($locked, 'published');
            if ($replay?->source === null) {
                throw ValidationException::withMessages(['url' => self::LINK_MISSING_MESSAGE]);
            }
            if ($replay->state !== KnowiiReplayState::Ready) {
                throw ValidationException::withMessages(['published' => self::NOT_READY_MESSAGE]);
            }
            // The film still shows this person (#1941)
            throw_if($replay->taken_out_at !== null, new ConflictException(self::TAKEN_OUT_MESSAGE));
            throw_if(ReplayRequests::isHeld($locked), new ConflictException(self::ANSWER_FIRST_MESSAGE));
            throw_if(ApplyRemovals::holds($replay), new ConflictException(self::NOT_RESTORED_MESSAGE));
            $replay->update(self::publication($user, $replay, true));
        });
    }

    private static function takeBack(User $user, Event $event, ?string $seen): Event
    {
        return ReplayChange::of($user, $event, $seen, static function (Event $locked, ?Replay $replay) use ($user): void {
            $replay?->update(self::publication($user, $replay, false));
        });
    }

    /**
     * When the replay was published and by whom. A replay that is published keeps both
     *
     * @return array{published_at: ?\DateTimeInterface, published_by_id: ?int}
     */
    private static function publication(User $user, ?Replay $replay, bool $isPublished): array
    {
        return match (true) {
            ! $isPublished => ['published_at' => null, 'published_by_id' => null],
            $replay?->published_at !== null => ['published_at' => $replay->published_at, 'published_by_id' => $replay->published_by_id],
            default => ['published_at' => now(), 'published_by_id' => $user->id],
        };
    }

    /**
     * @throws ValidationException
     */
    private static function assertOver(Event $locked, string $field): void
    {
        if ($locked->state !== KnowiiEventState::Published || ! $locked->isPast()) {
            throw ValidationException::withMessages([$field => self::TOO_EARLY_MESSAGE]);
        }
    }
}
