<?php

use App\Constants;
use App\Contracts\Programs\FollowsPrograms;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\MemberAlert;
use App\Models\Program;
use App\Support\CohortNotice;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\ReplayRequests;
use App\Support\LegalPages;
use App\Support\Rooms\RoomNote;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\StorageFiles;

/**
 * The legal texts of the hosted instance (#1653, ADR 0055): the files of deploy/, which its deploy copies to
 * storage/app/legal. The code holds no legal text, so these tests point `legal.path` at that folder and check the words
 * that the owner approved (#902, #903, #904, #77 and the issues that each test names). The neutral behaviour of the legal
 * pages is in LegalPagesTest, on the fixtures of tests/Fixtures/legal.
 *
 * The guard of the neutral names (tests/Unit/InstanceNeutralNamesTest.php) skips this file, and only this one: it names
 * the operator of the hosted instance on purpose. A fork that deletes the folder skips these tests.
 */
function hostedLegalFolder(): string
{
    return base_path('deploy/knowii.net/legal');
}

beforeEach(function () {
    // No skip when the folder is missing: a renamed folder must fail the build, not turn the word checks off in
    // silence. A repository without the texts of this hosted instance deletes this file with the folder.
    expect(is_dir(hostedLegalFolder()))->toBeTrue();

    config(['legal.path' => hostedLegalFolder()]);
});

dataset('hosted legal pages', [
    'privacy policy' => ['/privacy-policy', 'Privacy policy'],
    'terms of service' => ['/terms-of-service', 'Terms of service'],
    'data processing agreement' => ['/dpa', 'Data processing agreement'],
    'imprint' => ['/imprint', 'Imprint'],
    'content policy' => ['/content-policy', 'Content policy'],
    'security' => ['/security', 'Security'],
]);

test('every legal page is public and rendered on the server', function (string $url, string $title) {
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('Legal/Show')
        ->where('title', $title)
        ->where('html', fn (string $html) => str_contains($html, '<h1>'))
    );
})->with('hosted legal pages');

test('no legal page keeps an unknown placeholder', function (string $url) {
    $this->get($url)->assertInertia(fn ($page) => $page->where('html', fn (string $html) => ! str_contains($html, '{{')));
})->with('hosted legal pages');

test('the templates and the hosted texts have the same sentences about the recordings, in the blocks of the features (#1939)', function () {
    foreach (['policy' => 8, 'terms' => 1, 'dpa' => 3] as $file => $count) {
        $blocks = static function (string $folder) use ($file): array {
            preg_match_all('/\{\{#feature recordings\}\}(.*?)\{\{\/feature\}\}/s', File::get("{$folder}/{$file}.md"), $found);

            // Each one in one line: the indent of a list is no difference in the words
            return array_map(static fn (string $block): string => trim((string) preg_replace('/\s+/', ' ', $block)), $found[1]);
        };
        expect($blocks(base_path('resources/legal-templates')))->toHaveCount($count, $file)->toBe($blocks(hostedLegalFolder()));
    }
});

test('the sub-processors of the hosted instance include the services that it calls (#904)', function () {
    $names = implode(' ', array_column(LegalPages::subprocessors(), 'name'));

    expect($names)->toContain('Hetzner')->toContain('Cloudflare')->toContain('Resend')->toContain('EmailOctopus')->toContain('Plausible');
});

test('the privacy policy shows the retention periods of the configuration (ADR 0030)', function () {
    config(['session.lifetime' => 45, 'retention.waitlist_months' => 6]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'Sessions: 45 minutes after your last activity')
            && str_contains($html, 'Waitlist: it takes no new address. The addresses given before are deleted after the launch invitation, at most 6 months after you joined it.'))
    );
});

test('the privacy policy names the new email address that waits for its confirmation, with the period of the configuration (#1706)', function () {
    $sentence = 'the date you verified your email address, and a new email address that you asked for, with the date you asked, until you confirm it or cancel it, or for %s at most';

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, sprintf($sentence, '7 days'))));

    config(['retention.pending_email_days' => 3]);
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, sprintf($sentence, '3 days'))));
});

test('the imprint names the publisher, the responsible person, the contact and the host (#903)', function () {
    $this->get('/imprint')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'DeveloPassion SRL')
            && str_contains($html, '0717.561.755')
            && str_contains($html, 'BE0717561755')
            && str_contains($html, 'Sébastien Dubois')
            && str_contains($html, 'mailto:contact@developassion.be')
            && str_contains($html, 'Hetzner Online GmbH'))
    );
});

test('the content policy tells how to report illegal content, with the point of contact of the DSA (#902)', function () {
    $this->get('/content-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'How to report content')
            && str_contains($html, 'mailto:contact@developassion.be')
            && str_contains($html, 'Digital Services Act')
            && str_contains($html, 'href="/terms-of-service"'))
    );
});

test('a sub-processor of an optional feature says that only the communities that turn it on use it (#904)', function () {
    // The hosted agreement, with a list that names an optional feature
    $this->useLegalFolder([
        'dpa.md' => File::get(hostedLegalFolder().'/dpa.md'),
        'subprocessors.json' => (string) json_encode([
            ['name' => 'Example AI, Inc.', 'country' => 'United States', 'purpose' => 'Summaries of posts', 'safeguard' => 'Standard contractual clauses', 'feature' => 'AI summaries'],
        ]),
    ]);

    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, '<td>Summaries of posts. Only for the communities whose owner turns on AI summaries.</td>')
            && str_contains($html, 'at least 14 days before'))
    );
});

test('the terms of service name DeveloPassion SRL, Belgian law and the public contact address (#1309)', function () {
    $this->get('/terms-of-service')->assertInertia(fn ($page) => $page
        ->where('draft', false)
        ->where('html', fn (string $html) => str_contains($html, 'DeveloPassion SRL')
            && str_contains($html, 'Belgian law applies')
            && str_contains($html, 'goes to the Belgian courts, which have exclusive jurisdiction')
            && str_contains($html, 'mailto:contact@developassion.be')
            && ! str_contains($html, 'knowii.net</a>')
            && ! str_contains($html, '@knowii.net')
            && ! str_contains(strtolower($html), 'arbitration'))
    );
});

test('the terms of service name the address of the application (#1773)', function () {
    $this->get('/terms-of-service')->assertInertia(fn ($page) => $page
        ->where('updated', '2026-12-30')
        ->where('html', fn (string $html) => str_contains($html, 'These terms apply when you use Knowii on app.knowii.net: the website, the platform and the API.')
            && str_contains($html, 'These terms apply to the app.knowii.net instance only.'))
    );
});

