<?php

use App\Actions\InvitationImports\ImportAudience;
use App\Constants;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InvitationImports\ImportsAudiences;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Enums\KnowiiInvitationImportState;
use App\Jobs\SendInvitationImportMail;
use App\Models\AccessGroup;
use App\Models\AccessGroupRule;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\MemberTag;
use App\Models\User;
use App\Support\AudienceImports\AudienceFile;
use App\Support\AudienceImports\AudienceImportRefused;
use App\Support\InvitationImports\InvitationCsv;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * The import of an audience file (#1396, ADR 0079): an operator command that reads a CSV file and a mapping file, and
 * invites through the bulk invitations of ADR 0061. The file of these tests is synthetic: invented people at
 * example.com.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19T10:00:00Z'));
    Queue::fake();
    config([
        'mail.invitations.per_community_per_day' => 1000,
        'mail.invitations.per_account_per_day' => 1000,
        'mail.invitations.per_instance_per_day' => 1000,
        'mail.budget.monthly_quota' => null,
    ]);
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->forceFill(['slug' => 'qxaudience-example'])->save();
    $this->owner = $this->c['owner'];
    $this->owner->forceFill(['email' => 'qx-owner@example.com'])->save();
    $this->c['member']->forceFill(['email' => 'qx-member@example.com'])->save();
    $this->paid = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Paid']);
    $this->founder = MemberTag::factory()->forMembers()->create(['community_id' => $this->community->id, 'name' => 'Founder']);
    $this->folder = sys_get_temp_dir().'/audience-'.bin2hex(random_bytes(6));
    mkdir($this->folder);
});

