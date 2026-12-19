<?php

namespace App\Support\AudienceImports;

use RuntimeException;

/**
 * The import of an audience file (#1396, ADR 0079) cannot run: the file, the mapping or the fit of the two. It holds
 * every problem found, so the operator fixes them all at once. A problem never holds an address of the file.
 */
final class AudienceImportRefused extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(string $message, public readonly array $problems = [])
    {
        parent::__construct($message);
    }
}
