<?php

namespace App\Support\Search;

use App\Exceptions\BusinessException;
use App\Exceptions\SearchQueryException;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * The time of a search (#123, ADR 0099), in one place for the routes and for the page. The time is a part of the answer, so:
 * - an answer leaves at the next step of 100 ms, the same for each kind, each reader and each refusal;
 * - the server stops a search after 2 seconds, with the same words for each reader.
 *
 * The reach, the lists and the extracts are inside it. Nothing after it may depend on a text that the reader cannot open.
 */
final class SearchTime
{
    public const int STEP_MS = 100;

    public const int MOST_MS = 2000;

    /**
     * With less time than this, an extract is a simple one (SearchExtract::ofStart): a result with a simple extract is worth more than a refusal
     */
    public const int LITTLE_MS = 500;

    public const string TOO_SLOW = 'This search takes too long. Add a word.';

    /**
     * The state of PostgreSQL for a statement that ran out of time
     */
    private const string CANCELED = '57014';

    private function __construct(private readonly int $startedAt) {}

    /**
     * Runs a whole search. It waits after the end of its transaction, so a wait holds nothing in the database
     *
     * @template TReturn
     *
     * @param  Closure(self): TReturn  $search
     * @return TReturn
     *
     * @throws BusinessException The search took too long
     */
    public static function keep(Closure $search)
    {
        $time = new self((int) hrtime(true));
        try {
            return DB::transaction(static function () use ($search, $time) {
                $before = DB::scalar("select current_setting('statement_timeout')");
                // To prepare a fast way takes the database longer than the search itself
                DB::statement('set local jit = off');
                $time->limitTheNext();
                $found = $search($time);
                DB::select("select set_config('statement_timeout', ?, true)", [$before]);

                return $found;
            });
        } catch (QueryException $e) {
            // Without the query: its values are the words of the question, and the log would keep them (design, section 9)
            throw $e->getCode() === self::CANCELED ? self::tooSlow() : SearchQueryException::without($e);
        } finally {
            $time->waitForTheStep();
        }
    }

    /**
     * The statements from here on get the time that is left. A search with several long statements calls it before each of them
     *
     * @throws BusinessException No time is left
     */
    public function limitTheNext(): void
    {
        DB::select("select set_config('statement_timeout', ?, true)", [(string) $this->leftMs()]);
    }

    /**
     * The milliseconds that are left. The work of PHP asks it too, for each extract
     *
     * @throws BusinessException No time is left
     */
    public function leftMs(): int
    {
        $left = self::MOST_MS - (int) $this->spentMs();

        return $left < 1 ? throw self::tooSlow() : $left;
    }

    /**
     * Whether only a little time is left: the rest of the work takes its short way
     */
    public function isShort(): bool
    {
        return $this->spentMs() > self::MOST_MS - self::LITTLE_MS;
    }

    private static function tooSlow(): BusinessException
    {
        return new BusinessException(self::TOO_SLOW, 0, null, ['query' => [self::TOO_SLOW]]);
    }

    private function waitForTheStep(): void
    {
        $spent = $this->spentMs();
        Sleep::usleep((int) round((ceil($spent / self::STEP_MS) * self::STEP_MS - $spent) * 1000));
    }

    private function spentMs(): float
    {
        return ((int) hrtime(true) - $this->startedAt) / 1_000_000;
    }
}
