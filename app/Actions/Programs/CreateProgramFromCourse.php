<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\CreatesProgramsFromCourses;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\User;
use App\Support\ProgramAccess;
use App\Support\ProgramTargets;
use Illuminate\Support\Facades\Gate;

/**
 * "Make a program from this course" (#1865, design 6.5): a draft that a manager then completes. The steps point at the lessons
 * of the course, which stays as it is: a later change of the course does not change the program.
 *
 * It writes nothing itself: the draft goes through CreateProgram, with every rule of a program and of its path.
 */
class CreateProgramFromCourse implements CreatesProgramsFromCourses
{
    public const string TOO_MANY_LESSONS = 'This course has more than '.Constants::MAX_STEPS_PER_PROGRAM.' lessons, and a program has '.Constants::MAX_STEPS_PER_PROGRAM.' steps at most. Add the whole course to a program as one step';

    public const string NO_LESSON = 'This course has no lesson yet';

    /**
     * @throws BusinessException
     */
    final public function create(User $user, Community $community, string $courseCuid): Program
    {
        // Before the read of the course: a person without the right learns nothing of it
        ProgramAccess::ensureMember($user, $community);
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        $course = ProgramTargets::course($user, $community, $courseCuid);
        $sections = ProgramTargets::sections($course);
        $lessons = array_merge(...array_column($sections, 'lessons'));
        if ($lessons === []) {
            throw new BusinessException(self::NO_LESSON);
        }
        if (count($lessons) > Constants::MAX_STEPS_PER_PROGRAM) {
            throw new BusinessException(self::TOO_MANY_LESSONS);
        }

        $stages = count($sections) > 1 && count($sections) <= Constants::MAX_STAGES_PER_PROGRAM
            ? array_map(static fn (array $section): array => [
                'title' => self::titleOf($section['title']),
                'steps' => self::stepsOf($section['lessons']),
            ], $sections)
            : [['steps' => self::stepsOf($lessons)]];

        return app(CreatesPrograms::class)->create($user, $community, [
            // The name of a space can be shorter than the title of a program
            'title' => mb_strlen($course->name) < Constants::MIN_LENGTH_PROGRAM_TITLE ? 'The course '.$course->name : $course->name,
            'emoji' => $course->emoji,
            'description' => $course->description,
            'stages' => $stages,
        ]);
    }

    /**
     * The title of a section can be longer than the one of a stage
     */
    private static function titleOf(?string $section): ?string
    {
        return $section === null || mb_strlen($section) <= Constants::MAX_LENGTH_PROGRAM_STAGE_TITLE ? $section : mb_substr($section, 0, Constants::MAX_LENGTH_PROGRAM_STAGE_TITLE - 1).'…';
    }

    /**
     * No title: the step shows the one of its lesson, also after a change
     *
     * @param  list<Page>  $lessons
     * @return list<array{target: array{type: 'page', cuid: string}, minutes: int|null}>
     */
    private static function stepsOf(array $lessons): array
    {
        return array_map(static function (Page $lesson): array {
            $minutes = ProgramTargets::minutes($lesson);

            return ['target' => ['type' => 'page', 'cuid' => $lesson->cuid], 'minutes' => $minutes === null || $minutes > Constants::MAX_PROGRAM_STEP_MINUTES ? null : $minutes];
        }, $lessons);
    }
}