test('every legal page shows the same public contact address (#1309)', function (string $url) {
    $this->get($url)->assertInertia(fn ($page) => $page->where('html', fn (string $html) => ! str_contains($html, '@knowii.net')));
})->with('hosted legal pages');

test('every approved legal page is final (#1319)', function (string $url) {
    $this->get($url)->assertInertia(fn ($page) => $page->where('draft', false));
})->with(['/privacy-policy', '/terms-of-service', '/imprint', '/dpa', '/content-policy']);

test('the DPA sends any legal action to the Belgian courts (#1319)', function () {
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'Any legal action about this DPA goes to the Belgian courts, which have exclusive jurisdiction')));
});

test('the security page tells how we protect the platform, with the periods of the configuration and how to report a vulnerability (#207)', function () {
    config(['retention.expired_api_tokens_days' => 30]);

    $this->get('/security')->assertInertia(fn ($page) => $page
        ->where('title', 'Security')
        ->where('draft', false)
        ->where('html', fn (string $html) => str_contains($html, 'Germany')
            && str_contains($html, 'valid for 15 minutes and work once')
            && str_contains($html, 'expire after 90 days by default')
            && str_contains($html, 'Report a vulnerability')
            && str_contains($html, 'mailto:contact@developassion.be'))
    );
});

test('the security page names the address of the application (#1773)', function () {
    $this->get('/security')->assertInertia(fn ($page) => $page
        ->where('updated', '2026-12-19')
        ->where('html', fn (string $html) => str_contains($html, 'It describes the Knowii instance at app.knowii.net, run by DeveloPassion SRL in Belgium.')
            && str_contains($html, 'Browsers must use HTTPS for app.knowii.net (HSTS, also for its subdomains).'))
    );
});

test('the imprint and the privacy policy name a contact person for data protection, not a formal officer (#1355)', function () {
    $this->get('/imprint')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'He is also the contact person for data protection.')));
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'The contact person for data protection is Sébastien Dubois, founder of DeveloPassion SRL.')));
});

test('no legal page names a data protection officer (#1355)', function (string $url) {
    $this->get($url)->assertInertia(fn ($page) => $page->where('html', fn (string $html) => ! str_contains(strtolower($html), 'data protection officer')));
})->with('hosted legal pages');

test('the privacy policy lists the cookies and the browser storage, with the two session cookies of the configuration (#1342)', function () {
    config(['session.cookie' => 'example_session', 'session.lifetime' => 120]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'Knowii uses only the cookies and the browser storage that the service needs, so there is no consent banner.')
            && str_contains($html, '<td><code>example_session</code></td>')
            && str_contains($html, '<td><code>example_session_account</code></td>')
            && str_contains($html, '<td>2 hours after your last activity</td>')
            && str_contains($html, '<td><code>XSRF-TOKEN</code></td>')
            && str_contains($html, '<td><code>remember_web_*</code></td>')
            && str_contains($html, '<td>400 days, or until you sign out</td>')
            && str_contains($html, '<td>Browser storage</td>')
            && ! str_contains($html, 'Knowii uses two cookies'))
    );
});

test('the privacy policy names the text that was not sent, kept in the browser (#1622)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, '<td>The text of a post, a page or a lesson that you wrote and did not send</td>')
            && str_contains($html, '<td>Gives your text back after a closed tab, a reload or a crash. It stays only in your browser and is never sent to the server before you publish it</td>')
            && str_contains($html, '<td>Until you publish or discard it, until you sign out, or 7 days after your last change</td>'))
    );
});

test('the privacy policy says which data is required, that there is no automated decision, and how to get the safeguards (#1347)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'Your name, email address, username and password are required to create an account. Without them, we cannot give you one. Everything else is optional.')
            && str_contains($html, 'We make no automated decisions about you, and we do no profiling.')
            // The address becomes a link
            && str_contains($html, 'Write to <a href="mailto:contact@developassion.be">contact@developassion.be</a> for a copy of these safeguards.'))
    );
});

test('each sub-processor in the United States names one transfer safeguard (#1347)', function () {
    $american = array_filter(LegalPages::subprocessors(), static fn (array $entry): bool => $entry['country'] === 'United States');

    expect($american)->not->toBeEmpty();
    foreach ($american as $entry) {
        expect($entry['safeguard'])->toBe('EU-US Data Privacy Framework');
    }
});

test('the privacy policy and the DPA list the stored data that the review found missing (#1348)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'your choice to show or hide your online status')
            && str_contains($html, 'what you read in chat spaces and conversations, to show what is new')
            && str_contains($html, 'uploaded images and their alternative text')
            && str_contains($html, 'the API tokens you create and the date of their last use, the token of the \'Remember me\' option, your password reset requests until they expire'))
    );
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'read markers') && str_contains($html, 'the alternative text of images')));
});

test('the privacy policy names Turnstile on the sign-up form and describes the audience statistics (#1349)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'The sign-up and newsletter forms use Cloudflare Turnstile to block bots.')
            && str_contains($html, 'Audience statistics: page views, counted by Plausible without cookies and without a stored identifier. Our proxy at Cloudflare and Plausible see your IP address to count the view and do not keep it.')
            && str_contains($html, 'To know how many people visit the pages: our legitimate interest in improving the service (art. 6(1)(f)).'))
    );
});

test('the privacy policy says the minimum age of the terms (#1350)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'Knowii is for people of 16 and older. We do not knowingly keep the data of younger people: write to us and we delete the account.')));
    $this->get('/terms-of-service')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, '16')));
});

test('the instructions of the DPA cover the transfers and the processing that the law requires (#1351)', function () {
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'These instructions also cover the transfers of section 8. The Processor can process the data without an instruction when the law of the European Union or of Belgium requires it. In that case, it tells the Controller before the processing, unless that law forbids it.')));
});

test('the DPA lists only the sub-processors of community data, the privacy policy lists them all (#1352)', function () {
    $community = array_column(LegalPages::subprocessors(LegalPages::SCOPE_COMMUNITY), 'name');

    expect($community)->toBe(['Hetzner Online GmbH', 'Cloudflare, Inc.', 'Resend, Inc.']);

    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, '<td>Hetzner Online GmbH</td>')
            && str_contains($html, '<td>Cloudflare, Inc.</td>')
            && str_contains($html, '<td>Resend, Inc.</td>')
            && ! str_contains($html, 'EmailOctopus')
            && ! str_contains($html, 'Plausible'))
    );
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, '<td>EmailOctopus Ltd</td>') && str_contains($html, '<td>Plausible Insights OÜ</td>')
            && str_contains($html, '<td>Hetzner Online GmbH</td>'))
    );
});