afterEach(function () {
    foreach (glob($this->folder.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->folder);
});

/**
 * The synthetic audience file: the header is row 1
 */
function audienceCsv(string ...$extraRows): string
{
    return implode("\n", [
        'Name,Email,Status,Tags,Access,Show in directory',
        'Ada Example,qx-ada@example.com,Member,"Founding member, Newsletter",Paid,Yes',
        'Grace Example,qx-grace@example.com,Member,Newsletter,,No',
        'Linus Example,qx-linus@example.com,Never joined,,,Yes',
        'Mia Example,qx-member@example.com,Member,,,Yes',
        'Bad Example,not-an-address,Member,,,Yes',
        'Ada Again,QX-ADA@example.com,Member,,,Yes',
        ...$extraRows,
    ])."\n";
}

/**
 * @return array<string, mixed>
 */
function audienceMapping(): array
{
    return [
        'email_column' => 'Email',
        'invite' => ['column' => 'Status', 'values' => ['Member' => true, 'Never joined' => false]],
        'hidden_from_member_list' => ['column' => 'Show in directory', 'values' => ['Yes' => false, 'No' => true]],
        'labels' => [
            ['column' => 'Tags', 'separator' => ',', 'values' => [
                'Founding member' => ['access_groups' => ['Paid'], 'member_tags' => ['Founder']],
                'Newsletter' => [],
            ]],
            ['column' => 'Access', 'separator' => ',', 'values' => ['Paid' => ['access_groups' => ['Paid']]]],
        ],
    ];
}

/**
 * Runs the command with the file and the mapping written in the folder of the test
 *
 * @param  array<string, mixed>|string|null  $mapping
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function audienceRun(string $folder, string $csv, array|string|null $mapping = null, array $options = []): array
{
    file_put_contents($folder.'/audience.csv', $csv);
    file_put_contents($folder.'/mapping.json', is_string($mapping) ? $mapping : json_encode($mapping ?? audienceMapping(), JSON_THROW_ON_ERROR));
    $code = Artisan::call('communities:import-audience', [
        'community' => 'qxaudience-example',
        'file' => $folder.'/audience.csv',
        '--mapping' => $folder.'/mapping.json',
        '--as' => 'qx-owner@example.com',
        ...$options,
    ]);

    return [$code, Artisan::output()];
}

/**
 * The counts of every table that an import writes
 *
 * @return array<string, int>
 */
function audienceTableCounts(): array
{
    $counts = [];
    foreach (['community_invitations', 'community_invitation_access_groups', 'community_invitation_member_tags', 'invitation_imports', 'invitation_import_rows', 'invitation_mails', 'community_members'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

test('the dry run prints what the import does and changes nothing (#1396)', function () {
    $before = audienceTableCounts();

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);

    expect($code)->toBe(0)
        ->and(audienceTableCounts())->toBe($before)
        ->and($output)->toContain('Dry run: nothing was changed.')
        ->toContain('Rows of the file: 6')
        ->toContain('Not selected by the mapping: 1')
        ->toContain('Can be invited now: 2')
        ->toContain('Can be invited on a later run: 0')
        ->toContain('Skipped, a member already: 1')
        ->toContain('Refused: 2');
    Queue::assertNotPushed(SendInvitationImportMail::class);
});

test('the import invites the selected rows with the access groups, the tags and the carried choice of the mapping, and skips a member (#1396)', function () {
    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    $ada = CommunityInvitation::query()->where('email', 'qx-ada@example.com')->sole();
    $grace = CommunityInvitation::query()->where('email', 'qx-grace@example.com')->sole();
    $import = InvitationImport::query()->sole();

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 2')->toContain('Skipped, a member already: 1')->toContain('Not selected by the mapping: 1')
        ->toContain('With the choice to be hidden: 1')
        ->and(CommunityInvitation::query()->count())->toBe(2)
        ->and($ada->accessGroups()->pluck('name')->all())->toBe(['Paid'])
        ->and($ada->memberTags()->pluck('name')->all())->toBe(['Founder'])
        ->and($ada->hidden_from_member_list)->toBeFalse()
        ->and($grace->accessGroups()->count())->toBe(0)
        ->and($grace->memberTags()->count())->toBe(0)
        ->and($grace->hidden_from_member_list)->toBeTrue()
        ->and($import->user_id)->toBe($this->owner->id)
        ->and($import->state)->toBe(KnowiiInvitationImportState::Sending)
        ->and(DB::table('invitation_mails')->count())->toBe(2)
        ->and($this->c['member']->refresh()->belongsToCommunity($this->community))->toBeTrue();
    Queue::assertPushed(SendInvitationImportMail::class, 2);
});

test('a refused row has its row number and its reason, and the report prints no address (#1396)', function () {
    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Refused: 2')
        ->toContain('Row 6: invalid_email: This is not a valid email address')
        ->toContain('Row 7: duplicate_in_file: This address is on row 2 already')
        ->not->toContain('@')
        ->not->toContain('not-an-address')
        ->not->toContain('Example');
});

test('a value of the file that the mapping does not list refuses the run, also the dry run, with the list (#1396)', function (bool $dryRun) {
    $before = audienceTableCounts();

    [$code, $output] = audienceRun($this->folder, audienceCsv(
        'Zoe Example,qx-zoe@example.com,Banned,"VIP, Newsletter",,Maybe',
        'Yan Example,qx-yan@example.com,Member,VIP,,Yes',
        'Who Example,qx-who@example.com,Member,qx-leak@example.com,,Yes',
    ), null, $dryRun ? ['--dry-run' => true] : ['--force' => true]);

    expect($code)->toBe(1)
        ->and(audienceTableCounts())->toBe($before)
        ->and($output)->toContain('The mapping does not fit the file. Nothing was changed.')
        ->toContain('Column "Status" holds a value that the mapping does not list: "Banned" (1 row)')
        ->toContain('Column "Tags" holds a value that the mapping does not list: "VIP" (2 rows)')
        ->toContain('Column "Tags" holds a value that the mapping does not list: a value with @ (1 row)')
        ->toContain('Column "Show in directory" holds a value that the mapping does not list: "Maybe" (1 row)')
        ->not->toContain('qx-leak');
    Queue::assertNotPushed(SendInvitationImportMail::class);
})->with(['dry run' => true, 'run' => false]);

test('a mapping that names a missing column, a group or a tag that the community does not have, or an unknown key refuses the run (#1396)', function () {
    $mapping = audienceMapping();
    $mapping['email_column'] = 'E-mail';
    $mapping['labels'][0]['values']['Founding member'] = ['access_groups' => ['Gold'], 'member_tags' => ['Pioneer']];
    $mapping['hidden'] = true;

    [$code, $output] = audienceRun($this->folder, audienceCsv(), $mapping, ['--dry-run' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('The mapping has an unknown key: "hidden"')
        ->toContain('The file has no column "E-mail"')
        ->toContain('The community has no access group "Gold"')
        ->toContain('The community has no member tag "Pioneer"');
});

test('a mapping that is not JSON, or a file that cannot be read, refuses the run (#1396)', function () {
    [$code, $output] = audienceRun($this->folder, audienceCsv(), '{not json', ['--dry-run' => true]);
    expect($code)->toBe(1)->and($output)->toContain('The mapping file is not valid JSON');

    file_put_contents($this->folder.'/mapping.json', json_encode(audienceMapping(), JSON_THROW_ON_ERROR));
    $code = Artisan::call('communities:import-audience', [
        'community' => 'qxaudience-example',
        'file' => $this->folder.'/nothing.csv',
        '--mapping' => $this->folder.'/mapping.json',
        '--as' => 'qx-owner@example.com',
        '--dry-run' => true,
    ]);
    expect($code)->toBe(1)->and(Artisan::output())->toContain('The audience file cannot be read');
});

test('the account that invites must manage the members of the community, and must exist (#1396)', function () {
    $this->c['member']->forceFill(['email' => 'qx-plain@example.com'])->save();

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true, '--as' => 'qx-plain@example.com']);
    expect($code)->toBe(1)->and($output)->toContain('This account cannot invite people to this community')
        ->and(CommunityInvitation::query()->count())->toBe(0);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true, '--as' => 'qx-nobody@example.com']);
    expect($code)->toBe(1)->and($output)->toContain('No account has this email address.');

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
    expect($code)->toBe(0);
});

test('without --force the run asks first, and a no changes nothing (#1396)', function () {
    file_put_contents($this->folder.'/audience.csv', audienceCsv());
    file_put_contents($this->folder.'/mapping.json', json_encode(audienceMapping(), JSON_THROW_ON_ERROR));

    $this->artisan('communities:import-audience', [
        'community' => 'qxaudience-example',
        'file' => $this->folder.'/audience.csv',
        '--mapping' => $this->folder.'/mapping.json',
        '--as' => 'qx-owner@example.com',
    ])
        ->expectsConfirmation('Invite up to 4 people to this community now?', 'no')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertSuccessful();

    expect(CommunityInvitation::query()->count())->toBe(0);
});

test('the import stops cleanly at a daily cap, says how many rows are left, and the next run continues without a double invitation (#1396)', function (string $cap, string $words) {
    config([$cap => 1]);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
    $ada = CommunityInvitation::query()->where('email', 'qx-ada@example.com')->sole();

    expect($code)->toBe(2)
        ->and($output)->toContain('Invited: 1')
        ->toContain('Stopped: '.$words)
        ->toContain('Left for a later run: 3')
        ->toContain('Run the same command again later')
        ->and(CommunityInvitation::query()->pluck('email')->all())->toBe(['qx-ada@example.com']);

    // The dry run of the next day says what goes now
    $this->travel(25)->hours();
    [, $dry] = audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);
    expect($dry)->toContain('Can be invited now: 1')->toContain('Skipped, invited already: 1');

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 1')
        ->toContain('Skipped, invited already: 1')
        ->toContain('Skipped, a member already: 1')
        ->toContain('Left for a later run: 0')
        ->not->toContain('Stopped')
        ->and(CommunityInvitation::query()->orderBy('email')->pluck('email')->all())->toBe(['qx-ada@example.com', 'qx-grace@example.com'])
        ->and(CommunityInvitation::query()->where('email', 'qx-ada@example.com')->sole()->cuid)->toBe($ada->cuid)
        ->and(DB::table('invitation_mails')->count())->toBe(2);
    Queue::assertPushed(SendInvitationImportMail::class, 2);
})->with([
    'community' => ['mail.invitations.per_community_per_day', 'A community sends at most 1 invitation emails in 24 hours.'],
    'account' => ['mail.invitations.per_account_per_day', 'An account sends at most 1 invitation emails in 24 hours, in all its communities.'],
    'instance' => ['mail.invitations.per_instance_per_day', 'This instance cannot send so many invitation emails now.'],
]);

