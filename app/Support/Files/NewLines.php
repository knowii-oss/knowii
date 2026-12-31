<?php

namespace App\Support\Files;

use App\Exceptions\TechnicalException;
use App\Models\LooseFile;
use App\Support\AdvisoryLocks;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The lines of the files that one writer adds (#1943, ADR 0100). A new file is known before it is there: its line is committed before the
 * first byte, and it goes in the transaction that writes the row. What a writer that was killed left is for `storage:settle` (SettleFiles).
 *
 * Each line has a lock that belongs to the connection of its writer, so the lock ends with the process. A writer that is alive keeps its
 * files for as long as it takes.
 */
final class NewLines
{
    /**
     * From then on, `storage:settle` asks whether the writer is alive
     */
    public const int MINUTES = 60;

    /**
     * The key of the lock of a line: the line itself
     */
    public const string KEY = 'id % 2147483647';

    private const string LOCK = 'pg_try_advisory_lock('.AdvisoryLocks::NEW_FILE.', ('.self::KEY.')::int)';

    private const string UNLOCK = 'pg_advisory_unlock('.AdvisoryLocks::NEW_FILE.', ('.self::KEY.')::int)';

    private const string ADD = 'INSERT INTO loose_files (place, path, state, next_try_at, created_at) SELECT ?, path, ?, ?, ? FROM json_array_elements_text(?::json) AS paths (path) ORDER BY path COLLATE "C"
        ON CONFLICT (place, path) DO NOTHING RETURNING path, '.self::LOCK;

    /**
     * The lines in the state `new`, in the order of everybody (LooseFile::inOrder)
     */
    private const string OURS = 'id IN (SELECT id FROM loose_files WHERE state = ? AND place = ? AND path IN (SELECT json_array_elements_text(?::json)) ORDER BY path FOR UPDATE';

    /**
     * @var array<string, true> The files that have no row yet, by their path. A path that ends with "/" is the folder of one file
     */
    private array $paths = [];

    public function __construct(private readonly string $place) {}

    /**
     * The keys of the lines whose writer is alive, for `whereIn` and `whereNotIn` with KEY
     */
    public static function held(QueryBuilder $locks): QueryBuilder
    {
        return $locks->from('pg_locks')->selectRaw('objid::bigint')->where('locktype', 'advisory')
            ->whereRaw('database = (SELECT oid FROM pg_database WHERE datname = current_database()) AND classid::bigint = ?', [AdvisoryLocks::NEW_FILE]);
    }

    public function has(string $path): bool
    {
        return isset($this->paths[$path]);
    }

    /**
     * Somebody adds these files from now on
     *
     * @throws LogicException In a transaction: when the process stops, nobody would know the file
     * @throws TechnicalException When a line of before has one of these paths, for another writer or a delete: it goes first. A new name has
     *                            none, so this is only for the smaller versions of an image that has its row
     */
    public function add(string ...$paths): void
    {
        if ($paths === []) {
            return;
        }
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = app('db.transactions');
        if ($transactions->callbackApplicableTransactions()->isNotEmpty()) {
            throw new LogicException('A new file is known before the transaction of its row begins: ask FilePlaces outside it');
        }
        /** @var list<object{path: string}> $lines */
        $lines = DB::select(self::ADD, [$this->place, LooseFile::NEW, now()->addMinutes(self::MINUTES), now(), json_encode($paths, JSON_THROW_ON_ERROR)], false);
        $this->paths = [...$this->paths, ...array_fill_keys(self::among($paths, $lines), true)];
        if (count($lines) < count($paths)) {
            $this->giveUp();
            throw new TechnicalException("Another process writes or deletes {$paths[0]} at the place \"{$this->place}\". Try again in two hours.");
        }
    }

    /**
     * A row names the files now. Call it in the transaction of the row, after the last write: the lines have the last locks of everybody
     *
     * @throws TechnicalException Somebody took a file away in between, for example with its community: its row is refused
     */
    public function named(): void
    {
        $ended = $this->paths === [] ? 0 : DB::affectingStatement('DELETE FROM loose_files WHERE '.self::OURS.') RETURNING '.self::UNLOCK, $this->ours(array_keys($this->paths)));
        if ($ended !== count($this->paths)) {
            Log::warning('A new file went away before its row was there', ['place' => $this->place, 'path' => array_key_first($this->paths)]);
            throw new TechnicalException('We could not store the file. Try again.');
        }
    }

    /**
     * No row names these files: they go. When a row was written after all, there is no such line, and its file stays. A line that a lost
     * connection still holds waits for `storage:settle`. The error of the writer is the one that a person reads, so this one is for the log
     *
     * @param  ?string  $only  One of the files. Null: all of them
     */
    public function giveUp(?string $only = null): void
    {
        $paths = $only === null ? array_keys($this->paths) : [$only];
        $letGo = fn (): array => $paths === [] ? [] : DB::select('SELECT '.self::UNLOCK.' FROM loose_files WHERE place = ? AND path IN (SELECT json_array_elements_text(?::json))', array_slice($this->ours($paths), 1));
        rescue(function () use ($paths, $letGo): void {
            /** @var list<object{path: string}> $lines */
            $lines = $paths === [] ? [] : DB::select('UPDATE loose_files SET state = ?, next_try_at = ? WHERE '.self::OURS.' SKIP LOCKED) RETURNING path, '.self::UNLOCK, [LooseFile::GOING, now()->addMinute(), ...$this->ours($paths)]);
            if (count($lines) < count($paths)) {
                // The writer does not hold the other ones any more either, whoever has them
                $letGo();
            }
            LooseFiles::takeAfterCommit([$this->place => self::among($paths, $lines)]);
            // A process that goes on, as a worker of the queue, never keeps the lock of a line that it could not change
        }, static fn () => rescue($letGo, null, false));
        $this->paths = array_diff_key($this->paths, array_flip($paths));
    }

    /**
     * The ones of our paths that have such a line. The names stay the ones of the writer: the database only says which
     *
     * @param  array<string>  $paths
     * @param  list<object{path: string}>  $lines
     * @return list<string>
     */
    private static function among(array $paths, array $lines): array
    {
        $said = array_flip(array_column($lines, 'path'));

        return array_values(array_filter($paths, static fn (string $path): bool => isset($said[$path])));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function ours(array $paths): array
    {
        return [LooseFile::NEW, $this->place, json_encode($paths, JSON_THROW_ON_ERROR)];
    }
}