test('the DPA says that every sub-processor has the same obligations, in its own paragraph (#1352)', function () {
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, '<p>The Processor imposes the same data protection obligations on each sub-processor and stays responsible for them.</p>')
            && str_contains($html, 'so no notice period applies.</p>'))
    );
});

test('the privacy policy tells people who are not members how to use their rights (#1354)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, '<h2 id="people-who-are-not-members">9. People who are not members</h2>')
            && str_contains($html, 'Content in a community, such as a post or a captured article, can name people who are not members of Knowii. The owner of the community decides about that content.')
            && str_contains($html, 'we pass your request to the owner and remove the content when the law requires it.')
            && str_contains($html, '<h2 id="changes">10. Changes</h2>'))
    );
});

test('the DPA tells that Knowii records the acceptance date, and how to ask for an export (#1353, approved 2026-11-14)', function () {
    $this->get('/dpa')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, 'The Controller accepts it when it creates a community, or when it becomes the owner of one. Knowii records the date.')
        && str_contains($html, 'The Controller can ask for an export of its data before the deletion: write to <a href="mailto:contact@developassion.be">contact@developassion.be</a>.')
        && ! str_contains($html, 'through the API')
    ));
});

test('the privacy policy tells about the question to become the owner of a community (#1910)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, 'When the owner of a community asks you to become its owner, or when you ask somebody, we keep who asked whom, and until when. We delete it when the owner takes it back. After an answer, or without one, it stays for at most 31 days, to say how it ended.')));
});

test('the privacy policy tells that the communities of an account go with it (#1910)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, 'When you delete your account, we delete your personal data at once, and the communities that you own with everything in them. When the storage of some files is away or refuses at that moment, we try again until these files are gone. Your posts, comments, resources and messages in the communities of other people stay where you wrote them')));
});

test('the DPA speaks only about the countries of its sub-processors (#1470, approved 2026-11-15)', function () {
    $this->get('/dpa')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, 'These transfers use the EU-US Data Privacy Framework or the standard contractual clauses of the European Commission.')
        && ! str_contains($html, 'United Kingdom')
    ));
});

test('the version of a legal page is its updated date (#1353)', function () {
    expect(LegalPages::updated('dpa'))->toMatch('/^\d{4}-\d{2}-\d{2}$/');
});

test('the privacy policy tells about notifications and how long they stay (#1474, #1482)', function () {
    config(['retention.notifications_read_days' => 60, 'retention.notifications_unread_days' => 90]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'and the notifications that tell you when a member replies to you or mentions you, or when something new happens in a thread that you follow, in a space where you chose Everything, or in a course that you started (who wrote, about which post, comment, message or lesson, and when you saw it), the notifications about an event that you answered Yes or Replay only, when it moves or gets another place or meeting address, is cancelled or is back on, starts soon, or has its replay (about which event, and when you saw it)')
            && str_contains($html, 'Notifications: 60 days after you read them, 90 days when you never read them.'))
    );
});

test('the privacy policy tells about the follows, the space levels and the entitlements of a sign-in account (#1505, approved 2026-11-16)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'the threads that you follow or muted and the level that you chose for each space (Everything, Only what is for me, or Muted), which Knowii keeps while you are a member of the community and which you can change at any time, the state of the &quot;Getting started&quot; card of each community that you joined (shown, hidden by you, or done),')
            && str_contains($html, 'and, when you sign in with the sign-in provider of this site, the list of what your account there gives access to, which this site reads when you sign in, when it changes, and once a night, to open or close the spaces of a community.')
            && str_contains($html, 'Follows, mutes, space levels and the state of the &quot;Getting started&quot; card: while you are a member of the community.'))
    );
});

test('the privacy policy says that a public space is read by anyone, with the name and the picture (#1387)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'What you post in a public space of a community can be read by anyone on the internet, with your name and your picture.')
            && ! str_contains($html, 'The space tells you so before you post.')));
});

test('the privacy policy says that a member can delete their content with the account, and write to us afterwards (#1344)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'When you delete your account, you can also delete your posts, comments and messages. Afterwards, write to <a href="mailto:contact@developassion.be">contact@developassion.be</a> to have content removed.'))
    );
});

test('the privacy policy names the identifier of the provider account and the date it was connected (#1385)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'and, when you sign in with the sign-in provider of this site (none on this site), the identifier of that account and the date you connected it,')));
});

test('the privacy policy says what Knowii keeps when a manager removes a member, and when it goes away (#1501, approved 2026-11-15)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'If a manager of a community removes you from it, Knowii keeps a record of that community, your account and the date, so that you cannot join it again by yourself; the record is deleted when you accept a new invitation, when a manager lets you join again, when the community is deleted or when you delete your account.')));
});

test('the privacy policy tells about the words of a name that the search reads (#123)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'the words of your name and of your username, in small letters and without accents, so that a search for your name finds you;')));
});

test('the privacy policy tells about the time zone, the last visit and the visits of spaces (#1476, approved 2026-11-16)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'your time zone, which your browser gives when you sign up or which you set yourself, to show times in your zone; the date of your last visit (a date without an hour, replaced at each visit, that nobody else can see), to show you what is new since then; and your choice to show or hide pop-ups.')
            && str_contains($html, 'and when you saw it), and the date and hour of your last visit of each space, to mark the spaces that have something new for you, and, when you sign in with the sign-in provider of this site')
            && str_contains($html, 'Time zone and pop-up choice: while your account exists. Last visit date: replaced at each visit. Last visit of each space: replaced at each visit, and deleted when you leave the community.'))
    );
});

test('the privacy policy says that a deleted message, post or comment with answers leaves an empty marker (#1565)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'A deleted message, and a deleted post or comment that other people answered, leave an empty marker without their text.')
            && ! str_contains($html, 'This message was deleted'))
    );
});

test('the privacy policy says that the waitlist takes no new address, and how long the old ones stay (#1574)', function () {
    config(['retention.waitlist_months' => 12]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'Waitlist and newsletter: your email address, if you join the newsletter, or if you joined the waitlist before it closed.')
            && str_contains($html, 'To send the newsletter emails, and the waitlist emails to the addresses given before it closed: your consent (art. 6(1)(a)).')
            && str_contains($html, 'Waitlist: it takes no new address. The addresses given before are deleted after the launch invitation, at most 12 months after you joined it.')
            && ! str_contains($html, 'waitlist forms'))
    );
});