test('a cap that is full already stops the run before any import, and the dry run says so (#1396)', function () {
    config(['mail.invitations.per_community_per_day' => 2]);
    DB::table('invitation_mails')->insert(array_fill(0, 2, ['community_id' => $this->community->id, 'user_id' => $this->owner->id, 'created_at' => now()->subHour()]));

    [, $dry] = audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);
    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($dry)->toContain('Can be invited now: 0')->toContain('Can be invited on a later run: 2')
        ->and($code)->toBe(2)
        ->and($output)->toContain('Invited: 0')
        ->toContain('Stopped: A community sends at most 2 invitation emails in 24 hours.')
        ->toContain('2026-12-20 09:00 UTC')
        ->toContain('Left for a later run: 4')
        ->and(InvitationImport::query()->count())->toBe(0)
        ->and(CommunityInvitation::query()->count())->toBe(0);
});

test('the import stops while the mail budget holds mail (#1396)', function () {
    DB::table('mail_usage_months')->insert(['cuid' => 'audienceimporthold0000000', 'month' => '2026-12-01', 'sent_count' => 0, 'held_until' => now()->addHours(3), 'created_at' => now(), 'updated_at' => now()]);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(2)
        ->and($output)->toContain('Stopped: This instance holds its mail now.')
        ->and(CommunityInvitation::query()->count())->toBe(0);
});

