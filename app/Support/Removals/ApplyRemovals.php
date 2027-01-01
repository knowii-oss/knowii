<?php

namespace App\Support\Removals;

use App\Actions\Events\RemoveReplay;
use App\Actions\Events\ReplayChange;
use App\Actions\Fortify\CreateNewUser;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiRemoval;
use App\Enums\KnowiiReplayAnswer;
use App\Enums\KnowiiReplaysOfAccount;
use App\Models\Community;
use App\Models\Event;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Films\ReplayRequests;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Visus\Cuid2\Cuid2;

/**
 * After a restore, what people deleted or took out since the backup is there again (#1941, ADR 0104, point 14). This does each line of the list
 * once more (RemovalList), in the order of the time, with the same code as on that day. It runs at every start before the site opens, and it
 * finds nothing to do when no older database came back.
 *
 * A line that fails does not hold the others, nor the start. The replay that it is about is offline then, nobody publishes it before the line is
 * done (`holds`), and `app:health` names the line.
 */
final class ApplyRemovals
{
    /**
     * The address of the owner of a community that nobody can say the owner of (`deleteAccount`). Nobody can get an email there
     */
    private const string NOBODY = '@nobody.invalid';

    /**
     * @return array{done: int, failed: int, broken: int, isSafe: bool} `isSafe`: no replay is online that must be offline, as far as the files say
     */
    public static function run(): array
    {
        [$lines, $broken] = RemovalList::read();
        $result = ['done' => 0, 'failed' => 0, 'broken' => count($broken), 'isSafe' => ! RemovalList::isClosed()];
        foreach ($lines as $line) {
            try {
                if (self::isOpen($line)) {
                    self::apply($line);
                    $result['done']++;
                }
            } catch (Throwable $e) {
                // Another start did it at the same moment
                if (rescue(static fn (): bool => ! self::isOpen($line), false, false)) {
                    continue;
                }
                report($e);
                // No log line says who went out of what
                Log::error('A line of the list of removals could not be done', ['kind' => $line->kind->value, 'id' => $line->event === '' ? $line->id : $line->event]);
                $result['failed']++;
                $result['isSafe'] = rescue(static fn (): bool => self::takeOffline($line), false) && $result['isSafe'];
            }
        }
        // The operator said whose the last community of such an account is
        rescue(static fn () => User::query()->where('email', 'like', '%'.self::NOBODY)->whereNull(['password', 'email_verified_at'])->whereDoesntHave('ownedCommunities', self::shared(...))->get()
            ->each(static fn (User $nobody) => app(DeletesAccounts::class)->delete($nobody)));

        return $result;
    }

    /**
     * What an operator has to do, for `app:health`. Null: nothing
     */
    public static function problem(): ?string
    {
        [$lines, $broken] = RemovalList::read();
        $open = array_values(array_filter($lines, self::isOpen(...)));
        $back = self::communitiesThatCameBack($lines);
        $communities = self::shared(Community::query()->whereRelation('owner', 'email', 'like', '%'.self::NOBODY)->whereNotIn('cuid', $back)->orderBy('id'))->get(['cuid'])->map(static fn (Community $community): string => $community->cuid)->all();
        $problems = array_filter([
            RemovalList::problem(),
            $broken === [] ? null : 'Files of the list of removals that cannot be read: '.count($broken).", for example {$broken[0]}. What to do is in SELF_HOSTING.md, \"What stays deleted after a restore\". When you only delete such a file, what it is about can come back with a restore.",
            $open === [] ? null : 'Lines of the list of removals that are not done: '.count($open).", for example {$open[0]->name()}. Run: php artisan removals:apply",
            $communities === [] ? null : 'The owner of these communities deleted their account, and had given them to somebody or deleted them before: '.implode(', ', $communities).'. Say whose they are (SELF_HOSTING.md, "What stays deleted after a restore").',
            $back === [] ? null : 'These communities were deleted with the account of their last owner, and they are there again with an owner of before: '.implode(', ', $back).'. Delete them, or keep them (SELF_HOSTING.md, "What stays deleted after a restore").',
        ]);

        return $problems === [] ? null : implode(' ', $problems);
    }

    /**
     * The lines whose matter is there again, for a look before `run`
     *
     * @return list<RemovalLine>
     */
    public static function open(): array
    {
        return array_values(array_filter(RemovalList::read()[0], self::isOpen(...)));
    }

    /**
     * Whether what this line is about is there again. A yes that the list of the recorder wrote after the mark of this person counts for nothing
     * (RecorderList::proofsOf), so it is no reason to do the line again, or to write none
     */
    public static function isOpen(RemovalLine $line): bool
    {
        return match ($line->kind) {
            KnowiiRemoval::Account => User::query()->where('cuid', $line->id)->exists(),
            KnowiiRemoval::Person => RecordingPerson::query()->whereNull('taken_out_at')->where('agreed_at', '<=', $line->at->format('Y-m-d H:i:s.v'))
                ->whereIn('user_id', User::query()->where('cuid', $line->id)->select('id'))->whereRelation('recording.event', 'cuid', $line->event)
                ->whereRaw('NOT EXISTS (SELECT 1 FROM recording_people AS out JOIN recordings ON recordings.id = out.recording_id JOIN events ON events.id = recordings.event_id WHERE events.cuid = ? AND out.user_id = recording_people.user_id AND out.taken_out_at >= recording_people.agreed_at)', [$line->event])->exists(),
            KnowiiRemoval::Replay => Replay::query()->where('cuid', $line->id)->exists(),
            KnowiiRemoval::Request => ReplayRequest::query()->where('cuid', $line->id)->whereNull('answered_at')->exists(),
        };
    }