test('the privacy policy names the time of a new sign-in that confirms a deletion (#1521)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'the identifier of that account and the date you connected it, and the time of a new sign-in with it when you confirm the deletion of an account that has no password;')));
});

test('the privacy policy names the events and what they hold in the content of a member (#1513, approved 2026-11-17, #1516, #1936)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'chat messages, direct messages, pages, lessons, events (their title, description, date, place, meeting address, replay link and notes, who created them and who published their replay), and uploaded images and their alternative text.'))
    );
});

test('the privacy policy names the replay link and the notes of events, and the videos of their replays (#1516, approved 2026-11-23)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'events (their title, description, date, place, meeting address, replay link and notes, who created them and who published their replay)')
            && str_contains($html, 'Videos in posts, comments, course lessons and events come from YouTube or Vimeo, and so can the replay of an event. Your browser contacts YouTube or Vimeo only when you press Play: from then on, their own privacy policy applies.'))
    );
});

test('the privacy policy names the headline in the fields of the profile (#1688, approved 2026-11-20)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'Profile: what you choose to add (headline, bio, location, phone number, links to your sites and social accounts), and which of these fields other members see. Your phone number is hidden by default.'))
    );
});

test('the privacy policy tells who sees the member list of a community, and what an entry holds (#148, approved 2026-11-20)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'Members of a community see what you post in it, and the profile fields you choose to show. The members of a community see its member list: your name, your username, your picture, your headline, your role and the date you joined.')
            // The sentence of before the member directory is gone: the list is no longer for the managers only
            && ! str_contains($html, 'The owner and the administrators of a community see its member list.'))
    );
});

test('the privacy policy tells that a member can hide from the member lists, and who still sees them (#1466, approved 2026-11-23)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'and your choice to show or hide your online status, and your choice to show or hide yourself in the member lists of your communities,')
            && str_contains($html, 'The members of a community see its member list: your name, your username, your picture, your headline, your role and the date you joined. You can hide yourself from the member lists in your profile. The owner, the administrators and the moderators who manage members still see you there, with your choice, and the owner, the administrators and the moderators of a community are always in its member list.'))
    );
});

test('the privacy policy tells about the member tags, who sees them and how long they stay (#1389, approved 2026-11-22)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'your access groups, and why you have each one (who gave it to you or took it away, whether an invitation, an invite link or your account at a sign-in provider gave it, the dates, the number of days when you got it for a time, and a short note), the tags that the managers of a community put on you, the lessons')
            && str_contains($html, 'The managers of a community can put tags on you, for example &quot;Founder&quot;. A tag is a short name and holds no other text.')
            && str_contains($html, 'The members of a community see the tags that its managers chose to show, on your profile and in the member list there. The owner, the administrators and the moderators who manage members see all your tags in that community. Your data export lists all of them.')
            && str_contains($html, 'Tags: until a manager removes the tag, you leave the community, or you delete your account.'))
    );
});

test('the privacy policy tells that an invitation can carry access groups and tags (#1390, approved 2026-11-22)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'the invitations sent to your email address, with the person who sent them, and the access groups, with the number of days, and the tags that they give when you join,')
            && str_contains($html, 'when a manager of a community invites you, they give us your email address, and they can choose the access groups and the tags that you get when you join.'))
    );
});

test('the privacy policy tells that the move of a community can carry the choice to be hidden from its member list (#1396)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'When a community moves to Knowii from another tool, its owner can ask us to import its people. With your address, the owner can then give us the choice that you made in that tool to be hidden from its member list. The managers of the community see this choice on your invitation. When you then join that community, in any way, you are hidden from the member lists of all your communities on Knowii. You can change this in your profile.'))
    );
});

test('the privacy policy tells that the managers of a community choose the access groups of every new member (#1398)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'You can change this in your profile. The managers of a community can also choose access groups that every new member gets when they join.'))
    );
});

test('the privacy policy tells about the joins through an invite link, who sees them and how long they stay (#1391, approved 2026-11-22)', function () {
    config(['retention.invite_link_uses_days' => 365]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'the invitations sent to your email address, with the person who sent them, and the access groups, with the number of days, and the tags that they give when you join, the invite link through which you joined a community, if you used one, and the date, what you read')
            && str_contains($html, 'Your data export lists all of them. The owner and the administrators of a community see who joined it through each of its invite links.')
            && str_contains($html, 'Joins through an invite link: 365 days after you joined, or until you leave the community, a manager deletes the link, or you delete your account.'))
    );
});

test('the privacy policy tells about the invitations from a file, their record and the legal basis of the invitations (#1390, approved 2026-11-22)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'A manager can also invite many people at once with a file. We read the file one time and do not keep it. The record of that import keeps your address, whether the invitation went out, and why a row was refused.')
            && str_contains($html, 'The record of an import from a file: deleted 37 days after the invitations were sent, or 24 hours after the upload when nobody sent them.')
            && str_contains($html, 'To send the emails that the service needs (sign-in links, address verification, the link that finishes a sign-up, and the email that tells that an address already has an account when someone uses it to sign up or for another account): the contract, or the steps that you ask for before it. For an email that we send to you because another person used your address (to sign up, or as the new address of another account): our legitimate interest in keeping accounts safe and in telling you about it (art. 6(1)(f)). To send the invitations of a community: the legitimate interest of the community that invites you (art. 6(1)(f)); the owner of the community decides who is invited.')
            && ! str_contains($html, 'address verification, invitations): the contract'))
    );
});

test('the privacy policy tells about the community and the time of each invitation email that an account sends, and how long they stay (#1390, approved 2026-11-22)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'and counters by IP address that limit the number of requests (rate limits) and, for each invitation email that you send, the community and the time, kept 2 days at most, to limit the invitation emails of an account and of a community.'))
    );
});

test('the privacy policy tells about the answers to events, who sees them and how long they stay (#1515, approved 2026-11-17)', function () {
    config(['retention.event_answers_days' => 90]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'Your answers to events (yes, replay only or no), until 90 days after the event or until you leave the community.')
            && str_contains($html, 'The host and the team of an event see who answered yes or replay only. They do not see when you open the meeting.')
            && str_contains($html, 'They do not see when you open the meeting. We keep no list of who came to a meeting.')
            && str_contains($html, 'Answers to events: 90 days after the event, or until you leave the community.'))
    );

    // The period is the one that `retention:prune` applies
    config(['retention.event_answers_days' => 30]);
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'until 30 days after the event or until you leave the community.')));
});

