<?php

use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Fortify\EnableTwoFactorAuthentication;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunityIndexing;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\LiftsCommunityJoinBlocks;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\CourseMaterials\DeletesCourseMaterials;
use App\Contracts\Events\AnswersEvents;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Pages\UpdatesPages;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Rooms\RunsRooms;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\ExportsUsers;
use App\Contracts\Users\UpdatesMemberListVisibility;
use App\Contracts\Users\UpdatesOnlineStatus;
use App\Enums\KnowiiCourseMaterialKind;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\CommunityJoinBlock;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Report;
use App\Models\Space;
use App\Models\User;
use App\Support\CommunityUse;
use App\Support\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * No plan stops a report, a moderation, a protection of a person, an export or a delete, and none stops what exists (#1910, ADR 0090,
 * design 5.3). The community of this test is on a plan without one feature, is over each of its numbers, and keeps nothing of before.
 */

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    roomsSetUp($this);
    $this->community = $this->c['community'];
    $this->discussion = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->post = Post::factory()->create(['space_id' => $this->discussion->id, 'community_id' => $this->community->id, 'author_id' => $this->c['member']->id]);
    $pages = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Pages, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->page = Page::factory()->inSpace($pages)->create();
    $course = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    Storage::disk('local')->put($file = "course-materials/{$this->community->cuid}/sheet.pdf", 'A cheat sheet');
    $this->material = CourseMaterial::query()->create([
        'community_id' => $this->community->id, 'space_id' => $course->id, 'title' => 'Cheat sheet', 'position' => 0,
        'kind' => KnowiiCourseMaterialKind::File, 'disk' => 'local', 'path' => $file, 'file_name' => 'sheet.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 13,
    ]);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $this->step = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->program)->create())->toPage($this->page)->create();
    roomOpen();

    plansConfigured();
    config()->set('plans.plans.0.limits', [KnowiiLimit::Members->value => 0, KnowiiLimit::Team->value => 0, KnowiiLimit::Spaces->value => 0, KnowiiLimit::Storage->value => 0]);
    DB::table('communities')->update(['plan_key' => 'acorn']);
});

test('the community of these tests has nothing left', function () {
    $community = $this->community->fresh();
    expect(Features::allows($community, KnowiiFeature::Programs))->toBeFalse()
        ->and(Features::allows($community, KnowiiFeature::Rooms))->toBeFalse()
        ->and(Features::canBePrivate($community))->toBeFalse()->and($community->visibility->value)->toBe('private');
    foreach ([KnowiiLimit::Members, KnowiiLimit::Team, KnowiiLimit::Spaces] as $limit) {
        expect(Features::limit($community, $limit))->toBe(0)->and(CommunityUse::of($community)[$limit->value] ?? null)->toBeGreaterThan(0, $limit->value);
    }
});

/**
 * Each act with what it leaves
 *
 * @return array<string, Closure(): bool>
 */
