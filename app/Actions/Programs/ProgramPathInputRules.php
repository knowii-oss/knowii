<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Enums\KnowiiProgramStepKind;
use App\Exceptions\BusinessException;
use App\Rules\WholeNumber;
use App\Support\PlainText;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The shape of the body of a path (#1861, ADR 0085): stages with their steps, in their order. The rules that need the stored
 * program are in SaveProgramPath.
 *
 * @phpstan-type StepTarget array{type: 'page'|'course'|'event'|'resource'|'space', cuid: string}|array{type: 'link', url: string}
 * @phpstan-type StepEntry array{cuid?: string, target?: StepTarget, title?: string|null, minutes?: int|string|null, required?: bool, only_if?: string|null}
 * @phpstan-type StageEntry array{cuid?: string, title?: string|null, text?: string|null, result?: string|null, steps: list<StepEntry>}
 */
final class ProgramPathInputRules
{
    public const string FIELDS_OF_A_TARGET = 'A target takes these fields only: type, and url for a link or cuid for everything else';

    /**
     * What a target with a cuid is. A page is a lesson too, in a course
     */
    private const string WITH_CUID = 'page,course,event,resource,space';

    /**
     * The names of the fields in the messages that have no words of their own
     */
    private const array ATTRIBUTES = [
        'stages' => 'stages',
        'stages.*' => 'stage',
        'stages.*.cuid' => 'stage',
        'stages.*.title' => 'title',
        'stages.*.text' => 'text',
        'stages.*.result' => 'result',
        'stages.*.steps' => 'steps',
        'stages.*.steps.*' => 'step',
        'stages.*.steps.*.cuid' => 'step',
        'stages.*.steps.*.target' => 'target',
        'stages.*.steps.*.target.type' => 'type of the target',
        'stages.*.steps.*.target.cuid' => 'cuid of the target',
        'stages.*.steps.*.target.url' => 'address',
        'stages.*.steps.*.title' => 'title',
        'stages.*.steps.*.minutes' => 'minutes',
        'stages.*.steps.*.required' => 'required',
        'stages.*.steps.*.only_if' => '"only if" line',
    ];

    /**
     * The messages for an entry of another shape: a field that is not known, or no object at all
     */
    private const array MESSAGES = [
        'stages.*.array' => 'A stage takes these fields only: cuid, title, text, result, steps',
        'stages.*.steps.*.array' => 'A step takes these fields only: cuid, target, title, minutes, required, only_if',
        'stages.*.steps.*.target.array' => self::FIELDS_OF_A_TARGET,
        'stages.*.steps.*.target.min' => self::FIELDS_OF_A_TARGET,
    ];

    /**
     * The stages of the body, with clean texts, and the version that the client read
     *
     * @param  array<mixed>  $input
     * @return array{stages: list<StageEntry>, expected_version: int|string|null}
     *
     * @throws BusinessException
     * @throws ValidationException
     */
    public static function validate(array $input): array
    {
        self::ensureWithinLimits($input);
        self::clean($input);

        $step = 'stages.*.steps.*.';
        /** @var array{stages: list<StageEntry>, expected_version?: int|string} $validated */
        $validated = Validator::make($input, [
            ...ProgramInputRules::expectedVersion(),
            // The whole path: a stage or a step that is not in it goes
            'stages' => ['present', 'array', 'list'],
            'stages.*' => ['array:cuid,title,text,result,steps'],
            'stages.*.cuid' => ['sometimes', 'bail', 'string', 'regex:'.Constants::CUID_PATTERN],
            'stages.*.title' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_STAGE_TITLE],
            'stages.*.text' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_STAGE_TEXT],
            'stages.*.result' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_STAGE_RESULT],
            'stages.*.steps' => ['present', 'array', 'list'],
            'stages.*.steps.*' => ['array:cuid,target,title,minutes,required,only_if'],
            $step.'cuid' => ['sometimes', 'bail', 'string', 'regex:'.Constants::CUID_PATTERN],
            // Without a target, a stored step keeps its own. An empty one is a mistake: the rule of the type sees it as none
            $step.'target' => ['bail', 'required_without:'.$step.'cuid', 'array:type,cuid,url', 'min:1'],
            $step.'target.type' => ['bail', 'required_with:'.$step.'target', 'string', 'in:'.self::WITH_CUID.','.KnowiiProgramStepKind::Link->value],
            $step.'target.cuid' => ['bail', 'required_if:'.$step.'target.type,'.self::WITH_CUID, 'prohibited_unless:'.$step.'target.type,'.self::WITH_CUID, 'string', 'regex:'.Constants::CUID_PATTERN],
            $step.'target.url' => ['bail', 'required_if:'.$step.'target.type,'.KnowiiProgramStepKind::Link->value, 'prohibited_unless:'.$step.'target.type,'.KnowiiProgramStepKind::Link->value, 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_SPACE_URL],
            $step.'title' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_STEP_TITLE],
            $step.'minutes' => ['sometimes', 'nullable', 'bail', new WholeNumber, 'integer', 'min:1', 'max:'.Constants::MAX_PROGRAM_STEP_MINUTES],
            $step.'required' => ['sometimes', 'boolean:strict'],
            $step.'only_if' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_STEP_ONLY_IF],
        ], self::MESSAGES, self::ATTRIBUTES)->validate();

        return ['stages' => $validated['stages'], ProgramInputRules::FIELD_EXPECTED_VERSION => $validated[ProgramInputRules::FIELD_EXPECTED_VERSION] ?? null];
    }

    /**
     * Before the entries are read: a longer list costs nothing
     *
     * @param  array<mixed>  $input
     *
     * @throws BusinessException
     */
    private static function ensureWithinLimits(array $input): void
    {
        $stages = is_array($input['stages'] ?? null) ? $input['stages'] : [];
        if (count($stages) > Constants::MAX_STAGES_PER_PROGRAM) {
            $message = 'A program can have at most '.Constants::MAX_STAGES_PER_PROGRAM.' '.Str::plural('stage', Constants::MAX_STAGES_PER_PROGRAM);
            throw new BusinessException($message, errors: ['stages' => [$message]]);
        }

        $steps = 0;
        foreach ($stages as $stage) {
            $steps += is_array($stage) && is_array($stage['steps'] ?? null) ? count($stage['steps']) : 0;
        }
        if ($steps > Constants::MAX_STEPS_PER_PROGRAM) {
            $message = 'A program can have at most '.Constants::MAX_STEPS_PER_PROGRAM.' steps';
            throw new BusinessException($message, errors: ['stages' => [$message]]);
        }
    }

    /**
     * Every text of a path is plain text (ADR 0069)
     *
     * @param  array<mixed>  $input
     */
    private static function clean(array &$input): void
    {
        if (! is_array($input['stages'] ?? null)) {
            return;
        }
        foreach ($input['stages'] as $stageKey => $stage) {
            if (! is_array($stage)) {
                continue;
            }
            PlainText::clean($stage, ['title', 'result'], ['text']);
            if (is_array($stage['steps'] ?? null)) {
                foreach ($stage['steps'] as $stepKey => $step) {
                    if (is_array($step)) {
                        PlainText::clean($step, ['title', 'only_if']);
                        $stage['steps'][$stepKey] = $step;
                    }
                }
            }
            $input['stages'][$stageKey] = $stage;
        }
    }
}