test('the import stops at the mail that the month quota leaves before the hold (#1396)', function () {
    config(['mail.budget.monthly_quota' => 100, 'mail.budget.hold_percent' => 95]);
    DB::table('mail_usage_months')->insert(['cuid' => 'audienceimportmonth000000', 'month' => '2026-12-01', 'sent_count' => 94, 'created_at' => now(), 'updated_at' => now()]);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(2)
        ->and($output)->toContain('Invited: 1')
        ->toContain('Stopped: This import needs 1 emails. This instance cannot send so many this month.')
        ->and(CommunityInvitation::query()->pluck('email')->all())->toBe(['qx-ada@example.com']);
});

test('without the column invite every row is selected, and empty values must be listed (#1396)', function () {
    $mapping = audienceMapping();
    unset($mapping['invite']);
    $mapping['hidden_from_member_list']['values'][''] = false;

    [$code, $output] = audienceRun($this->folder, "Email,Show in directory,Tags,Access\nqx-one@example.com,,,\nqx-two@example.com,No,,\n", $mapping, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 2')->toContain('Not selected by the mapping: 0')
        ->and(CommunityInvitation::query()->where('hidden_from_member_list', true)->pluck('email')->all())->toBe(['qx-two@example.com']);
});

test('the audience file: a byte order mark, a semicolon, a quoted cell over two lines, an empty line; and a file that is not UTF-8 (#1396)', function () {
    $file = AudienceFile::parse("\xEF\xBB\xBFName;Email;Tags\n\"Ada; Example\";qx-ada@example.com;\"Founding member,\nNewsletter\"\n\n Grace ; qx-grace@example.com ;\n");

    expect($file->header)->toBe(['Name', 'Email', 'Tags'])
        ->and($file->rows)->toBe([
            2 => ['Ada; Example', 'qx-ada@example.com', "Founding member,\nNewsletter"],
            4 => ['Grace', 'qx-grace@example.com', ''],
        ])
        ->and(fn () => AudienceFile::parse("Email\nqx-\xff@example.com\n"))->toThrow(AudienceImportRefused::class, 'Save the audience file as CSV UTF-8');
});

test('a file of more than 1000 selected rows goes in several imports, and a duplicate across them is refused (#1396)', function () {
    config(['mail.invitations.per_community_per_day' => 2000, 'mail.invitations.per_account_per_day' => 2000, 'mail.invitations.per_instance_per_day' => 2000]);
    $rows = ['Email'];
    foreach (range(1, 1001) as $index) {
        $rows[] = 'qx-person-'.$index.'@example.com';
    }
    $rows[] = 'QX-PERSON-1@example.com';
    $mapping = ['email_column' => 'Email'];

    [$code, $output] = audienceRun($this->folder, implode("\n", $rows)."\n", $mapping, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 1001')
        ->toContain('Row 1003: duplicate_in_file: This address is on row 2 already')
        ->toContain('Left for a later run: 0')
        ->and(InvitationImport::query()->count())->toBe(2)
        ->and(CommunityInvitation::query()->count())->toBe(1001);
});

test('a run after the 7 days of an invitation skips the people invited before, expired or not, and invites the next rows (#1396)', function () {
    config(['mail.invitations.per_community_per_day' => 2]);
    $csv = "Email\nqx-a@example.com\nqx-b@example.com\nqx-c@example.com\n";
    $mapping = ['email_column' => 'Email'];

    [$code] = audienceRun($this->folder, $csv, $mapping, ['--force' => true]);
    $first = CommunityInvitation::query()->orderBy('email')->pluck('cuid', 'email')->all();
    expect($code)->toBe(2)->and(array_keys($first))->toBe(['qx-a@example.com', 'qx-b@example.com']);

    $this->travel(9)->days();
    [$code, $output] = audienceRun($this->folder, $csv, $mapping, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 1')
        ->toContain('Skipped, invited already: 2')
        ->toContain('Left for a later run: 0')
        ->and(CommunityInvitation::query()->orderBy('email')->pluck('cuid', 'email')->all())->toBe([...$first, 'qx-c@example.com' => CommunityInvitation::query()->where('email', 'qx-c@example.com')->value('cuid')])
        ->and(DB::table('invitation_mails')->count())->toBe(3);
    Queue::assertPushed(SendInvitationImportMail::class, 3);
});

test('a later run skips an address that an earlier import sent an invitation to, also after a manager cancelled it; a person who joined is a member (#1396)', function () {
    audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
    // A manager cancels the invitation of Grace; Ada joins by the link of her mail
    CommunityInvitation::query()->where('email', 'qx-grace@example.com')->delete();
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);
    app(AcceptsCommunityInvitations::class)->accept($ada, CommunityInvitation::query()->where('email', 'qx-ada@example.com')->sole());

    $this->travel(2)->days();
    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 0')
        ->toContain('Skipped, invited already: 1')
        ->toContain('Skipped, a member already: 2')
        // Grace has no invitation any more: the line of a choice not carried does not count her
        ->toContain('The choice to be hidden not carried, another invitation is there: 0')
        ->and(CommunityInvitation::query()->count())->toBe(0)
        ->and(DB::table('invitation_mails')->count())->toBe(2);
});

test('a later run counts a person whose carried choice a join applied as a member, then after a leave as invited already, and never as a choice not carried (#1396)', function (string $way) {
    audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
    $grace = User::factory()->withUserProfile()->create(['email' => 'qx-grace@example.com']);
    match ($way) {
        'the mail link' => app(AcceptsCommunityInvitations::class)->accept($grace, CommunityInvitation::query()->where('email', 'qx-grace@example.com')->sole()),
        'an invite link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($grace, InviteLink::factory()->create(['community_id' => $this->community->id])->token),
    };
    expect($grace->refresh()->show_in_member_list)->toBeFalse();

    $this->travel(2)->days();
    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 0')
        ->toContain('Skipped, a member already: 2')
        ->toContain('Skipped, invited already: 1')
        ->toContain('The choice to be hidden not carried, another invitation is there: 0');

    // Grace leaves: her choice was carried and applied once
    app(LeavesCommunities::class)->leave($grace->refresh(), $this->community);
    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 0')
        ->toContain('Skipped, a member already: 1')
        ->toContain('Skipped, invited already: 2')
        ->toContain('The choice to be hidden not carried, another invitation is there: 0')
        ->and(DB::table('invitation_mails')->count())->toBe(2);
})->with(['the mail link', 'an invite link']);

test('a row whose address has another invitation is skipped, and the report says when its choice to be hidden is not carried (#1396)', function () {
    $this->community->communityInvitations()->create(['email' => 'qx-grace@example.com', 'role' => 'member']);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Invited: 1')
        ->toContain('Skipped, invited already: 1')
        ->toContain('With the choice to be hidden: 0')
        ->toContain('The choice to be hidden not carried, another invitation is there: 1')
        ->and(CommunityInvitation::query()->where('email', 'qx-grace@example.com')->sole()->hidden_from_member_list)->toBeFalse();
});

test('an access group that an entitlement rule gives is not given by hand through an import (#1396)', function () {
    AccessGroupRule::query()->create(['access_group_id' => $this->paid->id, 'entitlement_key' => 'qx-paid-plan']);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('The access group "Paid" comes from an entitlement rule: leave it out, the rule gives it at the join');
});

test('the account that loses its right during a run ends it: the report still prints, and no preview stays (#1396)', function () {
    $admin = $this->c['admin'];
    $admin->forceFill(['email' => 'qx-admin@example.com'])->save();
    $real = app(ConfirmsInvitationImports::class);
    $community = $this->community;
    // The admin becomes a plain member just before the confirm of the first set
    app()->instance(ConfirmsInvitationImports::class, new readonly class($real, $community, $admin) implements ConfirmsInvitationImports
    {
        public function __construct(private ConfirmsInvitationImports $real, private Community $community, private User $admin) {}

        public function confirm(User $user, InvitationImport $import): InvitationImport
        {
            $this->community->users()->updateExistingPivot($this->admin->id, ['role' => 'member']);

            return $this->real->confirm($user, $import);
        }
    });
    app()->forgetInstance(ImportsAudiences::class);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true, '--as' => 'qx-admin@example.com']);

    expect($code)->toBe(1)
        ->and($output)->toContain('Invited: 0')
        ->toContain('Left for a later run: 4')
        ->toContain('Stopped: '.ImportAudience::NO_RIGHT_ANY_MORE)
        ->toContain('Fix the cause, then run the same command again')
        ->and(InvitationImport::query()->count())->toBe(0)
        ->and(CommunityInvitation::query()->count())->toBe(0);
});

