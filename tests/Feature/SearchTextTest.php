<?php

use App\Support\Search\SearchText;
use Illuminate\Support\Facades\DB;

/*
 * The words of a text and of a question (#123, ADR 0099): the cases of documentation/design/search/design.md, section 4, each one
 * asked to PostgreSQL. A case is a question, the HTML of a text, and whether the question finds the text.
 */

/**
 * Whether a question finds a text. A question without a word finds nothing
 *
 * @param  'wide'|'exact'|'title'  $list
 */
function searchFinds(string $question, string $html, string $title = '', string $list = 'wide'): bool
{
    $asked = SearchText::question($question);

    return $asked !== null && searchMatches(SearchText::vector($title, $html), $asked['wide'])
        && searchMatches(SearchText::vector($title, $html), $asked[$list]);
}

function searchMatches(string $vector, string $query): bool
{
    return DB::scalar('select ?::tsvector @@ ?::tsquery', [$vector, $query]) === true;
}

/**
 * Whether what a person types in a list of names finds a person
 */
function searchFindsPerson(string $question, string $username, string $name): bool
{
    $asked = SearchText::nameQuestion($question);

    return $asked !== null && searchMatches(SearchText::nameVector($username, $name), $asked);
}

/**
 * Every case at once: a failure names each case that is wrong
 *
 * @param  list<array{string, string, bool}>  $cases  The question, the HTML, and whether it is found
 */
function expectSearchCases(array $cases): void
{
    $wrong = [];
    foreach ($cases as [$question, $html, $isFound]) {
        if (searchFinds($question, $html) !== $isFound) {
            $wrong[] = $question.($isFound ? ' must find ' : ' must not find ').mb_substr($html, 0, 80);
        }
    }

    expect($wrong)->toBe([]);
}

test('the capitals and the accents do not count (#123)', function () {
    expectSearchCases([
        ['idee', '<p>Une idée géniale</p>', true],
        ['IDÉE', '<p>Une idee</p>', true],
        ['idée', '<p>Idées</p>', true],
        ['elodie muller', '<p>Élodie Müller</p>', true],
        ['mueller', '<p>Élodie Müller</p>', false],
        ['soren', '<p>Søren</p>', true],
        ['strasse lodz', '<p>Straße nach Łódź</p>', true],
        // The same letters, with the accent as a sign of its own
        ["ide\u{301}e", '<p>une idée</p>', true],
        ['المعرفة', '<p>إدارة المَعْرِفة</p>', true],
        ['знан', '<p>Управление знаниями</p>', true],
        ['관리', '<p>지식 관리</p>', true],
    ]);
});

test('a word finds the words that start with it, and a plural finds the word without its "s" (#123)', function () {
    expectSearchCases([
        ['rev', '<p>review</p>', true],
        ['rev', '<p>revue</p>', true],
        ['rev', '<p>preview</p>', false],
        ['review', '<p>reviews</p>', true],
        ['review', '<p>reviewed</p>', true],
        ['review', '<p>revise</p>', false],
        ['communaut', '<p>les communautés</p>', true],
        ['board', '<p>my keyboard</p>', false],
        ['notes', '<p>one note here</p>', true],
        ['note', '<p>two notes here</p>', true],
        ['class', '<p>first class</p>', true],
        ['class', '<p>clas</p>', false],
        // A word of three letters keeps its "s", and one letter is this letter
        ['bus', '<p>but not</p>', false],
        ['a b c', '<p>c, b and a</p>', true],
        ['a b c', '<p>another big cat</p>', false],
    ]);
});

test('every word must be in the text, and quotes ask for the exact words side by side (#123)', function () {
    expectSearchCases([
        ['review weekly', '<p>the weekly review</p>', true],
        ['review weekly', '<p>the review</p>', false],
        ['"weekly review"', '<p>the weekly review of May</p>', true],
        ['"review weekly"', '<p>the weekly review of May</p>', false],
        ['"weekly review"', '<p>the weekly big review</p>', false],
        ['"weekly review"', '<p>the weekly reviews</p>', false],
        ['“weekly review”', '<p>the weekly review</p>', true],
        ['„weekly review“', '<p>the weekly review</p>', true],
        ['«weekly review»', '<p>the weekly big review</p>', false],
        // One quote only
        ['"weekly review', '<p>the weekly review</p>', true],
        ['"weekly review', '<p>the weekly big review</p>', false],
        // Words beside a phrase
        ['"weekly review" may', '<p>May: the weekly review</p>', true],
        ['"weekly review" june', '<p>May: the weekly review</p>', false],
        // In quotes, a short word beside an apostrophe counts
        ['"c\'est la vie"', "<p>Oui, c'est la vie</p>", true],
        ['"c\'est la vie"', '<p>est la vie</p>', false],
    ]);
});

