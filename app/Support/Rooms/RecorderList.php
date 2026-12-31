<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\MediaServerException;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRejectedException;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

/**
 * Tells the recorder who may be stored (#1939, ADR 0101): the whole list, with a number.
 *
 * The order of one list: the number, then the answers, then the proofs, then the call. The number comes from a sequence of the
 * database, which never goes back. So a no that was written before the number was taken is in this list and in every later one, and the
 * recorder takes the highest number, in whatever order the calls arrive.
 *
 * A yes after a no is another yes, and the list of the no can still be on its way. So a list without this person goes before the first one
 * with the new yes: no track goes over a no.
 */
final class RecorderList
{
    /**
     * The most connections that the recorder takes (media/internal/api/api.go)
     */
    private const int MOST_PEOPLE = 200;

    /**
     * Write the proofs and give the recorder the list of now
     *
     * @return array{int, list<string>} The number of the list, and the accounts that are in it
     *
     * @throws RecorderException No answer, or a refusal: the caller asks isSettledBy()
     */
    public static function send(Recording $recording, RoomSession $session): array
    {
        $number = self::nextNumber();
        $allowed = self::allowed($recording, $session);
        $anew = self::withAnotherYes($recording, $allowed);
        if ($anew !== []) {
            try {
                // Its number is taken after the new yes was read, so an older list says nothing after it
                self::tell($recording, self::nextNumber(), array_filter($allowed, static fn (array $one): bool => ! in_array($one['person']->identity, $anew, true)));
            } catch (RecorderRejectedException $refusal) {
                // A newer list read the new yes too, and the same went before it
                throw_if($refusal->reason !== KnowiiRecorderRefusal::Newer, $refusal);
            }
            // A no can have come meanwhile
            $number = self::nextNumber();
            $allowed = self::allowed($recording, $session);
        }

        return [$number, self::tell($recording, $number, $allowed)];
    }

    /**
     * @param  int<1, max>  $number
     * @param  array<array{person: MediaPerson, answer: RoomAnswer}>  $allowed
     * @return list<string> The accounts that are in it
     *
     * @throws RecorderException
     */
    private static function tell(Recording $recording, int $number, array $allowed): array
    {
        $withProof = array_flip(self::prove($recording, $number, $allowed));
        $allowed = array_values(array_filter($allowed, static fn (array $one): bool => isset($withProof[$one['person']->identity])));
        app(Recorder::class)->people($recording->cuid, $number, array_map(static fn (array $one): RecordedPerson => new RecordedPerson(
            $one['person']->session,
            $one['person']->identity,
            microphone: true,
            camera: true,
            screens: $one['answer']->screen?->recording === $recording->cuid ? $one['answer']->screen->tracks() : [],
        ), $allowed));

        return array_map(static fn (array $one): string => $one['person']->identity, $allowed);
    }

    /**
     * The accounts whose yes is in no list of this recording yet, while another yes of them was
     *
     * @param  list<array{person: MediaPerson, answer: RoomAnswer}>  $allowed
     * @return list<string>
     */
    private static function withAnotherYes(Recording $recording, array $allowed): array
    {
        $known = [];
        $yeses = $allowed === [] ? [] : RecordingPerson::query()->where('recording_id', $recording->id)->join('users', 'users.id', '=', 'recording_people.user_id')
            ->whereIn('users.cuid', array_map(static fn (array $one): string => $one['person']->identity, $allowed))->get(['users.cuid', 'recording_people.agreed_at']);
        foreach ($yeses as $yes) {
            $known[$yes->cuid][] = $yes->agreed_at->getTimestampMs();
        }

        return array_values(array_filter(
            array_map(static fn (array $one): string => isset($known[$one['person']->identity]) && ! in_array($one['answer']->agreedAt?->getTimestampMs(), $known[$one['person']->identity], true) ? $one['person']->identity : '', $allowed),
            static fn (string $cuid): bool => $cuid !== '',
        ));
    }

    /**
     * Whether this refusal says that nobody without a yes is stored: a newer list counts, and its answers were read after the ones of
     * this one, or the recorder does not store this recording
     */
    public static function isSettledBy(RecorderException $exception): bool
    {
        return $exception instanceof RecorderRejectedException
            && in_array($exception->reason, [KnowiiRecorderRefusal::Newer, KnowiiRecorderRefusal::Ended, KnowiiRecorderRefusal::Unknown], true);
    }

