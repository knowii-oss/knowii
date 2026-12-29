<?php

namespace App\Actions\Search;

use App\Contracts\Search\BuildsSearch;
use App\Support\AdvisoryLocks;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchText;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class BuildSearch implements BuildsSearch
{
    /**
     * The accounts of one transaction
     */
    public const int PART = 100;

    /**
     * A part runs again after a deadlock with another write, at most this many times in all
     */
    private const int ATTEMPTS = 3;

    final public function build(): ?array
    {
        if (! self::lockRun()) {
            return null;
        }
        try {
            $written = self::buildMembers();
            $isComplete = ! self::membersToWrite()->exists();
            if ($isComplete && ! SearchBuilds::isComplete(SearchBuilds::MEMBERS)) {
                // The database counts the new words before a list asks for them, so that the first searches after a build are fast too. It
                // stops no read and no write, and it leaves the work to the automatic one when that one is there
                DB::statement('analyze (skip_locked) users (name_words)');
                DB::table('search_builds')->upsert(['part' => SearchBuilds::MEMBERS, 'version' => SearchText::VERSION, 'completed_at' => now()], ['part'], ['version', 'completed_at']);
            }
        } finally {
            DB::select('select pg_advisory_unlock(?, ?)', [AdvisoryLocks::SEARCH_BUILD, 0]);
        }
        if ($written > 0) {
            Log::info('Search words written', ['members' => $written, 'is_complete' => $isComplete]);
        }

        return ['written' => $written, 'isComplete' => $isComplete];
    }

    /**
     * The words of the names that are missing or old, from the newest account back. The next part starts below the last account of
     * this one, so a run reads each account once
     */
    private static function buildMembers(): int
    {
        $written = 0;
        $below = null;
        do {
            $ids = DB::transaction(static fn (): array => self::writeMembers($below), self::ATTEMPTS);
            $written += count($ids);
            $below = $ids === [] ? null : min($ids);
        } while ($below !== null);

        return $written;
    }

    /**
     * One part. The lock is the one of a change of the account: a comment or a sign-in of the person does not wait for it. The time
     * of the last change of the account stays
     *
     * @return list<int> The accounts of the part
     */
    private static function writeMembers(?int $below): array
    {
        $ids = $bindings = [];
        $accounts = self::membersToWrite()->when($below !== null, static fn (Builder $query) => $query->where('id', '<', $below))
            ->orderByDesc('id')->limit(self::PART)->lock('for no key update skip locked')->get(['id', 'username', 'name']);
        foreach ($accounts as $account) {
            /** @var object{id: int, username: string, name: string} $account */
            $ids[] = $account->id;
            array_push($bindings, $account->id, SearchText::nameVector($account->username, $account->name));
        }
        if ($ids !== []) {
            DB::update(
                'update users set name_words = made.words, name_words_version = ? from (values '.implode(', ', array_fill(0, count($ids), '(?::bigint, ?::tsvector)')).') made (id, words) where users.id = made.id',
                [SearchText::VERSION, ...$bindings],
            );
        }

        return $ids;
    }

    private static function membersToWrite(): Builder
    {
        return DB::table('users')->whereRaw('name_words_version is distinct from ?', [SearchText::VERSION]);
    }

    /**
     * One run at a time, by hand or by the scheduler: a session advisory lock, so a run that was killed holds nothing
     */
    private static function lockRun(): bool
    {
        $result = DB::selectOne('select pg_try_advisory_lock(?, ?) as locked', [AdvisoryLocks::SEARCH_BUILD, 0]);

        return is_object($result) && ($result->locked ?? false) === true;
    }
}