test('a word with a hyphen or an apostrophe is its parts, and also one word (#123)', function () {
    expectSearchCases([
        ['email', '<p>an e-mail to you</p>', true],
        ['e-mail', '<p>an email to you</p>', true],
        ['e-mail', '<p>an e-mail to you</p>', true],
        ['mail', '<p>an e-mail to you</p>', true],
        ['e-mail', '<p>the mail e</p>', false],
        ["e\u{2011}mail", '<p>an email</p>', true],
        ['"email to"', '<p>an e-mail to you</p>', true],
        ['"an email"', '<p>an e-mail to you</p>', true],
        ['"an e-mail to"', '<p>an e-mail to you</p>', true],
        ['"an e-mail to"', '<p>my email</p>', false],
        ['obrien', "<p>Mr O'Brien</p>", true],
        ["O'Brien", '<p>Mr obrien</p>', true],
        ['O’Brien', "<p>Mr O'Brien</p>", true],
        ['O´Brien', '<p>Mr O’Brien</p>', true],
        ['obrien', '<p>Mr O´Brien</p>', true],
        ["aujourd'hui", '<p>aujourd’hui</p>', true],
        ['aujourdhui', '<p>aujourd’hui</p>', true],
        ['obrien', '<p>Mr O`Brien</p>', true],
        // The one word stands for its own parts only, never for the words beside it
        ['e-mail.template', '<p>my e-mail</p>', false],
        ['e-mail.template', '<p>my email</p>', false],
        ['my.e-mail', '<p>an e-mail</p>', false],
        ['e-mail.template', '<p>the e-mail template</p>', true],
        ['e-mail:my-template', '<p>an e-mail</p>', false],
        // A dash between two words ties nothing
        ['weekend', '<p>a week - end of story</p>', false],
        // Up to five parts are one word too
        ['abcde', '<p>a-b-c-d-e</p>', true],
        ['abcdef', '<p>a-b-c-d-e-f</p>', false],
        ['a-b-c-d-e-f', '<p>a-b-c-d-e-f</p>', true],
    ]);
});

test('a question leaves out the short word beside an apostrophe (#123)', function () {
    expectSearchCases([
        ["l'idée", '<p>une idée</p>', true],
        ['l’idée', '<p>une idée</p>', true],
        ['idée', '<p>C\'est l&#039;idée</p>', true],
        ["qu'il", '<p>il est là</p>', true],
        ["c'est l'e-mail", '<p>est un email</p>', true],
        ["we're", '<p>we were here</p>', true],
        ["we're", '<p>we&#039;re here</p>', true],
        ["we're", '<p>Please review</p>', false],
        ["it's", '<p>it works</p>', true],
        ["don't know", "<p>I don't know</p>", true],
        // Only the short word is there
        ["l'", '<p>l</p>', true],
    ]);
});

test('Chinese, Japanese and Thai have no space between two words, and the scripts of India keep their words (#123)', function () {
    expectSearchCases([
        ['知識管理', '<p>知識管理を始める</p>', true],
        ['知識', '<p>個人の知識管理について</p>', true],
        ['知識管理', '<p>管理の知識</p>', false],
        // One sign: inside a text, and at its end
        ['知', '<p>個人の知識管理</p>', true],
        ['識', '<p>個人の知識</p>', true],
        ['知', '<p>個人の知</p>', true],
        ['"知識 test"', '<p>個人の知識 test</p>', true],
        ['"知識"', '<p>知識管理</p>', true],
        ['ノート', '<p>個人のノート</p>', true],
        ['ความรู้', '<p>การจัดการความรู้</p>', true],
        ['वेबसाइट', '<p>वेबसाइट</p>', true],
        ['इट', '<p>वेब साइट</p>', false],
    ]);
});

test('an emoji is a word, and its skin tone does not count (#123)', function () {
    expectSearchCases([
        ['🌱', '<p>A seed 🌱</p>', true],
        ['🌱', '<p>A seed</p>', false],
        ['👍', '<p>Done 👍🏽</p>', true],
        ['👍🏿', '<p>Done 👍</p>', true],
        ['🇧🇪', '<p>From 🇧🇪</p>', true],
        ['🇫🇷', '<p>From 🇧🇪</p>', false],
        ['done', '<p>done🚀</p>', true],
    ]);
});