    /**
     * Whether a line about this replay, its event or a person in it is not done. A person who chose to stay in it holds nothing
     */
    public static function holds(Replay $replay): bool
    {
        $people = User::query()->whereIn('id', $replay->people()->select('user_id'))->get(['cuid'])->map(static fn (User $user): string => $user->cuid)->all();
        $names = ["replay-{$replay->cuid}", "person-[a-z0-9]+-{$replay->event->cuid}-[0-9]+", ...array_map(static fn (string $person): string => "account-{$person}", $people)];

        return array_any(RemovalList::read('/^(?:'.implode('|', $names).')\.json$/D')[0], static fn (RemovalLine $line): bool => $line->replays !== KnowiiReplaysOfAccount::Leave && self::isOpen($line));
    }

    private static function apply(RemovalLine $line): void
    {
        match ($line->kind) {
            KnowiiRemoval::Account => self::deleteAccount($line),
            KnowiiRemoval::Person => app(TakesPeopleOut::class)->takeOutAgain(User::query()->where('cuid', $line->id)->firstOrFail(), Event::query()->where('cuid', $line->event)->firstOrFail(), $line->at, $line->isByTeam),
            KnowiiRemoval::Replay => self::removeReplay($line),
            KnowiiRemoval::Request => self::answer($line),
        };
    }

    /**
     * The account goes as on that day, with its texts or without them. Nobody was asked about replays when there was none: what shows the
     * person now was gone by then, so they go out of it.
     *
     * A shared community that did not go with the account had another owner by then, or was deleted before. The list cannot say which, and the
     * account does not wait for it: an owner without a name and without a sign-in keeps the community until the operator says it.
     */
    private static function deleteAccount(RemovalLine $line): void
    {
        DB::transaction(static function () use ($line): void {
            $user = User::query()->where('cuid', $line->id)->lockForUpdate()->firstOrFail();
            $others = self::shared(Community::query()->where('owner_id', $user->id))->whereNotIn('cuid', $line->communities);
            if ($others->exists()) {
                $nobody = app(CreateNewUser::class)->createAccount('Deleted member', (new Cuid2)->toString().self::NOBODY, null);
                $others->update(['owner_id' => $nobody->id]);
            }
            app(DeletesAccounts::class)->delete($user, ['delete_content' => $line->isWithContent, 'replays' => ($line->replays ?? KnowiiReplaysOfAccount::TakeOut)->value]);
        });
    }

    /**
     * The communities that went with an account whose line is done, and that are there: the older database has them with somebody who owned them
     * before that account. The list deletes nothing of another owner, so the operator does it, or keeps them (`RemovalList::keepsCommunity`)
     *
     * @param  list<RemovalLine>  $lines
     * @return list<string>
     */
    private static function communitiesThatCameBack(array $lines): array
    {
        $owners = [];
        foreach ($lines as $line) {
            foreach ($line->communities as $community) {
                $owners[$community] = $line->id;
            }
        }
        $accounts = User::query()->whereIn('cuid', array_unique(array_values($owners)))->get(['cuid'])->map(static fn (User $user): string => $user->cuid)->all();
        $there = Community::query()->whereIn('cuid', array_keys(array_diff($owners, $accounts)))->orderBy('id')->get(['cuid'])->map(static fn (Community $community): string => $community->cuid)->all();

        return array_values(array_filter($there, static fn (string $community): bool => ! RemovalList::keepsCommunity($community)));
    }

    private static function removeReplay(RemovalLine $line): void
    {
        $eventId = Replay::query()->where('cuid', $line->id)->firstOrFail()->event_id;
        DB::transaction(static fn (): ReplayChange => ReplayChange::in(
            Event::query()->whereKey($eventId)->lockForUpdate()->firstOrFail(),
            static fn (Event $locked, ?Replay $replay) => $replay?->cuid === $line->id ? RemoveReplay::letGo($locked, $replay) : null,
        ))->tell();
    }

    /**
     * The list has no reason: the host wrote it in their own words
     */
    private static function answer(RemovalLine $line): void
    {
        DB::transaction(static function () use ($line): void {
            $request = ReplayRequest::query()->where('cuid', $line->id)->firstOrFail();
            $locked = Event::query()->whereKey($request->event_id)->lockForUpdate()->firstOrFail();
            ReplayRequests::close($request, $locked, $line->answer ?? KnowiiReplayAnswer::Gone);
        });
    }

    /**
     * Nobody watches what a line is about while it is not done. A request without its answer has a day of its own (FilmsThatGo)
     */
    private static function takeOffline(RemovalLine $line): bool
    {
        if ($line->kind === KnowiiRemoval::Request || $line->replays === KnowiiReplaysOfAccount::Leave) {
            return true;
        }
        $shown = match ($line->kind) {
            KnowiiRemoval::Account => Replay::query()->whereHas('people', static fn (Builder $people): Builder => $people->whereIn('user_id', User::query()->where('cuid', $line->id)->select('id'))),
            KnowiiRemoval::Person => Replay::query()->whereRelation('event', 'cuid', $line->event),
            default => Replay::query()->where('cuid', $line->id),
        };
        $shown->whereNotNull('published_at')->update(['published_at' => null, 'published_by_id' => null]);

        return true;
    }

    /**
     * @param  Builder<Community>  $communities
     * @return Builder<Community>
     */
    private static function shared(Builder $communities): Builder
    {
        return $communities->where('visibility', '!=', KnowiiCommunityVisibility::Personal->value);
    }
}