test('a second run for the same community at the same time is refused (#1396)', function () {
    config(['database.connections.audience_second' => config('database.connections.'.config('database.default'))]);
    $other = DB::connection('audience_second');
    $other->select('select pg_advisory_lock(?, ?)', [ImportAudience::LOCK_RUN, $this->community->id]);
    try {
        [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
        [$dryCode] = audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);
    } finally {
        $other->select('select pg_advisory_unlock(?, ?)', [ImportAudience::LOCK_RUN, $this->community->id]);
        DB::purge('audience_second');
    }

    expect($code)->toBe(1)->and($dryCode)->toBe(1)
        ->and($output)->toContain(ImportAudience::ANOTHER_RUN)
        ->and(CommunityInvitation::query()->count())->toBe(0);

    [$code] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
    expect($code)->toBe(0);
});

test('a dry run keeps the preview that the account made on the page, a real run replaces it (#1396)', function () {
    $page = app(CreatesInvitationImports::class)->create($this->owner, $this->community, InvitationCsv::parse("email\nqx-page@example.com\n")->records, []);

    audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);
    expect(InvitationImport::query()->whereKey($page->id)->exists())->toBeTrue();

    audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);
    expect(InvitationImport::query()->whereKey($page->id)->exists())->toBeFalse();
});

