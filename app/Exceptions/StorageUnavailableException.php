<?php

namespace App\Exceptions;

use App\Support\Files\PlaceState;
use Illuminate\Support\Facades\Log;

/**
 * The place of a file does not answer, or it is not the right one (#1943, ADR 0100): nothing was stored, or nobody knows whether the file
 * is there. The answer is 503, and `metadata.reason` tells a program which one. The person reads the message, and the operator reads the
 * problem in the log.
 */
final class StorageUnavailableException extends BusinessException
{
    /**
     * WARNING: aligned with STORAGE_UNAVAILABLE_REASON (constants.ts)
     */
    public const string REASON = 'storage_unavailable';

    public const string CANNOT_STORE = 'We cannot store files at the moment. Your text is safe. Try again in a few minutes.';

    public const string CANNOT_OPEN = 'We cannot open this file at the moment. Try again in a few minutes.';

    /**
     * @param  string  $problem  For the operator, never for the person
     */
    private function __construct(string $message, public readonly string $place, public readonly string $problem)
    {
        parent::__construct($message, metadata: ['reason' => self::REASON]);
    }

    public static function toStore(string $place, string $problem): self
    {
        return new self(self::CANNOT_STORE, $place, $problem);
    }

    public static function toOpen(string $place, string $problem): self
    {
        return new self(self::CANNOT_OPEN, $place, $problem);
    }

    /**
     * The line in the log, in place of the one with all its steps. A place that is closed said it already (PlaceState::tell), and one that
     * is open says here what it did: its disk is full, or it dies
     */
    public function report(): void
    {
        if (PlaceState::isNew($this->place, $this->problem)) {
            Log::error('A place did not take or give a file', ['place' => $this->place, 'problem' => $this->problem, 'from' => gethostname()]);
        }
    }

    /**
     * The words as one line of plain text, for the address of a stored image: one of the two texts of this class, and nothing of the request
     */
    public function line(): string
    {
        return ($this->getMessage() === self::CANNOT_STORE ? self::CANNOT_STORE : self::CANNOT_OPEN)."\n";
    }

    /**
     * An export stops at this place: a file that is there would be missing in it. The words are for the person who runs the export, and
     * they say what to do
     */
    public function ofAnExport(): BusinessException
    {
        return new BusinessException("The export stopped, and there is no export file: it needs files that are at the place \"{$this->place}\". {$this->problem} Repair this first, then start the export again.");
    }
}
