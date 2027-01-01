<?php

use App\Support\LegalPages;
use Illuminate\Support\Facades\File;

/**
 * The templates of the legal texts (#1653, ADR 0055): neutral texts in resources/legal-templates, for an operator who
 * starts its own texts. Nothing serves them: an operator copies them to storage/app/legal, replaces every mark, and
 * removes the draft notice (SELF_HOSTING.md, "Legal pages").
 */
function legalTemplatesFolder(): string
{
    return resource_path('legal-templates');
}

dataset('legal templates', array_map(static fn (string $file): array => [$file.'.md'], array_values(LegalPages::PAGES)));

test('the repository holds seven templates: one text for each legal page, and an example of the sub-processors', function () {
    $files = array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::files(legalTemplatesFolder()));
    sort($files);

    expect($files)->toBe(['content-policy.md', 'dpa.md', 'imprint.md', 'policy.md', 'security.md', 'subprocessors.example.json', 'terms.md'])
        ->and(File::directories(legalTemplatesFolder()))->toBe([]);
});

test('a template is a draft, with a title and no date', function (string $file) {
    $contents = File::get(legalTemplatesFolder().'/'.$file);
    $frontMatter = explode("\n---\n", $contents, 2)[0];

    expect(str_starts_with($contents, "---\ntitle: "))->toBeTrue()
        ->and($frontMatter)->toContain("\ndraft: true")
        ->and($frontMatter)->not->toContain('updated');
})->with('legal templates');

test('a template that an operator copies shows the draft notice, and has no version', function (string $file) {
    $slug = (string) array_search(basename($file, '.md'), LegalPages::PAGES, true);
    $this->useLegalFolder([$file => File::get(legalTemplatesFolder().'/'.$file)]);

    expect(LegalPages::updated($slug))->toBeNull();
    $this->get('/'.$slug)->assertOk()->assertInertia(fn ($page) => $page
        ->where('draft', true)
        ->where('updated', null)
        ->where('html', fn (string $html) => str_contains($html, '<h1>') && str_contains($html, '[TODO:') && ! str_contains($html, '{{')));
})->with('legal templates');

test('a template uses only the placeholders that the code fills', function (string $file) {
    $contents = File::get(legalTemplatesFolder().'/'.$file);

    expect(LegalPages::fillPlaceholders($contents))->not->toContain('{{')->not->toContain('}}');
})->with('legal templates');

test('a template marks what only the operator knows', function (string $file) {
    $contents = File::get(legalTemplatesFolder().'/'.$file);

    expect($contents)->toContain('[TODO: ');
    // A mark is closed on its line, and says what to write
    foreach (explode('[TODO:', $contents) as $index => $part) {
        if ($index > 0) {
            $mark = strstr($part, ']', true);
            expect($mark)->toBeString()->and(str_contains((string) $mark, "\n"))->toBeFalse()->and(strlen(trim((string) $mark)))->toBeGreaterThan(5);
        }
    }
})->with('legal templates');

test('a template names the operator, its contact address and its site only through a placeholder', function () {
    $all = '';
    foreach (array_values(LegalPages::PAGES) as $file) {
        $all .= File::get(legalTemplatesFolder().'/'.$file.'.md');
    }

    expect($all)->toContain('{{operator}}')->toContain('{{contact}}')->toContain('(mailto:{{contact}})')->toContain('{{site}}')
        // The placeholders of the platform stay
        ->toContain('{{subprocessors}}')->toContain('{{subprocessors.community}}')->toContain('{{cookies.session}}')->toContain('{{sign_in_provider}}')->toContain('{{retention.session}}')
        // No address is typed: every mailto link holds the placeholder, and no text holds an "@"
        ->and(substr_count($all, 'mailto:'))->toBe(substr_count($all, 'mailto:{{contact}}'))
        ->and($all)->not->toContain('@');
});

