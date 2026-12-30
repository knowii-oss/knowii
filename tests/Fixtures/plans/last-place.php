<?php

/*
 * One of the people who want the last place of a plan at the same moment (#1910): PlanPlacesTest starts several of these processes, so
 * their acts run at the same time on real connections, with the code of the application.
 *
 *   php last-place.php <database> <with|without> <rounds>
 *
 * `with` or `without` plans.
 *
 * The rounds are a list in JSON, each one an act: its name, the person, and what it is about. Before each round the process waits for the
 * lock of the round, which the test holds until everybody is there. It writes one line per round: `done`, the words of the refusal,
 * `not allowed`, or `not there` for a row that is gone.
 */

use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\CommunityMember;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\OwnershipOffer;
use App\Models\User;
use App\Support\Plans\PlansFile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

[, $database, $plans, $rounds] = $argv;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config()->set('database.connections.pgsql.database', $database);
config()->set(['queue.default' => 'null', 'broadcasting.default' => 'null', 'mail.default' => 'array', 'cache.default' => 'array']);
if ($plans === 'with') {
    config()->set('plans', [...PlansFile::settings(base_path('tests/Fixtures/plans/plans.json'), '', null), 'exempt' => []]);
    config()->set(['plans.plans.0.limits.members' => 5, 'plans.plans.0.limits.team' => 2]);
}

/** @var list<array{act: string, person: int, about: int}> $all  `person` acts. For a role, `about` is the row of the member */
$all = json_decode($rounds, true, flags: JSON_THROW_ON_ERROR);
foreach ($all as $round => ['act' => $act, 'person' => $person, 'about' => $about]) {
    // The page that the person has open is from before the moment
    $person = User::query()->findOrFail($person);
    $question = ['offer' => (string) (OwnershipOffer::query()->where('community_id', $about)->value('cuid') ?? 'over')];
    $run = match ($act) {
        'join' => static fn () => app(JoinsCommunities::class)->join($person, Community::query()->findOrFail($about)),
        'accept' => static fn () => app(AcceptsCommunityInvitations::class)->accept($person, CommunityInvitation::query()->with('community')->findOrFail($about)),
        'role' => static fn () => app(UpdatesCommunityMemberRoles::class)->update($person, ($member = CommunityMember::query()->findOrFail($about))->community, $member->user->cuid, ['role' => 'moderator']),
        // The member who is asked to own the community, and the owner who takes the question back
        'yes' => static fn () => app(TransfersCommunityOwnership::class)->accept($person, Community::query()->findOrFail($about), $question),
        'take back' => static fn () => app(TransfersCommunityOwnership::class)->end($person, Community::query()->findOrFail($about), $question),
        'leave' => static fn () => app(LeavesCommunities::class)->leave($person, Community::query()->findOrFail($about)),
        'invite' => static fn () => app(InvitesCommunityMembers::class)->invite($person, Community::query()->findOrFail($about), ['email' => "new{$round}@example.com", 'role' => 'moderator']),
        'send' => static fn () => app(ConfirmsInvitationImports::class)->confirm($person, InvitationImport::query()->findOrFail($about)),
        'link' => static fn () => app(JoinsCommunitiesThroughInviteLinks::class)->join($person, InviteLink::query()->findOrFail($about)->token),
    };
    DB::select('select pg_advisory_lock_shared(1910, ?)', [$round]);
    try {
        $run();
        echo "done\n";
    } catch (BusinessException|ValidationException $e) {
        echo $e->getMessage()."\n";
    } catch (AuthorizationException|ModelNotFoundException $e) {
        // The other act was over before this one read its first row
        echo ($e instanceof ModelNotFoundException ? 'not there' : 'not allowed')."\n";
    }
}
