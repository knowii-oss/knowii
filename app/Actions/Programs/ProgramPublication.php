<?php

namespace App\Actions\Programs;

use App\Enums\KnowiiProgramStepKind;
use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\ProgramStep;

/**
 * What a published program always has (#1861, ADR 0085): an outcome, a step, and a required step, or nobody could complete
 * it. The one place of these lines, for the publication and for each save of a published program.
 *
 * A step that lost its target stops a publication, and never a save: the managers must be able to repair the program.
 */
final class ProgramPublication
{
    public const string CANNOT_PUBLISH = 'The program cannot be published yet';

    public const string STAYS_PUBLISHED = 'A published program keeps an outcome and a required step. Nothing was saved';

    public const string NO_OUTCOME = 'Say what the person has at the end.';

    public const string NO_STEP = 'Add a step.';

    public const string NO_REQUIRED_STEP = 'Choose at least one required step.';

    /**
     * @throws BusinessException
     */
    public static function ensureCanBePublished(Program $program): void
    {
        /** @var array<string, list<string>> $errors */
        $errors = self::missing($program);
        $gone = ProgramStep::query()->where('program_id', $program->id)->get()->filter(static fn (ProgramStep $step): bool => $step->hasLostItsTarget());
        if ($gone->isNotEmpty()) {
            $pagesOnly = $gone->every(static fn (ProgramStep $step): bool => $step->kind === KnowiiProgramStepKind::Page);
            $errors['stages'][] = match (true) {
                $pagesOnly => $gone->count() === 1 ? '1 step lost its page.' : $gone->count().' steps lost their page.',
                default => $gone->count() === 1 ? '1 step lost what it points at.' : $gone->count().' steps lost what they point at.',
            };
        }

        if ($errors !== []) {
            throw new BusinessException(self::CANNOT_PUBLISH, errors: $errors);
        }
    }

    /**
     * Inside the transaction of a save, after the writes of the steps and before the write of the program: a refusal undoes
     * them all. A draft can miss everything
     *
     * @throws BusinessException
     */
    public static function ensureStaysPublished(Program $program): void
    {
        $errors = $program->isDraft() ? [] : self::missing($program);
        if ($errors !== []) {
            throw new BusinessException(self::STAYS_PUBLISHED, errors: $errors);
        }
    }

    /**
     * The lines of what the program and its stored steps miss, by field
     *
     * @return array<string, list<string>>
     */
    private static function missing(Program $program): array
    {
        /** @var array<string, list<string>> $errors */
        $errors = [];
        if ($program->outcome === null) {
            $errors['outcome'][] = self::NO_OUTCOME;
        }
        $steps = ProgramStep::query()->where('program_id', $program->id);
        if (! (clone $steps)->exists()) {
            $errors['stages'][] = self::NO_STEP;
        } elseif (! $steps->where('required', true)->exists()) {
            $errors['stages'][] = self::NO_REQUIRED_STEP;
        }

        return $errors;
    }
}