test('the template of the privacy policy tells about the answers to events, with the period of the configuration (#1515)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)
        ->toContain('Your answers to events (yes, replay only or no), until {{retention.event_answers}} after the event or until you leave the community. The host and the team of an event see who answered yes or replay only. They do not see when you open the meeting. {{#feature rooms}}Your voice, your camera and your screen go to the people in the room while you send them. We do not keep them, unless the session is recorded and you said yes{{/feature}}{{#feature recordings}}: point 11 says what we keep then{{/feature}}{{#feature rooms}}. While a live session runs, the server knows who is in the room, to let people in and out, and whose hand is up and since when, so that everybody in the room sees who asked first. {{retention.room_places}} after you leave, or when the session ends, this is gone. We keep who opened a session, until the event is deleted or you delete your account. When the team removes you from a session, we keep that until the session ends. In small groups, we keep who belongs to which group until the session ends. {{/feature}}We keep no list of who came to a meeting{{#feature recordings}}, but when a session is recorded we keep who said yes to it{{/feature}}.')
        ->toContain('Answers to events: {{retention.event_answers}} after the event, or until you leave the community.');
});

test('the template of the terms asks not to record other people with another tool, where the instance has live rooms (#1939)', function () {
    expect(File::get(legalTemplatesFolder().'/terms.md'))->toMatch('/\{\{#feature rooms\}\}\s+5\. Do not record the voice, the picture or the screen of other people in a live room with another tool, unless each of them agreed before\.\s+\{\{\/feature\}\}/');
});

test('the templates tell about the chat of a live session, where the instance has live rooms (#1935)', function (string $file, string $words) {
    $text = File::get(legalTemplatesFolder().'/'.$file);

    // The words stand between the marks of the live rooms, and nowhere else
    expect(substr_count($text, $words))->toBe(1)
        ->and($text)->toContain('{{#feature rooms}}'.$words.'{{/feature}}');
})->with([
    'who reads it' => ['policy.md', ' What you write in the chat of a live session stays on the page of the event, for the members who can open the event, also members who join later, until you or the team of the community delete it, or until the event is deleted.'],
    'the email of a mention' => ['policy.md', ' When you mention a member in the chat of a live session, only a member who can join the session and is not in it can get such an email.'],
    'the report' => ['content-policy.md', ' (also one of a live session)'],
    'the data that the community gives' => ['dpa.md', 'live rooms with their chat, '],
]);

test('the template of the privacy policy tells what is kept about a plan by hand, where the instance has plans (#1910)', function () {
    expect(File::get(legalTemplatesFolder().'/policy.md'))->toContain('until you delete your account.{{#feature plans}} When the team of this site gives a plan or an exemption to a community by hand or ends it, we keep which one, the dates, the reason and which account did it, until the community is deleted. When that account is deleted, the record names nobody. When you are the owner or an administrator of a community whose plan has a number of members, the notifications that it is nearly full or full (which message, and when you saw it).{{/feature}}');
});

test('the templates tell about the reports of content, with the period of the configuration (#1394, ADR 0081)', function () {
    $folder = legalTemplatesFolder();

    expect(File::get($folder.'/policy.md'))
        ->toContain('and the decisions of the team of a community about your content or your membership, with the rule and the note of the team, and, when you are in the team of a community, the decisions that you make there, with the rule and your note.')
        ->toContain('the decisions about your content, and, when you are in the team of a community, the decisions that you made there (the kind of item, the item except when it is a member profile, what was done, the rule, your note and the date). It never says who reported.')
        ->toContain('Your data export holds the reports that you sent (also a report that you withdrew while we keep its case for a contest or a request of an authority)')
        ->toContain('A report whose case is still open is left out. So is a report on an item that few members could read: when the members other than you who could read it, at the time of the report or today, are not more than the people who reported it, as in a direct message between two people. A report on an item whose conversation or space is gone is left out too.')
        ->toContain('For a direct message, they see the reported message and up to five earlier messages of its author and of the people who reported it. A message of another participant in between shows without its text or the name of its author. They see nothing else of the conversation.')
        ->toContain('A report of illegal content also goes to {{operator}}, without your name.')
        ->toContain('Reports and decisions: while a report waits for a decision, and 365 days at most; then {{retention.reports}} after the decision')
        ->toContain('When you delete your account, the text of your reports is deleted, or, while a contest or a request of an authority about a report is open, when it ends;')
        ->and(File::get($folder.'/content-policy.md'))
        ->toContain('{{operator}} also receives such a report, without your name.')
        ->toContain('When you report one, the team sees that message and up to five earlier messages that its author, you or another person who reported it wrote in the conversation. A message of another participant in between shows without its text or name. The team sees nothing else.')
        ->toContain('Anyone can also report content by email, members and people who are not members alike: for the content of the owner of a community, when you are not a member, or if you prefer email, write to [{{contact}}](mailto:{{contact}}) with:')
        ->and(File::get($folder.'/terms.md'))->toContain('You can contest a decision within six months by writing to [{{contact}}](mailto:{{contact}}).')
        ->and(File::get($folder.'/dpa.md'))->toContain('The Processor keeps the reports of content and the moderation decisions of the community');
});