test('a name of code is its parts side by side (#123)', function () {
    expectSearchCases([
        ['SpacePolicy::view', '<pre><code>SpacePolicy::view($user)</code></pre>', true],
        ['SpacePolicy::view', '<p>SpacePolicy.viewLocked</p>', true],
        ['SpacePolicy::view', '<p>a view of the SpacePolicy</p>', false],
        ['count_notes', '<p>count_notes()</p>', true],
        ['1.2.3', '<p>version 1.2.3</p>', true],
        ['1.2.3', '<p>v1.2.3</p>', false],
        ['v1.2.3', '<p>v1.2.3</p>', true],
        ['c++', '<p>I write C++ and C#</p>', true],
        ['c++', '<p>vitamin C</p>', false],
        ['C#', '<p>I write C++ and C#</p>', true],
        // Not cut at the capitals
        ['username', '<p>getUserName</p>', false],
    ]);
});

test('the text is the one that the reader sees (#123)', function () {
    expectSearchCases([
        ['kumquat', '<p>See <a href="https://secret.example/kumquat">this</a></p>', false],
        ['this', '<p>See <a href="https://secret.example/kumquat">this</a></p>', true],
        ['kumquat', '<p><img src="/x" alt="kumquat"></p>', false],
        // A `>` in an attribute does not end the mark
        ['kumquat', '<p><img src="/x" alt="a > kumquat"></p>', false],
        ['kumquat', "<p><a title='a > kumquat' href=\"/x\">this</a></p>", false],
        ['kumquat', '<p>one<!-- kumquat -->two</p>', false],
        // The signs of a text are not marks
        ['kumquat', '<p>if (a &lt; b) then kumquat &gt; c</p>', true],
        ['&lt;', '<p>if (a &lt; b)</p>', false],
        // The code is in it
        ['kumquat', '<pre><code class="language-php">kumquat()</code></pre>', true],
        // A line, a cell, a term and a picture end a word, and a bold part does not
        ['second', '<p>first</p><p>second</p>', true],
        ['second', '<p>first<br>second</p>', true],
        ['second', '<p>first<img src="x">second</p>', true],
        ['b1', '<table><tr><td>a1</td><td>b1</td></tr></table>', true],
        ['meaning', '<dl><dt>term</dt><dd>meaning</dd></dl>', true],
        ['weekly', '<p>week<b>ly</b></p>', true],
        ['hyphen', '<p>hy&shy;phen</p>', true],
        ['two', '<p>one&nbsp;two</p>', true],
    ]);
});

test('no sign of a question is a command (#123)', function (string $question, ?string $wide) {
    $asked = SearchText::question($question);
    expect($asked['wide'] ?? null)->toBe($wide);

    // PostgreSQL reads each of the three
    foreach ($asked === null ? [] : [$asked['wide'], $asked['exact'], $asked['title']] as $query) {
        expect(searchMatches("'x'", $query))->toBeFalse();
    }
})->with([
    'nothing' => ['', null],
    'spaces' => ['   ', null],
    'an empty phrase' => ['""', null],
    'points' => ['...', null],
    'a direction mark' => ["\u{202E}\u{200B}", null],
    'bytes that are no text' => ["\x80\x80", null],
    'an end of a statement' => ["' OR 1=1; --", "('or':*)&('1'<1>'1')"],
    'the signs of a tsquery' => ['foo & !bar:*', "('foo':*)&('bar':*)"],
    'a backslash' => ['\\\' | ( <-> :*', null],
    'the sign of the title' => ['^note', "('note':*)"],
    'an open parenthesis' => ['((', null],
    'a null byte' => ["no\0te", "('no'<1>'te':*)"],
]);

test('a question keeps its first 100 characters and 10 words of them, and says so (#123)', function () {
    $words = array_map(static fn (int $number): string => "w{$number}", range(1, 12));
    $asked = SearchText::question(implode(' ', $words));
    expect($asked['isCut'])->toBeTrue()
        ->and(substr_count($asked['wide'], "'w"))->toBe(10)
        ->and($asked['wide'])->toContain("'w10'")->not->toContain("'w11'");

    expect(SearchText::question(implode(' ', array_slice($words, 0, 10)))['isCut'])->toBeFalse();

    // A phrase, and one word of many parts, are cut too
    foreach (['"'.implode(' ', $words).'"', implode('.', $words)] as $question) {
        $asked = SearchText::question($question);
        expect($asked['isCut'])->toBeTrue()->and($asked['wide'])->toContain("'w10'")->not->toContain("'w11'")
            ->and(searchFinds($question, '<p>'.implode(' ', $words).'</p>'))->toBeTrue();
    }

    // The tenth word of the question is the first part of "ab-cd"
    expect(SearchText::question(implode(' ', array_slice($words, 0, 9)).' ab-cd')['wide'])->toContain("'ab'")->not->toContain('cd');

    expect(SearchText::question(str_repeat('é', 100))['isCut'])->toBeFalse()
        ->and(SearchText::question(str_repeat('é', 10_000))['isCut'])->toBeTrue()
        ->and(searchFinds(str_repeat('é', 10_000), '<p>'.str_repeat('e', 120).'</p>'))->toBeTrue()
        ->and(searchFinds(str_repeat('a b ', 2_500), '<p>a b</p>'))->toBeTrue();
});