test('the log lines of a dry run say that it is one (#1396)', function () {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines) {
        $lines[] = [$event->message, $event->context];
    });

    audienceRun($this->folder, audienceCsv(), null, ['--dry-run' => true]);
    Log::info('Qx after the dry run');

    $byMessage = collect($lines)->groupBy(fn (array $line) => $line[0]);
    expect($byMessage['Invitation import checked']->every(fn (array $line) => ($line[1]['audience_dry_run'] ?? false) === true))->toBeTrue()
        ->and($byMessage['Audience import run'][0][1]['dry_run'])->toBeTrue()
        ->and($byMessage['Qx after the dry run'][0][1])->not->toHaveKey('audience_dry_run');
});

test('values of the file reach the console escaped and without control characters (#1396)', function () {
    [$code, $output] = audienceRun($this->folder, audienceCsv("Zed Example,qx-zed@example.com,Member,\"Bad<fg=red>x</>, Ring\x07Bell\",,Yes"), null, ['--dry-run' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('"Bad<fg=red>x</>"')
        ->toContain('"RingBell"')
        ->not->toContain("\x07");
});

test('the audience file: CRLF, line ends that are all a lone CR, empty lines before the header, a column twice, too many cells (#1396)', function () {
    expect(AudienceFile::parse("Email\r\nqx-a@example.com\r\n")->rows)->toBe([2 => ['qx-a@example.com']])
        ->and(AudienceFile::parse("Email\rqx-a@example.com\rqx-b@example.com\r")->rows)->toBe([2 => ['qx-a@example.com'], 3 => ['qx-b@example.com']])
        // The rows are numbered by their place in the file
        ->and(AudienceFile::parse("\n\nEmail\nqx-a@example.com\n")->rows)->toBe([4 => ['qx-a@example.com']])
        ->and(AudienceFile::parse("Email,Tags,Name\nqx-a@example.com,VIP,Ada\n", ['Email'])->rows)->toBe([2 => [0 => 'qx-a@example.com']])
        ->and(fn () => AudienceFile::parse(implode(',', range(1, Constants::MAX_AUDIENCE_FILE_COLUMNS + 1))."\n"))
        ->toThrow(AudienceImportRefused::class, 'Row 1 of the audience file holds more than '.Constants::MAX_AUDIENCE_FILE_COLUMNS.' cells.');

    [$code, $output] = audienceRun($this->folder, "Email,Email\nqx-a@example.com,qx-b@example.com\n", ['email_column' => 'Email'], ['--dry-run' => true]);
    expect($code)->toBe(1)->and($output)->toContain('The file has the column "Email" twice');
});