function neverStoppedActs(): array
{
    $c = array_map(static fn ($one) => $one->fresh(), test()->c);
    [$community, $owner, $member, $moderator] = [$c['community'], $c['owner'], $c['member'], $c['moderator']];
    [$post, $page, $program, $event] = [test()->post->fresh(), test()->page->fresh(), test()->program->fresh(), test()->event->fresh()];
    $report = fn (): Report => app(ReportsContent::class)->report($c['other'], $community, ['item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => 'spam']);
    $case = function () use ($report): ModerationCase {
        $report();

        return ModerationCase::query()->latest('id')->firstOrFail();
    };

    return [
        // Safety
        'report a post' => fn () => $report()->exists,
        'report a profile' => fn () => app(ReportsContent::class)->report($member, $community, ['item_kind' => 'profile', 'item_cuid' => $c['other']->cuid, 'reason' => 'harassment'])->exists,
        'take a report back' => function () use ($c, $community, $report): bool {
            app(WithdrawsReports::class)->withdraw($c['other'], $community, $report());

            return true;
        },
        'decide a case, remove the post and the member' => fn () => app(DecidesModerationCases::class)->decide($owner, $community, $case(), ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam'])->decided_at !== null
            && ! $member->fresh()->belongsToCommunity($community),
        'decide a case as a moderator' => fn () => app(DecidesModerationCases::class)->decide($moderator, $community, $case(), ['content_action' => 'kept'])->decided_at !== null,
        'remove a member, and let them join again' => function () use ($owner, $community, $member): bool {
            app(RemovesCommunityMembers::class)->remove($owner, $community, $member->cuid, ['ground' => 'policy_spam', 'note' => 'Only links.']);
            $isOut = CommunityJoinBlock::query()->where('user_id', $member->id)->exists();
            app(LiftsCommunityJoinBlocks::class)->lift($owner, $community, $member->cuid);

            return $isOut && CommunityJoinBlock::query()->doesntExist();
        },
        'block a person' => function () use ($member, $c): bool {
            app(BlocksMembers::class)->block($member, $c['other']);
            app(BlocksMembers::class)->unblock($member, $c['other']);

            return true;
        },
        'leave the lists of the members' => fn () => app(UpdatesMemberListVisibility::class)->update($member, ['show_in_member_list' => false])->exists,
        'hide the online status' => fn () => app(UpdatesOnlineStatus::class)->update($member, ['show_online_status' => false])->exists,
        'keep the search engines out' => fn () => app(UpdatesCommunityIndexing::class)->update($owner, $community, ['indexing_enabled' => false])->exists,
        'take a right from the moderators' => fn () => app(UpdatesModeratorPermissions::class)->update($owner, $community, ['manage_members' => false])->exists,
        'take a role away' => fn () => app(UpdatesCommunityMemberRoles::class)->update($owner, $community, $moderator->cuid, ['role' => 'member'])->exists,
        'change an admin into a moderator' => fn () => app(UpdatesCommunityMemberRoles::class)->update($owner, $community, $c['admin']->cuid, ['role' => 'moderator'])->exists,
        'give the community to an admin' => function () use ($owner, $community, $c): bool {
            app(TransfersCommunityOwnership::class)->transfer($owner, $community, ['member' => $c['admin']->cuid, 'password' => 'password']);

            return $community->fresh()->owner_id === $c['admin']->id && $community->getMemberById($owner->id)?->role->value === 'admin';
        },
        'invite a person, who joins when there is a place' => fn () => app(InvitesCommunityMembers::class)->invite($owner, $community, ['email' => 'later@example.com', 'role' => 'member'])->exists,
        'turn the second factor on and off' => function () use ($member): bool {
            app(EnableTwoFactorAuthentication::class)($member);
            $isOn = $member->fresh()->two_factor_secret !== null;
            app(DisableTwoFactorAuthentication::class)($member->fresh());

            return $isOn && $member->fresh()->two_factor_secret === null;
        },
        'end a live room' => function () use ($c, $event): bool {
            app(RunsRooms::class)->end($c['host'], $event);

            return $event->roomSessions()->whereNull('ended_at')->doesntExist();
        },

        // Exports and deletes
        'export the community' => fn () => app(ExportsCommunities::class)->export($community) !== '',
        'export an account' => fn () => app(ExportsUsers::class)->export($owner) !== '',
        'leave the community' => function () use ($member, $community): bool {
            app(LeavesCommunities::class)->leave($member, $community);

            return ! $member->fresh()->belongsToCommunity($community);
        },
        'delete a post' => function () use ($member, $post): bool {
            app(DeletesPosts::class)->delete($member, $post);

            return Post::query()->whereKey($post->id)->doesntExist();
        },
        'delete a file' => function () use ($owner): bool {
            $material = test()->material->fresh();
            app(DeletesCourseMaterials::class)->delete($owner, $material);

            return $material->fresh() === null;
        },
        'delete a page' => function () use ($owner, $page): bool {
            app(DeletesPages::class)->delete($owner, $page);

            return Page::query()->whereKey($page->id)->doesntExist();
        },
        'delete a program' => function () use ($owner, $program): bool {
            app(DeletesPrograms::class)->delete($owner, $program);

            return Program::query()->doesntExist();
        },
        'cancel and delete an event' => function () use ($c, $event): bool {
            app(SetsEventStates::class)->setState($c['host'], $event, ['state' => 'cancelled']);
            app(DeletesEvents::class)->delete($c['host'], $event->fresh());

            return $event->fresh() === null;
        },
        'delete a space' => function () use ($owner): bool {
            app(DeletesSpaces::class)->delete($owner, test()->discussion->fresh());

            return test()->discussion->fresh() === null;
        },
        'delete the community' => function () use ($owner, $community): bool {
            app(DeletesCommunities::class)->delete($owner, $community);

            return $community->fresh() === null;
        },
        'delete an account' => function () use ($member): bool {
            app(DeletesUsers::class)->delete($member);

            return User::query()->whereKey($member->id)->doesntExist();
        },

        // What exists goes on
        'write a post and a comment' => fn () => app(CreatesPosts::class)->create($member, test()->discussion->fresh(), ['title' => 'Good morning', 'body' => 'All is well'])->exists
            && app(CreatesComments::class)->create($member, $post, ['body' => 'So it is'])->exists,
        'correct a page' => fn () => app(UpdatesPages::class)->update($owner, $page, ['title' => 'Better words', 'body' => 'And a better text'])->title === 'Better words',
        'give a space another name' => fn () => app(UpdatesSpaces::class)->update($owner, test()->discussion->fresh(), ['name' => 'Another name'])->name === 'Another name',
        'start a program and go on with it' => function () use ($member, $program): bool {
            app(FollowsPrograms::class)->start($member, $program);
            app(MarksProgramSteps::class)->mark($member, $program, test()->step->cuid);
            app(FollowsPrograms::class)->leave($member, $program, true);

            return $program->enrolments()->doesntExist();
        },
        'an event in a live room: join it, and correct, move and copy it' => fn () => roomEnter('other') !== '' && roomPeople() === ['other']
            && app(UpdatesEvents::class)->update($c['host'], $event, ['title' => 'Better words', 'has_room' => true, 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDay()->addHour()->toIso8601String(), 'time_zone' => 'UTC'])->has_room
            && app(DuplicatesEvents::class)->duplicate($c['host'], $event->fresh())->has_room
            && app(AnswersEvents::class)->answer($member, $event->fresh(), ['answer' => 'yes'])->exists,
        'take the live room away' => fn () => ! app(UpdatesEvents::class)->update($c['host'], $event, ['has_room' => false])->has_room,
        'publish a cancelled event that is over, for its replay' => fn () => app(SetsEventStates::class)
            ->setState($c['host'], Event::factory()->inSpace(test()->space)->hostedBy($c['host'])->withRoom()->past()->create(['state' => 'cancelled']), ['state' => 'published'])->state->value === 'published',
        'correct a program, take it back to draft, and archive another one' => fn () => app(UpdatesPrograms::class)->update($owner, $program, ['title' => 'Better words'])->title === 'Better words'
            && app(UnpublishesPrograms::class)->unpublish($owner, $program->fresh())->isDraft()
            && app(ArchivesPrograms::class)->archive($owner, Program::factory()->published()->create(['community_id' => $community->id]))->exists,
    ];
}

test('no plan stops this act', function () {
    $stopped = [];
    foreach (array_keys(neverStoppedActs()) as $name) {
        DB::beginTransaction();
        try {
            // Asked again each time: the models of an act before are not the stored ones any more
            expect(neverStoppedActs()[$name]())->toBeTrue($name);
        } catch (Exception $e) {
            $stopped[$name] = $e->getMessage();
        } finally {
            DB::rollBack();
        }
    }
    expect($stopped)->toBe([]);
});
