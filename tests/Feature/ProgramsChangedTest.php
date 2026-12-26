<?php

use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UpdatesPrograms;
use App\Events\Programs\ProgramsChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\AccessGroup;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * The live update of the programs (#1862): the open pages of a community hear each change that the members can see, and
 * nothing of a draft.
 */

beforeEach(function () {
    Event::fake([ProgramsChanged::class]);
    $this->c = communityWithMembers();
    $this->program = function (string $state): Program {
        $program = Program::factory()->{$state}()->create(['community_id' => $this->c['community']->id, 'outcome' => 'Ten notes']);
        ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->create();

        return $program;
    };
    $this->draft = fn (): Program => tap(($this->program)('published'), fn (Program $program) => $program->update(['state' => 'draft', 'published_at' => null]));
});

/**
 * The changes of a program that exists, by the owner
 *
 * @return array<string, Closure(User, Program): mixed>
 */
function programChanges(): array
{
    return [
        'update' => fn (User $user, Program $program) => app(UpdatesPrograms::class)->update($user, $program, ['title' => 'Another title']),
        'save path' => fn (User $user, Program $program) => app(SavesProgramPaths::class)->save($user, $program, ['stages' => [['steps' => [['title' => 'The video', 'target' => ['type' => 'link', 'url' => 'https://example.com']]]]]]),
        'delete' => fn (User $user, Program $program) => app(DeletesPrograms::class)->delete($user, $program),
    ];
}

test('a change that the members see tells the community, one time, with its cuid only', function (string $change, string $state) {
    programChanges()[$change]($this->c['owner'], ($this->program)($state));

    Event::assertDispatchedTimes(ProgramsChanged::class, 1);
    $event = Event::dispatched(ProgramsChanged::class)->sole()[0];
    expect($event->broadcastAs())->toBe('community.programs.changed')
        ->and($event->broadcastWith())->toBe(['community_cuid' => $this->c['community']->cuid])
        ->and(array_map(fn ($channel) => $channel->name, $event->broadcastOn()))->toBe(['private-community.'.$this->c['community']->cuid]);
})->with(['update', 'save path', 'delete'])->with(['published', 'archived']);

test('a draft tells nothing: its create, its changes and its delete', function (string $change) {
    app(CreatesPrograms::class)->create($this->c['owner'], $this->c['community'], ['title' => 'Notes that work']);
    programChanges()[$change]($this->c['owner'], ($this->draft)());

    Event::assertNotDispatched(ProgramsChanged::class);
})->with(['update', 'save path', 'delete']);

test('the delete of a program that another manager published meanwhile tells the community', function () {
    $draft = ($this->draft)();
    Program::query()->whereKey($draft->id)->update(['state' => 'published', 'published_at' => now()]);

    app(DeletesPrograms::class)->delete($this->c['owner'], $draft);

    Event::assertDispatchedTimes(ProgramsChanged::class, 1);
    expect(Program::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('the publication tells the community, and a second one tells nothing', function () {
    $draft = ($this->draft)();
    app(PublishesPrograms::class)->publish($this->c['owner'], $draft);
    Event::assertDispatchedTimes(ProgramsChanged::class, 1);

    app(PublishesPrograms::class)->publish($this->c['owner'], $draft->refresh());
    Event::assertDispatchedTimes(ProgramsChanged::class, 1);
});

test('a change that is refused or undone tells nothing', function () {
    $program = ($this->program)('published');
    foreach (programChanges() as $change) {
        expect(fn () => $change($this->c['member'], $program))->toThrow(AuthorizationException::class);
    }
    expect(fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $program, ['title' => 'Another title', 'expected_version' => 9]))->toThrow(ConflictException::class)
        ->and(fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $program, ['outcome' => null]))->toThrow(BusinessException::class)
        ->and(fn () => app(SavesProgramPaths::class)->save($this->c['owner'], $program, ['stages' => []]))->toThrow(BusinessException::class);
    foreach (programChanges() as $change) {
        DB::beginTransaction();
        $change($this->c['owner'], $program);
        DB::rollBack();
    }

    Event::assertNotDispatched(ProgramsChanged::class);
});

test('a save that changes nothing tells nothing', function (string $state) {
    $program = ($this->program)($state);
    $steps = ProgramStep::query()->where('program_id', $program->id)->get();
    $path = ['stages' => [['cuid' => $program->stages()->sole()->cuid, 'steps' => $steps->map(fn (ProgramStep $step) => ['cuid' => $step->cuid])->all()]]];

    app(UpdatesPrograms::class)->update($this->c['owner'], $program, ['title' => $program->title]);
    app(SavesProgramPaths::class)->save($this->c['owner'], $program, $path);

    Event::assertNotDispatched(ProgramsChanged::class);
    expect($program->refresh()->version)->toBe(1);
})->with(['published', 'archived']);

test('the delete of a group tells the community when a program that the members see has it in its door (#1867)', function (string $state, int $times) {
    $group = fn (string $name): AccessGroup => AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => $name]);
    $inADoor = $group('Gold');
    ($state === 'draft' ? Program::factory() : Program::factory()->{$state}())->forGroups($inADoor)->create(['community_id' => $this->c['community']->id]);

    app(DeletesAccessGroups::class)->delete($this->c['owner'], $group('Silver'));
    Event::assertNotDispatched(ProgramsChanged::class);
    app(DeletesAccessGroups::class)->delete($this->c['owner'], $inADoor);
    Event::assertDispatchedTimes(ProgramsChanged::class, $times);
})->with([['published', 1], ['archived', 1], ['draft', 0]]);