test('the template of the privacy policy tells who sees the member list of a community, and what an entry holds (#148)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)
        ->toContain('The members of a community see its member list: your name, your username, your picture, your headline, your role and the date you joined.')
        ->not->toContain('The owner and the administrators of a community see its member list.');
});

test('the template of the privacy policy tells about the member tags, who sees them and how long they stay (#1389)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)
        ->toContain('your access groups, and why you have each one (who gave it to you or took it away, whether an invitation, an invite link or your account at a sign-in provider gave it, the dates, the number of days when you got it for a time, and a short note), the tags that the managers of a community put on you, the lessons')
        ->toContain('The managers of a community can put tags on you, for example "Founder". A tag is a short name and holds no other text.')
        ->toContain('The members of a community see the tags that its managers chose to show, on your profile and in the member list there. The owner, the administrators and the moderators who manage members see all your tags in that community. Your data export lists all of them.')
        ->toContain('15. Tags: until a manager removes the tag, you leave the community, or you delete your account.');
});

test('the template of the privacy policy tells that an invitation can carry access groups and tags (#1390)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)
        ->toContain('the invitations sent to your email address, with the person who sent them, and the access groups, with the number of days, and the tags that they give when you join,')
        ->toContain('when a manager of a community invites you, they give us your email address, and they can choose the access groups and the tags that you get when you join.');
});

test('the template of the privacy policy tells that the move of a community can carry the choice to be hidden from its member list (#1396)', function () {
    expect(File::get(legalTemplatesFolder().'/policy.md'))
        ->toContain('When a community moves to Knowii from another tool, its owner can ask us to import its people. With your address, the owner can then give us the choice that you made in that tool to be hidden from its member list. The managers of the community see this choice on your invitation. When you then join that community, in any way, you are hidden from the member lists of all your communities on Knowii. You can change this in your profile.');
});

test('the template of the privacy policy tells that the managers of a community choose the access groups of every new member (#1398)', function () {
    expect(File::get(legalTemplatesFolder().'/policy.md'))
        ->toContain('You can change this in your profile. The managers of a community can also choose access groups that every new member gets when they join.');
});

test('the template of the privacy policy tells about the state of the "Getting started" card and how long it stays (#1398)', function () {
    expect(File::get(legalTemplatesFolder().'/policy.md'))
        ->toContain('which you can change at any time, the state of the "Getting started" card of each community that you joined (shown, hidden by you, or done), and the notifications')
        ->toContain('12. Follows, mutes, space levels and the state of the "Getting started" card: while you are a member of the community.');
});

test('the template of the privacy policy tells about the joins through an invite link (#1391)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)
        ->toContain('the invitations sent to your email address, with the person who sent them, and the access groups, with the number of days, and the tags that they give when you join, the invite link through which you joined a community, if you used one, and the date, what you read')
        ->toContain('Your data export lists all of them. The owner and the administrators of a community see who joined it through each of its invite links.')
        ->toContain('16. Joins through an invite link: {{retention.invite_link_uses}} after you joined, or until you leave the community, a manager deletes the link, or you delete your account.');
});

test('the template of the privacy policy tells about the invitations from a file and the legal basis of the invitations (#1390)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)
        ->toContain('A manager can also invite many people at once with a file. We read the file one time and do not keep it. The record of that import keeps your address, whether the invitation went out, and why a row was refused.')
        ->toContain('The record of an import from a file: deleted {{retention.invitation_imports}} after the invitations were sent, or {{retention.invitation_import_previews}} after the upload when nobody sent them.')
        ->toContain('To send the invitations of a community: the legitimate interest of the community that invites you (art. 6(1)(f)); the owner of the community decides who is invited.');
});