test('the privacy policy tells about a plan that was given by hand, on an instance that has plans or stores one (#1910)', function () {
    $shows = fn (bool $is) => $this->get('/privacy-policy')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, 'or until you delete your account. When the team of this site gives a plan or an exemption to a community by hand or ends it, we keep which one, the dates, the reason and which account did it, until the community is deleted. When that account is deleted, the record names nobody.') === $is
        && str_contains($html, 'exemption to a community') === $is));
    $shows(false);
    plansConfigured();
    $shows(true);

    // The data stays when the file is gone, so the text does too
    CommunityPlanGrant::query()->create(['community_id' => Community::factory()->create()->id, 'plan_key' => 'oak', 'reason' => 'A test', 'starts_on' => '2026-12-29']);
    config()->set('plans', null);
    $shows(true);
});

test('the privacy policy tells about the messages that a community is nearly full or full, on an instance that has plans (#1910)', function () {
    $sentences = [
        'When you are the owner or an administrator of a community whose plan has a number of members, the notifications that it is nearly full or full (which message, and when you saw it).',
        'we keep which notification it goes with. The same for an email about the number of members of a community.',
        'To send you an email when a community of which you are the owner or an administrator is nearly full or full: the same interest (art. 6(1)(f)). You can pause these emails, and stop them with the link in each email or in the settings.',
    ];
    $holds = fn (array $texts, bool $is) => $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => array_all($texts, static fn (string $text): bool => str_contains($html, $text) === $is)));
    $holds([...$sentences, 'number of members'], false);
    plansConfigured();
    $holds($sentences, true);

    // The notifications and the records of the emails stay when the file is gone, so the text does too
    MemberAlert::query()->create(['community_id' => Community::factory()->create()->id, 'percent' => 80, 'used' => 8, 'most' => 10]);
    config()->set('plans', null);
    $holds($sentences, true);
});

test('the legal texts tell what the server knows about a live room, on an instance that has them (#1931)', function () {
    $texts = [
        '/privacy-policy' => [
            'date, place, meeting address, whether they have a live room, replay link and notes',
            'Your voice, your camera and your screen go to the people in the room while you send them. We do not keep them, unless the session is recorded and you said yes. While a live session runs, the server knows who is in the room, to let people in and out, and whose hand is up and since when, so that everybody in the room sees who asked first. '.RoomNote::MINUTES.' minutes after you leave, or when the session ends, this is gone. We keep who opened a session, until the event is deleted or you delete your account. When the team removes you from a session, we keep that until the session ends. In small groups, we keep who belongs to which group until the session ends. We keep no list of who came to a meeting.',
            // The storage of the browser that the door of a room uses (#1933)
            '<td>The camera and the microphone that you chose for a live room, and if they were off</td>',
            // The chat of a session (#1935)
            'What you write in the chat of a live session stays on the page of the event, for the members who can open the event, also members who join later, until you or the team of the community delete it, or until the event is deleted.',
            'When you mention a member in the chat of a live session, only a member who can join the session and is not in it can get such an email.',
        ],
        '/content-policy' => ['on a post, a comment, a chat message (also one of a live session), a direct message, a resource, an event or a member profile.'],
        '/dpa' => ['direct messages, courses, live rooms with their chat, invitations', 'read markers, reactions, who is in a live room while it runs and whose hand is up there, and technical data'],
    ];
    foreach ($texts as $address => $sentences) {
        $this->get($address)->assertInertia(fn ($page) => $page->where('html', fn (string $html) => ! str_contains($html, 'live room') && ! str_contains($html, 'live session')));
    }
    roomsConfigured();
    foreach ($texts as $address => $sentences) {
        $this->get($address)->assertInertia(fn ($page) => $page->where('html', fn (string $html) => array_all($sentences, static fn (string $sentence): bool => str_contains($html, $sentence)) && ! str_contains($html, '{{')));
    }
});

test('the legal texts tell about the recordings of live sessions, on an instance that has them (#1939, approved 2026-12-30)', function () {
    config(['retention.recording_parts_days' => 17]);
    $texts = [
        '/privacy-policy' => [
            'unless the session is recorded and you said yes: point 11 says what we keep then. While a live session runs',
            '<strong>We record your voice, your camera and your shared screen only after you said yes.</strong> Without an answer, you are not recorded. If you say no, you take part like everybody else.',
            'The host of an event, or the team of the community, can record a session, so that members who could not come can watch it.',
            'We keep no list of who came to a meeting, but when a session is recorded we keep who said yes to it.',
            'The host and the team of the community can also download it.',
            'We do not keep a no after the session, and we do not tell the team who said no. The recording only keeps that somebody was left out, and the time when it ended because of a no. It never says who, or how many. The team sees before the publication who is in the replay.',
            'How you take your yes back: with &quot;Stop recording me&quot; in the room, at any time.',
            'No voice and no picture is used to recognize a person.',
            'To record a live session: your consent (art. 6(1)(a)), which the community asks for before. You can say no without a disadvantage in the session, and take your yes back at any time.',
            'Recordings of live sessions: the raw files, and the pieces of a film that is not ready yet, 17 days at most after the end of the session, and they are never in a backup.',
            'The time of your yes: until the event is deleted. When you told the host that you did not agree to be in a replay: the place in the film and what you wrote until the answer, and the rest until the event is deleted or you delete your account. When you delete your account, your raw files and these pieces go at once, or when a session that is still recorded ends. When you are in replays that are ready, we ask you before, once for all of them: we take you out, or delete a replay when we cannot, or you stay in them for good.',
            // The end of a replay that a person went out of (#1941)
            'While the raw files of everybody in it are there, we make it again without your voice, your camera and your shared screen. Without them we cannot change it, for example when a person in it deleted their account:',
            'the team of the community has '.FilmsThatGo::DAYS.' days to download it and to cut you out, then we delete the replay.',
            'The team of the community has '.ReplayRequests::DAYS.' days to take that person out, to delete the replay, or to tell you why you are not in it.',
            'or '.FilmsThatGo::DAYS.' days after a person went out of it when we cannot make it again.',
            'We answer within one month. For a recording of a session, you do it yourself in the room or on the replay (section 2, point 11).',
            // The link of the notice opens this point (Recording.tsx)
            '<h3 id="recordings-of-live-sessions">Recordings of live sessions</h3>',
            // The list of removals (#1941), in the list of the periods
            ' The list also has the replays that were deleted while their event stayed, the people who went out of one, and the answers to people who did not agree to be in one, and we do these again too.',
        ],
        '/terms-of-service' => [
            'The community that records a session is responsible for the recording: for its purpose, for who can watch it, and for the requests of the people in it. Knowii asks each person before, and records only the people who say yes. The community does not make a yes a condition to take part in the session.',
            'A yes to an employer is often not free, so a yes in Knowii alone can be too little.',
        ],
        '/dpa' => ['live rooms with their chat, recordings of live sessions, invitations', 'who is in a live room while it runs and whose hand is up there, the voices, the cameras and the shared screens of the people who said yes to a recording, the time of their yes, and technical data'],
    ];
    $media = roomsConfigured();
    $another = 'Do not record the voice, the picture or the screen of other people in a live room with another tool, unless each of them agreed before.';
    foreach ($texts as $address => $sentences) {
        // The rooms alone say nothing about it, beside the rule about another tool
        $this->get($address)->assertInertia(fn ($page) => $page->where('html', fn (string $html) => array_all($sentences, static fn (string $sentence): bool => ! str_contains($html, $sentence)))
            ->where('html', fn (string $html) => str_contains($html, $another) === ($address === '/terms-of-service')));
    }
    recorderConfigured($media);
    foreach ($texts as $address => $sentences) {
        $page = $this->get($address)->inertiaProps('html');
        expect($page)->not->toContain('{{');
        foreach ($sentences as $sentence) {
            expect(str_contains($page, $sentence) || str_contains($page, html_entity_decode($sentence)))->toBeTrue($sentence);
        }
    }
});

