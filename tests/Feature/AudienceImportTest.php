<?php

use App\Enums\KnowiiInvitationImportState;
use App\Jobs\SendInvitationImportMail;
use App\Models\AccessGroup;
use App\Models\CommunityInvitation;
use App\Models\InvitationImport;
use App\Models\MemberTag;
use App\Support\AudienceImports\AudienceFile;
use App\Support\AudienceImports\AudienceImportRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

    expect($code)->toBe(0)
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
        ->and($code)->toBe(0)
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

    expect($code)->toBe(0)
        ->and($output)->toContain('Stopped: This instance holds its mail now.')
        ->and(CommunityInvitation::query()->count())->toBe(0);
});

test('the import stops at the mail that the month quota leaves before the hold (#1396)', function () {
    config(['mail.budget.monthly_quota' => 100, 'mail.budget.hold_percent' => 95]);
    DB::table('mail_usage_months')->insert(['cuid' => 'audienceimportmonth000000', 'month' => '2026-12-01', 'sent_count' => 94, 'created_at' => now(), 'updated_at' => now()]);

    [$code, $output] = audienceRun($this->folder, audienceCsv(), null, ['--force' => true]);

    expect($code)->toBe(0)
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
