<?php

namespace App\Exceptions;

/**
 * Thrown when a file finds no room in the storage of its community (#1909, ADR 0089). The answer is 409: the same file goes
 * through when somebody made room. `metadata.reason` tells a program which conflict it is.
 */
final class StorageFullException extends ConflictException
{
    /**
     * WARNING: aligned with STORAGE_FULL_REASON (constants.ts)
     */
    public const string REASON = 'storage_full';

    /**
     * @param  array{used_bytes: int, limit_bytes: int, storage_url: string}|null  $numbers  For the people who see the storage only.
     *                                                                                       WARNING: aligned with storageFullSchema
     */
    public function __construct(string $message, ?array $numbers = null)
    {
        parent::__construct($message, metadata: ['reason' => self::REASON, ...($numbers ?? [])]);
    }
}
