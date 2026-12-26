<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * A query on the progress of a person that failed (#1864, ADR 0085, point 12): without its SQL, its values and the details of
 * the database, which name the person and the page. The code and the name of a constraint stay. So no log line, no error report and no failed job has them.
 */
final class ProgressQueryException extends QueryException
{
    private const string TABLES = '/program_enrolments|program_marks|lesson_progress/';

    private const string DEADLOCK = 'deadlock detected';

    /**
     * Whether the query, or what the database says about it, names a table of the progress. A delete of a page does too
     */
    public static function isAbout(QueryException $error): bool
    {
        return preg_match(self::TABLES, $error->getMessage()) === 1;
    }

    public static function without(QueryException $error): self
    {
        $code = (string) $error->getCode();
        // The words are the ones of the database: a transaction reads them to start again after a deadlock
        $said = $error->getPrevious()?->getMessage() ?? '';
        $cause = new PDOException('SQLSTATE['.$code.']'.match (true) {
            str_contains($said, self::DEADLOCK) => ': '.self::DEADLOCK,
            // Its name is in our migrations, and says what was wrong
            preg_match('/ constraint "([a-z0-9_]+)"/', $said, $constraint) === 1 => ': violates the constraint "'.$constraint[1].'"',
            default => '',
        });
        $cause->errorInfo = [$code];
        $clean = new self($error->getConnectionName(), 'a query on the progress of a person', [], $cause);
        $clean->code = $code;

        return $clean;
    }

    /**
     * In place of the report of the framework, which adds the person of the request to the line
     */
    public function report(): void
    {
        Log::error($this->getMessage(), ['exception' => $this]);
    }
}
