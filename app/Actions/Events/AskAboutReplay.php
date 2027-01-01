<?php

namespace App\Actions\Events;

use App\Contracts\Events\AsksAboutReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Enums\KnowiiReplayAnswer;
use App\Events\Events\ReplayChanged;
use App\Exceptions\ConflictException;
use App\Models\Community;
use App\Models\Event;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Films\FilmMessages;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\ReplayRequests;
use App\Support\Rooms\OwnRecordings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * "I am in this replay and did not agree" (#1941, ADR 0104, point 11).
 *
 * The request and the message about it are in one transaction, so nobody waits for an answer to something that no one read. An answer counts
 * after the day too: both wait for each other, and then a person publishes the replay again. To delete the replay answers each request
 * (RemoveReplay).
 */
class AskAboutReplay implements AsksAboutReplays
{
    public const string NOTHING_TO_ASK_MESSAGE = 'There is no replay here that you can ask about.';

    public const string TOO_MANY_TODAY_MESSAGE = 'You sent '.ReplayRequests::PER_DAY.' requests in one day. Send the next one tomorrow.';

    public const string TOO_MANY_OPEN_MESSAGE = 'You wait for '.ReplayRequests::OPEN_IN_COMMUNITY.' answers in this community. Send the next request after one of them, or when the '.ReplayRequests::DAYS.' days of one are over. You can also write to the people who run this site.';

    public const string ANSWERED_MEANWHILE_MESSAGE = 'This request has an answer already, and nothing was changed.';

    public const string NO_FILM_YET_MESSAGE = 'You can answer once the film of this replay is there. Nothing was changed.';

    final public function ask(User $user, string $event, array $input): ReplayRequest
    {
        $found = Event::query()->where('cuid', $event)->first();
        if ($found === null || (OwnRecordings::of($user, $found)->takenOutAt === null && Gate::forUser($user)->denies('viewReplay', $found))) {
            throw (new ModelNotFoundException)->setModel(Event::class);
        }
        Log::info('Processing a request about the replay of an event', ['event' => $found->cuid]);
        /** @var array{at_ms?: ?int, sentence?: ?string} $validated */
        $validated = Validator::make($input, [
            'at_ms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:359999999'], // 99:59:59
            'sentence' => ['sometimes', 'nullable', 'string', 'max:'.ReplayRequests::MAX_LENGTH],
        ])->validate();

        return DB::transaction(static function () use ($user, $found, $validated): ReplayRequest {
            // The account, the community, the event, as everybody else. The account also puts two requests of one person in order
            User::query()->whereKey($user->id)->lock('for no key update')->firstOrFail(['id']);
            Community::query()->whereKey($found->community_id)->lock('for key share')->firstOrFail(['id']);
            $locked = Event::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            $own = OwnRecordings::of($user, $locked);
            if ($own->request !== null && $own->request->answered_at === null) {
                return $own->request->setRelation('event', $locked);
            }
            throw_unless($own->canAsk, new ConflictException(self::NOTHING_TO_ASK_MESSAGE));
            $mine = ReplayRequest::query()->where('user_id', $user->id);
            throw_if($mine->clone()->where('created_at', '>', now()->subDay())->count() >= ReplayRequests::PER_DAY, new ConflictException(self::TOO_MANY_TODAY_MESSAGE));
            throw_if($mine->clone()->where('community_id', $locked->community_id)->whereNull('answered_at')->where('due_at', '>', now())->count() >= ReplayRequests::OPEN_IN_COMMUNITY, new ConflictException(self::TOO_MANY_OPEN_MESSAGE));
            $request = $locked->openReplayRequests()->create([
                'community_id' => $locked->community_id, 'user_id' => $user->id, 'replay' => (string) ReplayRequests::about($locked->replay),
                'at_ms' => $validated['at_ms'] ?? null, 'sentence' => $validated['sentence'] ?? null, 'due_at' => now()->addDays(ReplayRequests::DAYS),
            ]);
            FilmMessages::tellRequest($request->id);
            event(ReplayChanged::for($locked));

            return $request->setRelation('event', $locked);
        }, 3);
    }

    final public function answer(User $user, Event $event, string $request, array $input): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        $asked = ReplayRequest::query()->where('event_id', $event->id)->where('cuid', $request)->firstOrFail();
        Log::info('Processing the answer to a request about a replay', ['event' => $event->cuid]);
        [$out, $not] = [KnowiiReplayAnswer::TakenOut->value, KnowiiReplayAnswer::NotInIt->value];
        /** @var array{answer: string, person?: string, reason?: string} $validated */
        $validated = Validator::make($input, [
            'answer' => ['required', Rule::in([$out, $not])],
            'person' => ['required_if:answer,'.$out, 'prohibited_unless:answer,'.$out, 'string'],
            'reason' => ['required_if:answer,'.$not, 'prohibited_unless:answer,'.$not, 'string', 'max:'.ReplayRequests::MAX_LENGTH],
        ])->validate();
        self::assertOpen($asked, $event);
        // The minute can be late: the day goes first, so an answer after it publishes nothing by itself
        FilmsThatGo::takeOfflineOf($event);
        if (isset($validated['person'])) {
            return app(TakesPeopleOut::class)->takeOut($user, $event, $validated['person'], $asked);
        }

        DB::transaction(static function () use ($event, $asked, $validated): void {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            self::assertOpen($asked, $locked);
            ReplayRequests::close($asked, $locked, KnowiiReplayAnswer::NotInIt, $validated['reason'] ?? '');
        }, 3);
        event(ReplayChanged::for($event));

        return $event->refresh();
    }

    /**
     * @throws ConflictException Another person answered, the replay is not there any more, or its film is made now
     */
    public static function assertOpen(ReplayRequest $asked, Event $event): void
    {
        throw_if($asked->newQuery()->whereKey($asked->id)->whereNull('answered_at')->doesntExist(), new ConflictException(self::ANSWERED_MEANWHILE_MESSAGE));
        throw_unless(ReplayRequests::canAnswer($event->replay), new ConflictException(self::NO_FILM_YET_MESSAGE));
    }
}
