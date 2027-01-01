<?php

namespace App\Actions\Cohorts;

use App\Actions\Programs\ProgramInputRules;
use App\Contracts\Cohorts\CreatesCohorts;
use App\Enums\KnowiiCohortEntry;
use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiCohortState;
use App\Enums\KnowiiProgramState;
use App\Models\AccessGroup;
use App\Models\Cohort;
use App\Models\Program;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\CohortHosts;
use App\Support\NotificationMailChoices;
use App\Support\PlainText;
use App\Support\TimeZones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CreateCohort implements CreatesCohorts
{
    /**
     * Make a cohort of a program (#2062, ADR 0108), a draft with its own access group: the people who write the programs of the community.
     * The program is published, and the plan of the community has cohorts. Without `hosts`, the person who makes it is the host. Nobody gets
     * a message.
     */
    final public function create(User $user, Program $program, array $input): Cohort
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        PlainText::clean($input, ['title']);
        /** @var array{title: string, starts_on: string, ends_on: string, time_zone?: string, entry?: string, entry_until?: string|null, places?: int|string|null, hosts?: list<string>} $validated */
        $validated = Validator::make($input, [...CohortInputRules::fields(true), ...CohortHosts::rules('sometimes')], CohortInputRules::messages())->validate();
        $days = CohortInputRules::days($validated);

        $cohort = DB::transaction(static function () use ($user, $program, $validated, $days): Cohort {
            [$stored, $gate] = ProgramInputRules::lockWithGate($user, $program);
            if ($stored->state !== KnowiiProgramState::Published) {
                throw KnowiiCohortRefusal::ProgramNotPublished->exception();
            }
            $gate->cohorts($user);

            // Every field is set here: the answer holds them all (data rule 7)
            $created = Cohort::query()->create([
                'community_id' => $stored->community_id,
                'program_id' => $stored->id,
                'title' => $validated['title'],
                'state' => KnowiiCohortState::Draft,
                'entry' => KnowiiCohortEntry::from($validated['entry'] ?? KnowiiCohortEntry::Named->value),
                ...$days,
                'time_zone' => TimeZones::current($validated['time_zone'] ?? null) ?? NotificationMailChoices::zoneOf($user),
                'places' => isset($validated['places']) ? (int) $validated['places'] : null,
                'opened_at' => null,
            ])->setRelation('program', $stored)->setRelation('community', $gate->community);
            // No person reads this name: two groups of one community cannot have the same
            AccessGroup::query()->create(['community_id' => $created->community_id, 'name' => 'Cohort '.$created->cuid, 'cohort_id' => $created->id]);
            CohortHosts::set($created, $gate->community, isset($validated['hosts']) ? CohortHosts::idsOf($validated['hosts']) : [$user->id]);

            return $created;
        }, AccessGroupMemberships::ATTEMPTS);

        Log::info('Cohort created', ['program' => $program->cuid, 'cohort' => $cohort->cuid]);

        return $cohort;
    }
}
