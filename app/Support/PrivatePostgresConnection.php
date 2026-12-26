<?php

namespace App\Support;

use App\Exceptions\ProgressQueryException;
use Closure;
use DateTimeInterface;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;

/**
 * The connection to the database, whose errors do not tell the progress of a person (ProgressQueryException)
 */
final class PrivatePostgresConnection extends PostgresConnection
{
    /**
     * @param  string  $query
     * @param  array<array-key, scalar|DateTimeInterface|null>  $bindings
     *
     * @throws QueryException
     */
    protected function run($query, $bindings, Closure $callback)
    {
        try {
            return parent::run($query, $bindings, $callback);
        } catch (QueryException $e) {
            throw ProgressQueryException::isAbout($e) ? ProgressQueryException::without($e) : $e;
        }
    }
}