    /**
     * Who is in the room now, as the media server says. Without an answer of it, the ones of the last time: a no counts then too
     *
     * @return list<MediaPerson>
     */
    private static function people(Recording $recording): array
    {
        $key = 'rooms:recorded:'.$recording->cuid;
        try {
            $people = array_values(array_filter(app(MediaServer::class)->people($recording->room_name), static fn (MediaPerson $person): bool => ! $person->isHidden && $person->place !== ''));
        } catch (MediaServerException) {
            $stored = Cache::get($key);
            $people = [];
            foreach (is_array($stored) ? $stored : [] as $one) {
                if (is_array($one) && is_string($one[0] ?? null) && is_string($one[1] ?? null) && is_string($one[2] ?? null)) {
                    $people[] = new MediaPerson($one[0], $one[1], $recording->created_at?->toImmutable() ?? now()->toImmutable(), [], place: $one[2]);
                }
            }

            return $people;
        }
        Cache::put($key, array_map(static fn (MediaPerson $person): array => [$person->identity, $person->session, $person->place], $people), RoomNote::MINUTES * 60);

        return $people;
    }

    /**
     * The connections with a yes of their own place, to the notice of today. A session that is over has none: a yes that was on its way at
     * its end counts for nothing
     *
     * @return list<array{person: MediaPerson, answer: RoomAnswer}>
     */
    private static function allowed(Recording $recording, RoomSession $session): array
    {
        if (! RoomSession::query()->open()->whereKey($session->id)->exists()) {
            return [];
        }
        $people = self::people($recording);
        $answers = RoomAnswers::ofAll($session, array_column($people, 'identity'));
        // Whoever the host removed, whatever they say at the same moment
        $removed = User::query()->whereIn('id', RoomSessionRemoval::query()->where('room_session_id', $session->id)->select('user_id'))->pluck('cuid')->all();
        $allowed = [];
        foreach ($people as $person) {
            $answer = ($answers[$person->identity] ?? null)?->for($person->place);
            if ($answer?->mayBeRecorded() === true && ! in_array($person->identity, $removed, true)) {
                $allowed[] = ['person' => $person, 'answer' => $answer];
            }
        }

        return array_slice($allowed, 0, self::MOST_PEOPLE);
    }

    /**
     * One row for each yes, with the first and the last list that held it. A yes that was taken back never comes again: the next one is
     * another row. So the person had said yes for every list between the two. An account that is gone gets none, and is in no list
     *
     * @param  array<array{person: MediaPerson, answer: RoomAnswer}>  $allowed
     * @return list<string> The accounts with a proof
     */
    private static function prove(Recording $recording, int $number, array $allowed): array
    {
        $proven = [];
        foreach ($allowed as ['person' => $person, 'answer' => $answer]) {
            $written = DB::affectingStatement(
                'INSERT INTO recording_people (cuid, community_id, recording_id, user_id, agreed_at, notice_version, first_list, last_list, created_at, updated_at) '
                .'SELECT ?, recordings.community_id, recordings.id, users.id, ?, ?, ?::bigint, ?::bigint, ?, ? FROM recordings CROSS JOIN users WHERE recordings.id = ? AND users.cuid = ? '
                .'ON CONFLICT (recording_id, user_id, agreed_at, notice_version) DO UPDATE SET first_list = LEAST(recording_people.first_list, excluded.first_list), last_list = GREATEST(recording_people.last_list, excluded.last_list), updated_at = excluded.updated_at',
                [(new Cuid2)->toString(), $answer->agreedAt?->format('Y-m-d H:i:s.v'), $answer->notice, $number, $number, now(), now(), $recording->id, $person->identity],
            );
            if ($written === 1) {
                $proven[] = $person->identity;
            }
        }

        return $proven;
    }

    /**
     * The proofs of a recording: for which lists each account had said yes. Not a yes from before the person was taken out of the event
     * (#1941). The list that holds it can be written after that moment, so the time of the yes decides, and not only the mark of its row
     *
     * @return array<string, list<array{int, int}>> By the account, the first and the last list of each yes
     */
    public static function proofsOf(Recording $recording): array
    {
        $proofs = [];
        /** @var list<object{cuid: string, first_list: int, last_list: int}> $rows */
        $rows = DB::select('SELECT users.cuid, first_list, last_list FROM recording_people JOIN users ON users.id = recording_people.user_id WHERE recording_id = ? AND first_list > 0 '
            .'AND NOT EXISTS (SELECT 1 FROM recording_people AS out JOIN recordings ON recordings.id = out.recording_id WHERE recordings.event_id = ? AND out.user_id = users.id AND out.taken_out_at >= recording_people.agreed_at) '
            .'ORDER BY recording_people.id', [$recording->id, $recording->event_id]);
        foreach ($rows as $row) {
            $proofs[$row->cuid][] = [$row->first_list, $row->last_list];
        }

        return $proofs;
    }

    /**
     * Whether this account had said yes for this list
     *
     * @param  array<string, list<array{int, int}>>  $proofs
     */
    public static function isProven(array $proofs, string $cuid, int $list): bool
    {
        return array_any($proofs[$cuid] ?? [], static fn (array $yes): bool => $yes[0] <= $list && $list <= $yes[1]);
    }

    /**
     * @return positive-int
     */
    public static function nextNumber(): int
    {
        /** @var object{number: positive-int} $row */
        $row = DB::selectOne("SELECT nextval('recording_list_numbers') AS number");

        return $row->number;
    }
}