test('the legal texts name the sign-in provider of the instance, and no product name (#1643)', function () {
    config(['services.oidc.issuer' => 'https://accounts.example.com', 'services.oidc.client_id' => 'client', 'services.oidc.client_secret' => 'secret', 'services.oidc.label' => 'Example account']);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'DeveloPassion SRL is the controller of the data of your account on this site.')
            && str_contains($html, 'when you sign in with the sign-in provider of this site (Example account), the identifier of that account')
            && ! str_contains($html, 'Knowii'.' account')));
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'For the accounts on this site themselves, DeveloPassion SRL is the controller')
            && ! str_contains($html, 'Knowii'.' account')));
});

test('the privacy policy describes the data that comes from other people (#1345)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'Data that we get from other people: when a manager of a community invites you, they give us your email address, and they can choose the access groups and the tags that you get when you join. When a member mentions you, that mention is content of the community.')));
});

test('the hosted instance has a text for every legal page, and its list of sub-processors (#1653)', function () {
    expect(LegalPages::available())->toBe(array_keys(LegalPages::PAGES))
        ->and(File::isFile(hostedLegalFolder().'/'.LegalPages::SUBPROCESSORS_FILE))->toBeTrue()
        ->and(LegalPages::subprocessors())->toHaveCount(5);
});

test('the privacy policy tells about the sign-up that waits for its link, and the mails of an address that has an account (ADR 0065, 2026-11-24, to approve)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'A sign-up that you did not finish (the name and the email address that you typed, encrypted): its link works 60 minutes, and we delete it at most an hour after.')
            && str_contains($html, 'When you ask for a sign-in link, a password reset, the check of an address or the link of a sign-up, when someone uses your address to sign up or for another account, or when you choose to try your address again, we ask our mail provider to take your address off that list, a few times a day at most.'))
    );
});

test('the privacy policy and its template say what is kept when a team removes content or a member without a report (#1394)', function () {
    $sentence = 'When the team of a community removes your content without a report, or removes you because of what you wrote or because of your profile, we keep the decision with the same kind of copy, for the same period.';

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, $sentence))
    );
    expect((string) file_get_contents(resource_path('legal-templates/policy.md')))->toContain($sentence);
});

test('the privacy policy says that a conversation of direct messages with nobody left in it is deleted with its messages (ADR 0028, 2026-12-18)', function () {
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'A conversation of direct messages that has nobody left in it is deleted with its messages.'))
    );
});

test('the privacy policy and its template say that a person who leaves a community or is removed from it leaves its group conversations (ADR 0028, 2026-12-19)', function () {
    $sentence = 'When you leave a community or a manager removes you from it, you leave its group conversations: the other participants see that you left, and you do not get them back if you join again.';

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, $sentence))
    );
    expect((string) file_get_contents(resource_path('legal-templates/policy.md')))->toContain($sentence);
});

test('the privacy policy and its template tell about the choices of the notification emails (#1393, ADR 0084)', function () {
    $sentences = [
        'its state (sent, not confirmed, held, skipped or failed)',
        'We also keep your choices about the notification emails: when they come, your quiet hours, the end of a pause, the groups of emails that you stopped and the communities whose emails you stopped. When you stop a group with the link in an email, we keep the date and the choice that you had before.',
        'to keep your choices about the notification emails, to limit how many of them you get, and to trace a report of our mail provider',
        'Your choices about the notification emails: while your account exists. The end of a pause: until the pause is over. The stop of the emails of a community: until you turn them on again, you leave the community, or the community or your account is deleted.',
    ];

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => Str::containsAll($html, $sentences))
    );
    expect(Str::containsAll((string) file_get_contents(resource_path('legal-templates/policy.md')), $sentences))->toBeTrue();
});

test('the legal texts and their templates tell about the emails about replies, mentions and direct messages (#1393, ADR 0084)', function () {
    $sentences = [
        'For an email about replies, mentions and direct messages, we also keep which of your notifications and conversations it held. While a notification or a direct message waits for an email, we keep the moment when we look at it again.',
        'To send you an email about a reply, a mention or a direct message that you did not see: our legitimate interest, and yours, that you learn when a person writes to you (art. 6(1)(f)). You choose when these emails come. You can pause them, and stop them with the link in each email or in the settings.',
        'When you reply to a member, comment on their post, their event, their lesson or their page, or mention them, that member can get an email with your text, your name, the names of the community and of the space, and the title of the page. It also shows the start of the text that you answer. When you send a direct message, each other participant who did not read it can get an email with your text, your name and the name of the community. Our mail provider and the provider of the mailbox of that member receive these emails. An email that left cannot be called back: when you change or delete your text later, the email stays as it was.',
        'the record of each email, with the notifications and the conversations that it held,',
        'The moment of the next notification email: until no notification and no direct message waits for an email.',
    ];
    $agreement = 'the emails of the service, which can hold the text of a reply, of a mention or of a direct message';
    $purpose = 'the emails about replies, mentions and direct messages with the text of the reply, of the mention or of the message';

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => Str::containsAll($html, [...$sentences, $purpose])));
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => Str::containsAll($html, [$agreement, $purpose])));
    expect(Str::containsAll((string) file_get_contents(resource_path('legal-templates/policy.md')), $sentences))->toBeTrue()
        ->and((string) file_get_contents(resource_path('legal-templates/dpa.md')))->toContain($agreement)
        ->and((string) file_get_contents(resource_path('legal-templates/subprocessors.example.json')))->toContain($purpose);
});

