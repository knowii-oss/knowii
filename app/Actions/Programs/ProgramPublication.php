<?php

namespace App\Actions\Programs;

use App\Enums\KnowiiProgramStepKind;
use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use Illuminate\Support\Collection;

/**
 * What a published program always has (#1861, ADR 0085): an outcome, a step, and a required step, or nobody could complete
 * it. With several stages (#1865), each of them has a title, a result and a required step. The one place of these lines, for
 * the publication and for each save of a published program. Each error is at the place where a person repairs it, as in the
 * body of a path: `stages.1.title`.
 *
 * A step that lost its target stops a publication, and never a save: the managers must be able to repair the program.
 */
final class ProgramPublication
{
    public const string CANNOT_PUBLISH = 'The program cannot be published yet';

    public const string STAYS_PUBLISHED = 'A published program keeps an outcome and a required step. Nothing was saved';

    public const string STAGES_STAY_COMPLETE = 'A published program keeps an outcome, and in each stage a title, a result and a required step. Nothing was saved';

    public const string NO_OUTCOME = 'Say what the person has at the end.';

    public const string NO_STEP = 'Add a step.';

    public const string NO_REQUIRED_STEP = 'Choose at least one required step.';

    public const string NO_GROUP = 'Choose at least one group, or open the program to every member.';

    public const string KEEPS_A_GROUP = 'A published program keeps a group that can start it, or opens to every member. Nothing was saved';

    /**
     * @throws BusinessException
     */
    public static function ensureCanBePublished(Program $program): void
    {
        /** @var array<string, list<string>> $errors */
        $errors = self::missing($program);
        if ($program->hasDoorWithoutGroup()) {
            $errors['access_groups'][] = self::NO_GROUP;
        }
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
            throw new BusinessException($program->stages()->count() > 1 ? self::STAGES_STAY_COMPLETE : self::STAYS_PUBLISHED, errors: $errors);
        }
    }

    /**
     * A save does not take the last group out of the door of a published program (#1867). A group that was deleted leaves by
     * itself, and stops no other change: the caller asks only when somebody could start the program before the save
     *
     * @throws BusinessException
     */
    public static function ensureKeepsAGroup(Program $program): void
    {
        if (! $program->isDraft() && $program->hasDoorWithoutGroup()) {
            throw new BusinessException(self::KEEPS_A_GROUP, errors: ['access_groups' => [self::NO_GROUP]]);
        }
    }

    /**
     * The lines of what the program, its stored stages and their steps miss, by place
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
        $stages = $program->stages()->with('steps')->get();
        $steps = $stages->flatMap(static fn (ProgramStage $stage): Collection => $stage->steps);
        if ($steps->isEmpty()) {
            $errors['stages'][] = self::NO_STEP;
        } elseif ($stages->count() > 1) {
            $errors = [...$errors, ...self::missingInStages($stages)];
        } elseif (! $steps->contains('required', true)) {
            $errors['stages'][] = self::NO_REQUIRED_STEP;
        }

        return $errors;
    }

    /**
     * WARNING: aligned with missingOf (path-editor.ts)
     *
     * @param  Collection<int, ProgramStage>  $stages
     * @return array<string, list<string>>
     */
    private static function missingInStages(Collection $stages): array
    {
        $errors = [];
        foreach ($stages->values() as $index => $stage) {
            $place = 'stages.'.$index;
            $name = 'stage '.($index + 1);
            if ($stage->title === null) {
                $errors[$place.'.title'] = ['Write the title of '.$name.'.'];
            }
            if ($stage->result === null) {
                $errors[$place.'.result'] = ['Write the result of '.$name.'.'];
            }
            if (! $stage->steps->contains('required', true)) {
                $errors[$place.'.steps'] = [$stage->steps->isEmpty() ? 'Add a step to '.$name.', or delete it.' : 'Choose a required step in '.$name.'.'];
            }
        }

        return $errors;
    }
}