test('the lists of the exact words and of the title (#123)', function () {
    expect(searchFinds('cat', '<p>a category</p>', list: 'exact'))->toBeFalse()
        ->and(searchFinds('cat', '<p>a cat</p>', list: 'exact'))->toBeTrue()
        ->and(searchFinds('news', '<p>a new day</p>', list: 'exact'))->toBeFalse()
        ->and(searchFinds('e-mail', '<p>an email</p>', list: 'exact'))->toBeTrue()
        ->and(searchFinds('weekly review', '<p>x</p>', 'My reviews of the weekly', 'title'))->toBeTrue()
        ->and(searchFinds('weekly review', '<p>review</p>', 'My weekly', 'title'))->toBeFalse()
        ->and(searchFinds('weekly review', '<p>review</p>', 'My weekly'))->toBeTrue()
        ->and(searchFinds('obrien', '<p>x</p>', "About O'Brien", 'title'))->toBeTrue()
        // A phrase is a phrase in the title too, and it never goes from the title to the text
        ->and(searchFinds('"weekly review"', '<p>x</p>', 'Review: my weekly notes', 'title'))->toBeFalse()
        ->and(searchFinds('"weekly review"', '<p>x</p>', 'My weekly review', 'title'))->toBeTrue()
        ->and(searchFinds('"weekly review"', '<p>review</p>', 'My weekly'))->toBeFalse();
});

test('a very long text keeps its words after the last place of the database (#123)', function () {
    $html = '<p>'.str_repeat('mot ', 20_000).'fin.</p><p>'.str_repeat('x', 60_000).'</p>';
    expect(searchFinds('fin', $html))->toBeTrue()
        ->and(searchFinds('mot', $html))->toBeTrue()
        ->and(searchFinds(str_repeat('x', 70), $html))->toBeTrue();
});

test('a name: every word that a person types starts a word of the name or of the username (#123)', function () {
    $wrong = [];
    foreach ([
        // The question, the username, the name, found
        ['soren', 'so-3', 'Søren Øster', true],
        ['SØR', 'soren-3', 'Mia', true],
        ['oster sor', 'x', 'Søren Øster', true],
        ['s', 'james', 'James Smith', true],
        ['smith jam', 'x-1', 'James Smith', true],
        ['mith', 'james', 'James Smith', false],
        ['james berg', 'james', 'James Smith', false],
        // An "s" at the end stays
        ['notes', 'x', 'Ada Note', false],
        ['thomas', 'tom', 'Thomas Berg', true],
        // Quotes mean nothing
        ['"smith james"', 'x', 'James Smith', true],
        ['@james', 'james', 'J', true],
        ["O'Brien", 'mia', "Mia O'Brien", true],
        ['obrien', 'mia', "Mia O'Brien", true],
        ['brien', 'mia', 'Mia O’Brien', true],
        ["o'bri", 'mia', 'Mia Obrien', true],
        ["D'Angelo", 'x', "Rosa D'Angelo", true],
        ['dangelo', 'x', "Rosa D'Angelo", true],
        ['angelo', 'x', "Rosa D'Angelo", true],
        ["d'angelo", 'x', 'Rosa Dangelo', true],
        // The short word beside the apostrophe is a part of the name
        ["d'angelo", 'x', 'Angelo Rossi', false],
        ["d'a", 'x', "Rosa D'Angelo", true],
        ["d'a", 'x', 'Ada Rossi', false],
        ["o'd", 'x', "Rosa O'Donnell", true],
        ["o'd", 'x', 'Olive Rossi', false],
        ["o'd", 'x', "Mia O'Brien", false],
        ["n'diaye", 'x', 'Awa N’Diaye', true],
        ['anne-marie', 'x', 'Anne Marie Petit', true],
        ['annemarie', 'x', 'Anne-Marie Petit', true],
        ['anne marie', 'x', 'Anne-Marie Petit', true],
        // Every word counts, also beside a word with a hyphen or an apostrophe
        ['jean-paul.sartre', 'x', 'Jean-Paul Belmondo', false],
        ['jean-paul.sartre', 'x', 'Jean-Paul Sartre', true],
        ["mia.o'brien", 'x', "Tom O'Brien", false],
        ['soren-10--19', 'soren-10--85', 'Søren', false],
        ['soren-10--19', 'soren-10--19', 'Søren', true],
        ['田中-太郎', 'x', '田中太郎', true],
        ["ka'iulani", 'x', 'Kaʻiulani', true],
        // Side by side inside one name, never from the username to the name
        ['anna-marie', 'anna', 'Marie Petit', false],
        ['anna marie', 'anna', 'Marie Petit', true],
        ['ada-l', 'ada-lovelace', 'Ada', true],
        ['adal', 'ada-lovelace', 'Ada', true],
        ['田', 'tanaka', '田中太郎', true],
        ['太郎', 'tanaka', '田中太郎', true],
        ['🌱', 'x', 'Ada 🌱', true],
    ] as [$question, $username, $name, $isFound]) {
        if (searchFindsPerson($question, $username, $name) !== $isFound) {
            $wrong[] = $question.($isFound ? ' must find ' : ' must not find ').$name.' ('.$username.')';
        }
    }
    expect($wrong)->toBe([])
        ->and(SearchText::nameQuestion(''))->toBeNull()
        ->and(SearchText::nameQuestion(' @ "" % \\ '))->toBeNull()
        // The first 100 characters and 10 words, as a question
        ->and(substr_count((string) SearchText::nameQuestion(str_repeat('a ', 40)), "'a'"))->toBe(10);
});