test('the template of the privacy policy tells about the community and the time of each invitation email that an account sends (#1390)', function () {
    $policy = File::get(legalTemplatesFolder().'/policy.md');

    expect($policy)->toContain('and counters by IP address that limit the number of requests (rate limits) and, for each invitation email that you send, the community and the time, kept {{retention.invitation_mails}}, to limit the invitation emails of an account and of a community.');
});

test('the imprint template keeps only its headings and the source code of the project', function () {
    $body = explode("\n---\n", File::get(legalTemplatesFolder().'/imprint.md'), 2)[1] ?? '';
    $lines = array_values(array_filter(array_map(trim(...), explode("\n", $body)), static fn (string $line): bool => $line !== ''));

    foreach ($lines as $line) {
        expect(str_starts_with($line, '#') || str_starts_with($line, '[TODO: ') || str_contains($line, 'github.com/knowii-oss/knowii'))->toBeTrue();
    }
    expect($lines)->toContain('## Publisher', '## Responsible person', '## Contact', '## Hosting', '## Source code');
});

test('the example of the sub-processors is a valid list that the code reads', function () {
    $example = File::get(legalTemplatesFolder().'/subprocessors.example.json');
    $decoded = json_decode($example, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded)->toBeArray()->toHaveCount(2)
        ->and(array_is_list($decoded))->toBeTrue();
    foreach ($decoded as $entry) {
        expect(array_keys($entry))->toBe(['name', 'country', 'purpose', 'safeguard', 'scope'])
            ->and($entry['name'])->toStartWith('Example ');
    }

    // Under its real name, the file gives the list
    $this->useLegalFolder([LegalPages::SUBPROCESSORS_FILE => $example]);

    expect(array_column(LegalPages::subprocessors(), 'name'))->toBe(array_column($decoded, 'name'));
});

test('nothing serves the templates: no file of the application, the configuration or the routes names their folder', function () {
    $name = 'legal-templates';
    $naming = [];
    $read = 0;

    foreach (['app', 'config', 'routes'] as $folder) {
        foreach (File::allFiles(base_path($folder)) as $file) {
            $read++;
            if (str_contains($file->getContents(), $name)) {
                $naming[] = $folder.'/'.$file->getRelativePathname();
            }
        }
    }

    expect($read)->toBeGreaterThan(300)->and($naming)->toBe([]);
});

test('with an empty folder no legal page is served, although the templates exist', function (string $file) {
    $slug = (string) array_search(basename($file, '.md'), LegalPages::PAGES, true);
    $this->useLegalFolder();

    expect(File::isFile(legalTemplatesFolder().'/'.$file))->toBeTrue()
        ->and(LegalPages::exists($slug))->toBeFalse()
        ->and(LegalPages::available())->toBe([]);
    $this->get('/'.$slug)->assertNotFound();
})->with('legal templates');

test('the example file of the sub-processors is not read under its example name', function () {
    $this->useLegalFolder(['subprocessors.example.json' => File::get(legalTemplatesFolder().'/subprocessors.example.json')]);

    expect(LegalPages::subprocessors())->toBe([]);
});

test('the template of the privacy policy tells why a person has an access group, who sees it and how long it is kept (#1452)', function () {
    expect(File::get(legalTemplatesFolder().'/policy.md'))
        ->toContain('see why you have each group, with the dates, the note and who gave it. You see it too, on the page "About" of the community: why you have the group, the dates and the note. Only the owner and the administrators see that an account at the sign-in provider gives it, and which invite link gave it.')
        ->toContain('20. Why you have an access group: while the reason holds, then {{retention.ended_grants}} after it ends, or until you leave the community or a manager removes you from it, a manager deletes the group, the community is deleted, or you delete your account. When you got the group for a number of days, a leave or a removal ends the reason and we keep it for the same {{retention.ended_grants}}, because each person gets such a time once for a group.')
        ->toContain('the notifications that tell you that your access to a group ends soon or ended (about which group, and when you saw it)')
        ->toContain('10. To send you an email some days before your access to a group of a community ends:')
        ->toContain('When your access to a group ends soon, you can get an email with the name of the group, the name of the community and the end.');
});

test('the terms of the template have a note for an operator who has plans (#1910)', function () {
    // Most instances have none: the sentence itself stays as it is
    expect(File::get(legalTemplatesFolder().'/terms.md'))->toContain('who moderates, and its own rules. [TODO: if your instance has plans, say that a plan can limit this]');
});
