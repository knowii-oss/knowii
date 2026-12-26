<?php

namespace App\Http\Resources;

use App\Support\ProgramCheckLine;
use Illuminate\Http\Request;

/**
 * A line of the check of a program (#1867), for the people who write the programs.
 */
class ProgramCheckLineResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with programCheckLineSchema (program.schema.ts)
     *
     * @return array{code: string, text: string, step: string|null, asks: bool}
     */
    final public function toArray(Request $request): array
    {
        /** @var ProgramCheckLine $line */
        $line = $this->resource;

        return ['code' => $line->code->value, 'text' => $line->text, 'step' => $line->step, 'asks' => $line->asks()];
    }
}