test('an emoji of many parts is one word that the database takes (#123)', function () {
    $long = '👩'.str_repeat("\u{200D}👩", 20000);

    expect(searchFinds('garden', "<p>{$long} garden</p>"))->toBeTrue()
        ->and(searchFinds($long, "<p>{$long}</p>"))->toBeTrue()
        ->and(searchFinds('👩‍👩', "<p>{$long}</p>"))->toBeTrue()
        ->and(searchFinds('👨', "<p>{$long}</p>"))->toBeFalse();
});

test('a very long text is read up to a limit, and its words stay small in the memory (#123)', function (string $sign) {
    // The longest post, in signs that become many letters. The server gives 256 MB to one request
    $html = '<p>'.str_repeat($sign, 50_000).'</p>';
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();

    $words = SearchText::vector('A title', $html);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(40 * 1024 * 1024)
        ->and(searchMatches($words, SearchText::question('title')['wide']))->toBeTrue();
})->with([
    'six signs from one' => ['㌖'], 'eighteen signs from one' => ['ﷺ'], 'two words from one' => ['㏂'], 'an emoji' => ['🌱'], 'a word of one letter' => ['a '], 'a usual text' => ['Une idée. '],
]);

test('the longest text that a member writes is read to its end (#123)', function () {
    $html = '<p>'.str_repeat('Straße æ ', 5_550).'kumquat</p>';

    expect(mb_strlen(SearchText::ofHtml($html)))->toBeLessThan(50_000)->toBeGreaterThan(49_000)
        ->and(searchFinds('kumquat', $html))->toBeTrue()
        // And past the limit, a word is not read
        ->and(mb_strlen(SearchText::fold(str_repeat('㌖', 50_000))))->toBe(SearchText::MAX_SIGNS)
        // The accents that go count too: the limit holds before the change
        ->and(SearchText::fold(str_repeat("\u{0301}", SearchText::MAX_SIGNS).'kumquat'))->toBe('')
        ->and(searchFinds('kumquat', '<p>'.str_repeat('a ', SearchText::MAX_SIGNS).'kumquat</p>'))->toBeFalse();
});

test('the parts of a question, as a text shows them (#123)', function () {
    $parts = static fn (string $question): array => array_map(static fn (array $part): string => implode(' ', array_map(static fn (array $one): string => $one['step'].$one['word'].($one['isStart'] ? '*' : ''), $part)), SearchText::parts(SearchText::question($question)['wide']));

    expect($parts('weekly review'))->toBe(['0weekly*', '0review*'])
        ->and($parts('"weekly review" cat'))->toBe(['0weekly 1review', '0cat*'])
        ->and($parts("e-mail l'idée"))->toBe(['0e 1mail*', '0email*', '0idee*'])
        ->and($parts('a'))->toBe(['0a']);
});