test('the legal texts tell about the reports of content, with the period of the configuration (#1394, ADR 0081)', function () {
    config(['retention.reports_days' => 190]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'The reports that you send (the item, the reason, your text and the date)')
            && str_contains($html, 'we keep the report, with a copy of the reported content as it was then (its text, not its images)')
            && str_contains($html, 'a legal obligation (GDPR art. 6(1)(c)), the duties of articles 16 and 17 of the Digital Services Act')
            && str_contains($html, 'A report of illegal content also goes to DeveloPassion SRL, without your name.')
            && str_contains($html, 'Reports and decisions: while a report waits for a decision, and 365 days at most; then 190 days after the decision')
            && str_contains($html, 'It never says who reported.')
            && str_contains($html, 'Your data export holds the reports that you sent (also a report that you withdrew while we keep its case for a contest or a request of an authority)')
            && str_contains($html, 'A report whose case is still open is left out. So is a report on an item that few members could read: when the members other than you who could read it, at the time of the report or today, are not more than the people who reported it, as in a direct message between two people. A report on an item whose conversation or space is gone is left out too.')
            && str_contains($html, 'For a direct message, they see the reported message and up to five earlier messages of its author and of the people who reported it. A message of another participant in between shows without its text or the name of its author. They see nothing else of the conversation.'))
    );
    $this->get('/content-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2026-12-31')
        ->where('html', fn (string $html) => str_contains($html, 'A person always decides. We do not use automated tools to remove content.')
            && str_contains($html, 'on a post, a comment, a chat message, a direct message, a resource, an event or a member profile.')
            && str_contains($html, 'DeveloPassion SRL also receives such a report, without your name.')
            && str_contains($html, 'When you report one, the team sees that message and up to five earlier messages that its author, you or another person who reported it wrote in the conversation. A message of another participant in between shows without its text or name. The team sees nothing else.')
            && str_contains($html, 'Anyone can also report content by email, members and people who are not members alike: for the content of the owner of a community, when you are not a member, or if you prefer email, write to <a href="mailto:contact@developassion.be">'))
    );
    $this->get('/terms-of-service')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'You can contest a decision within six months by writing to'))
    );
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'The Processor keeps the reports of content and the moderation decisions of the community, and a copy of the reported content, as the controller'))
    );
});

test('each section of a legal page has an id from its words, so that "Report content" opens its section (#1394)', function () {
    $this->useLegalFolder(['content-policy.md' => "# Content policy\n\n## 4. How to report content\n\nA\n\n## 5. Fees & \"costs\"\n\nB\n\n## Fees costs\n\nC\n"]);

    $html = (string) (LegalPages::render('content-policy')['html'] ?? '');

    expect($html)->toContain('<h2 id="how-to-report-content">4. How to report content</h2>')
        ->toContain('<h2 id="fees-costs">')
        // A second heading with the same words gets no id: an id is unique in a page
        ->and(substr_count($html, 'id="fees-costs"'))->toBe(1)
        ->and(substr_count($html, '<h2'))->toBe(3);
});

test('the legal texts and their templates tell about the emails about a decision on a report (#1480, ADR 0081)', function (string $file, array $sentences) {
    $files = [resource_path('legal-templates/'.$file), base_path('deploy/knowii.net/legal/'.$file)];
    foreach ($files as $path) {
        $text = (string) file_get_contents($path);
        foreach ($sentences as $sentence) {
            expect($text)->toContain($sentence);
        }
    }
})->with([
    'the content policy' => ['content-policy.md', [
        'you get a statement in your account, and normally also by email: what was removed, which rule applies',
        'Normally we also tell you the decision by email.',
    ]],
    'the privacy policy' => ['policy.md', [
        'For an email about a decision on a report or about the storage of a community, we keep which notification it goes with.',
        'The emails about a decision on a report stop with them.',
        'the author can get an email with the decision: the title or the first words of the removed content, the name of the community, the rule, the note of the team and how to contest.',
        'each member who sent one can get an email with the kind of content, the name of the community, the result and how to contest. This email does not name the author.',
    ]],
    'the privacy policy, about a new report' => ['policy.md', [
        'When you can decide on the reports of a community, the notifications about new reports there (about which report, and when you saw it).',
        'For an email about new reports or about the end of an access, we keep which of your notifications it held.',
        'the legitimate interest of the community and its members that a report gets a decision soon (art. 6(1)(f)). You can pause these emails, and stop the emails of a community, in the settings.',
        'an email with the reason and the time of the report, the kind of content, and the names of the space and of the community. This email does not name the person who reported or the author.',
    ]],
    'the data processing agreement' => ['dpa.md', ['the text of a reply, of a mention or of a direct message, a decision on a report, or the reason of a new report and the name of its space.']],
]);

test('the lists of sub-processors name the emails about a decision on a report (#1480)', function (string $path) {
    expect((string) file_get_contents(base_path($path)))->toContain('the emails about a decision on a report with the title or the first words of the content, the rule and the note of the team')
        ->toContain('the emails about new reports with the reason and the names of the space and of the community');
})->with(['resources/legal-templates/subprocessors.example.json', 'deploy/knowii.net/legal/subprocessors.json']);

test('the privacy policy and the data processing agreement tell about the programs that a person started, who reads it and how long it stays (#1864)', function () {
    $collects = 'the programs that you started, the step that you opened last in each, the steps that you marked as done, with the dates, and the day you completed a program, which only you can read (when you enter a cohort, its hosts see which steps you did: section 4), the cohorts that you lead or entered, with the date of your yes, and a place that a host keeps for you,';
    $keeps = 'The programs that you started, and the lessons, pages and steps that you marked as done: while you are a member of the community, or until you take them back.';
    $processes = 'the programs that they started, the cohorts that they lead or entered, with the date of their yes, and the places that a host keeps for them, the lessons, pages and steps that they marked as done,';

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, $collects) && str_contains($html, $keeps)));
    $this->get('/dpa')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, $processes)));
    foreach (['policy.md' => [$collects, $keeps], 'dpa.md' => [$processes]] as $file => $sentences) {
        // The templates hold the same words, in the blocks of the feature (#1908)
        expect(LegalPages::fillPlaceholders((string) file_get_contents(resource_path('legal-templates/'.$file))))->toContain(...$sentences);
    }
});

