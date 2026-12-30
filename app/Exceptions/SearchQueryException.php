<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * A query of a search that failed (#123, ADR 0099): without its SQL, its values and the words of the database, which hold the question of
 * the person. The code stays: it says what was wrong. So no log line and no error report has the words that a person searched.
 */
final class SearchQueryException extends QueryException
{
    public static function without(QueryException $error): self
    {
        $code = (string) $error->getCode();
        $cause = new PDOException('SQLSTATE['.$code.']');
        $cause->errorInfo = [$code];
        $clean = new self($error->getConnectionName(), 'a query of a search', [], $cause);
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
