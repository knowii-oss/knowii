<?php

namespace App\Support;

use App\Enums\KnowiiProgramCheckCode;

/**
 * One line of the check of a program (ProgramCheck).
 */
final readonly class ProgramCheckLine
{
    public function __construct(
        public KnowiiProgramCheckCode $code,
        public string $text,
        // The step where the managers can change it, by its cuid. Null: it is not about one step
        public ?string $step = null,
    ) {}

    /**
     * Whether the editor asks before it publishes the program with this line
     */
    public function asks(): bool
    {
        return $this->code === KnowiiProgramCheckCode::NobodyCompletes;
    }
}