test('the agreement says when the files of a deleted community go (#1943)', function (string $folder) {
    expect((string) file_get_contents(base_path($folder.'/dpa.md')))->toContain('When the Controller deletes its community, the Processor deletes its data at once, including the uploaded files. When the storage of some files is away or refuses at that moment, the Processor tries again until these files are gone.');
    expect((string) file_get_contents(base_path($folder.'/policy.md')))->toContain('When you delete your account, we delete your personal data at once, and the communities that you own with everything in them. When the storage of some files is away or refuses at that moment, we try again until these files are gone.');
})->with(['resources/legal-templates', 'deploy/knowii.net/legal']);

test('the texts tell about the films that the server stores once there is one, and about the place in a replay always (#1937)', function (string $folder) {
    Storage::fake('replays');
    $read = fn (string $file): string => LegalPages::fillPlaceholders((string) file_get_contents(base_path($folder.'/'.$file.'.md')));
    $film = 'from then on, their own privacy policy applies. A replay can also come from our own storage. Our server then sends the film, only to the people who can open the event, and your browser contacts no other video site.';
    $processes = 'the content that members post, the replays of events and their films, the images they upload';
    $place = '| The place where you stopped in a replay';

    expect($read('policy'))->toContain($place)->not->toContain('our own storage')->not->toContain('{{')
        ->and($read('dpa'))->toContain('the content that members post, the images they upload');

    StorageFiles::film(StorageFiles::event(Community::factory()->create()));

    expect($read('policy'))->toContain($film, $place)
        ->and($read('policy'))->toMatch('/\| The place where you stopped in a replay +\| Browser storage +\| Lets you go on from there\. It never leaves your browser +\| Until you reach the end, until you sign out, or 90 days after you watched +\|/')
        ->and($read('dpa'))->toContain($processes);
})->with(['resources/legal-templates', 'deploy/knowii.net/legal']);

test('an instance without programs has no word about them in its texts, until it stores the start of a person (#1908)', function (string $folder) {
    config()->set('features.off', ['programs']);
    $read = fn (): string => implode('', array_map(static fn (string $file): string => LegalPages::fillPlaceholders((string) file_get_contents(base_path($folder.'/'.$file.'.md'))), LegalPages::PAGES));

    $without = $read();
    expect($without)->not->toMatch('/program/i')->not->toContain('{{')
        ->toContain('the lessons of a course that you marked as done, your answers and scores in the quizzes')
        ->toContain('The lessons that you marked as done: while you are a member of the community, or until you take them back.')
        ->toContain('their answers and scores in the quizzes of lessons, the lessons that they marked as done, the content that members post');

    // The data stays when a feature goes off, and the texts tell what the instance holds
    $c = communityWithMembers();
    $program = Program::factory()->published()->create(['community_id' => $c['community']->id]);
    app(FollowsPrograms::class)->start($c['member'], $program);
    Cohort::factory()->of($program)->hostedBy($c['member'])->create();
    $held = $read();
    config()->set('features.off', []);

    expect($held)->toContain('the programs that you started,')->toBe($read());
})->with(['resources/legal-templates', 'deploy/knowii.net/legal']);

test('the privacy policy and its template say what a cohort lets its hosts read, as the notice of the entry does (#2063)', function (string $folder) {
    $policy = LegalPages::fillPlaceholders((string) file_get_contents(base_path($folder.'/policy.md')));
    expect($policy)->toContain('its hosts see which steps of this program you did, until you leave it or until '.Constants::COHORT_DAYS_AFTER_THE_END.' days after its last day. You say yes to this before you enter.')
        ->toContain('a place that a host keeps for you: until '.Constants::COHORT_DAYS_AFTER_THE_END.' days after its last day.')
        ->toContain('see your name, your username and your picture, and that you are in it, also after its last day.')
        ->toContain('that a host took you out, with the date of your yes, because you then enter again only with a new place.')
        ->toContain('To let the hosts of a cohort see which steps you did: your consent (art. 6(1)(a)). You take it back when you leave the cohort, and your program goes on.')
        ->and(json_encode(CohortNotice::lines(CohortNotice::VERSION)))->toContain('which steps of this program you did')->toContain(Constants::COHORT_DAYS_AFTER_THE_END.' days after its last day');
})->with(['resources/legal-templates', 'deploy/knowii.net/legal']);

test('the privacy policy tells why you have an access group, who sees it and how long it is kept (#1452)', function () {
    config(['retention.ended_grants_days' => 365]);

    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page
        ->where('updated', '2027-01-02')
        ->where('html', fn (string $html) => str_contains($html, 'see why you have each group, with the dates, the note and who gave it.')
            && str_contains($html, 'Why you have an access group: while the reason holds, then 365 days after it ends, or until you leave the community or a manager removes you from it, a manager deletes the group, the community is deleted, or you delete your account. When you got the group for a number of days, a leave or a removal ends the reason and we keep it for the same 365 days, because each person gets such a time once for a group.')
            && str_contains($html, 'You see it too, on the page')
            && str_contains($html, 'To send you an email some days before your access to a group of a community ends:')));
});

test('the privacy policy and its template tell that a message about the storage keeps how much it took (#1909)', function () {
    foreach (['deploy/knowii.net/legal/policy.md', 'resources/legal-templates/policy.md'] as $file) {
        expect(file_get_contents(base_path($file)))->toContain('When you are the owner or an administrator of a community, the notifications that its storage is nearly full or full (which message, and when you saw it). When they are about your personal communities, we keep how much the files took, until you add a file after they took less again, or until you delete your account.');
    }
});

test('the privacy policy of each instance tells about the list that keeps a deletion after a restore (#1941)', function () {
    config()->set('retention.backups', ['daily' => 7, 'weekly' => 4, 'monthly' => 12]);
    $this->get('/privacy-policy')->assertInertia(fn ($page) => $page->where('html', fn (string $html) => str_contains($html, 'So we keep a list of the accounts that were deleted, with the communities that went with them, and we delete them again. A line of the list has identifiers, the choices that were made and the time. It has no name and no email address. It stays 12 months.')));
});
