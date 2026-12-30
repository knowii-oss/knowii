<?php

use App\Support\Search\SearchExtract;
use App\Support\Search\SearchText;

/*
 * The extract of a result (#123, ADR 0099; design, section 6): plain text in parts, around the words that match. The brackets of these
 * cases are the parts that match (searchWords).
 */

/**
 * @return array{string, list<array{text: string, match: bool}>}
 */
function searchExtractOf(string $question, string $html): array
{
    $parts = SearchExtract::ofHtml($html, SearchText::parts(SearchText::question($question)['wide']));

    return [searchWords($parts), $parts];
}

test('the parts that match are the words that the question finds (#123)', function (string $question, string $html, string $expected) {
    [$words, $parts] = searchExtractOf($question, $html);

    expect($words)->toBe($expected);
    // No empty part, and the parts take turns
    foreach ($parts as $number => $part) {
        expect($part['text'])->not->toBe('')->and($part['match'])->not->toBe($parts[$number - 1]['match'] ?? null);
    }
})->with([
    'one word' => ['review', '<p>The weekly review.</p>', 'The weekly [review].'],
    'the start of a word' => ['rev', '<p>A review, no preview</p>', 'A [review], no preview'],
    'capitals and accents' => ['idee', '<p>L’IDÉE, une Idée</p>', 'L’[IDÉE], une [Idée]'],
    'an accent as a sign of its own' => ['idee', "<p>Une ide\u{0301}e</p>", "Une [ide\u{0301}e]"],
    'letters that become two' => ['strasse', '<p>Die Straße da</p>', 'Die [Straße] da'],
    'two words' => ['weekly review', '<p>A review, each week, weekly</p>', 'A [review], each week, [weekly]'],
    'a phrase, and not its words alone' => ['"weekly review"', '<p>A review. The weekly review. Weekly</p>', 'A review. The [weekly review]. Weekly'],
    'a phrase over a line' => ['"weekly review"', '<ul><li>weekly</li><li>review</li></ul>', '[weekly review]'],
    'a plural' => ['notes', '<p>One note, two notes</p>', 'One [note], two [notes]'],
    'one word with a hyphen' => ['email', '<p>An e-mail, an email</p>', 'An [e-mail], an [email]'],
    'only a word with a hyphen' => ['email', '<p>My e-mail here</p>', 'My [e-mail] here'],
    'a word with a hyphen after a short word' => ['email', '<p>Écris-moi, l’e-mail suffit</p>', 'Écris-moi, l’[e-mail] suffit'],
    'a short word between two parts' => ['jeanarc', '<p>À Jean-d’Arc</p>', 'À [Jean-d’Arc]'],
    'only a word with an apostrophe' => ['obrien', '<p>Ask O’Brien</p>', 'Ask [O’Brien]'],
    'a name of code' => ['SpacePolicy::view', '<pre><code>SpacePolicy::view($user)</code></pre>', '[SpacePolicy::view]($user)'],
    'pairs of signs' => ['知識管理', '<p>個人の知識管理を始める</p>', '個人の[知識管理]を始める'],
    'the last sign' => ['識', '<p>個人の知識</p>', '個人の知[識]'],
    'an emoji with its skin tone' => ['👍', '<p>Yes 👍🏽 done</p>', 'Yes [👍🏽] done'],
    'a mark inside a word' => ['weekly', '<p>week<b>ly</b> notes</p>', '[weekly] notes'],
    'only in the title' => ['kumquat', '<p>Another text</p>', 'Another text'],
    'no text' => ['kumquat', '<p><img src="kumquat.png" alt="kumquat"></p>', ''],
]);

test('an extract holds no HTML and nothing that the page does not show (#123)', function () {
    [$words, $parts] = searchExtractOf('note', '<p>A note <a href="https://example.com/secret-note" title="note">here</a> &lt;script&gt;alert(1)&lt;/script&gt; <img src="x" alt="a hidden note"></p>');

    expect($words)->toBe('A [note] here <script>alert(1)</script>')
        // The signs of the text itself, as text
        ->and(array_column($parts, 'text'))->toBe(['A ', 'note', ' here <script>alert(1)</script>']);
});

test('a long text gives the part around the first match, from a word to a word (#123)', function () {
    foreach ([0, 30, 150, 1990, 2010, 5000] as $before) {
        $text = str_repeat('Lorem ipsum dolor ', intdiv($before, 18) + ($before > 0 ? 1 : 0)).'the kumquat tree '.str_repeat('sit amet elit ', 300);
        [$words, $parts] = searchExtractOf('kumquat', "<p>{$text}</p>");
        $plain = implode('', array_column($parts, 'text'));
        expect($words)->toContain('the [kumquat] tree')->toEndWith('…')
            ->and(str_starts_with($plain, '…'))->toBe($before > 60)
            ->and(mb_strlen(trim($plain, '…')))->toBeLessThanOrEqual(SearchExtract::LENGTH)->toBeGreaterThan(200)
            // Every word of it is a whole word of the text
            ->and(array_diff(explode(' ', trim($plain, '… ')), explode(' ', $text)))->toBe([]);
    }
    // At the end of the text there is no "…"
    foreach (range(150, 180) as $times) {
        expect(searchExtractOf('kumquat', '<p>'.str_repeat('Lorem ipsum ', $times).'kumquat</p>')[0])->toEndWith('Lorem ipsum [kumquat]')->toStartWith('…');
    }
});

test('a short text keeps its start, and a match at the end of a text stays in the lines that a phone shows (#123)', function (int $before, int $after, int $left) {
    $text = str_repeat('a ', intdiv($before, 2)).'kumquat'.str_repeat(' b', intdiv($after, 2));
    $words = searchExtractOf('kumquat', "<p>{$text}</p>")[0];

    expect(mb_strpos(ltrim($words, '…'), '[kumquat]'))->toBe($left)
        ->and(str_starts_with($words, '…'))->toBe($left < $before);
})->with([
    'near the start' => [20, 10, 20],
    'a text of 90 signs, a match at 80' => [80, 2, 80],
    'one hundred signs before it' => [100, 100, 100],
    'more before it: a word later' => [110, 20, 98],
    'the end of a long text' => [900, 0, 98],
    'the room at the end counts first' => [300, 200, 58],
]);

test('a wide sign has the room of two, so a match after Chinese or Japanese is in the lines of a phone too (#123)', function (int $before, int $after, int $left) {
    $words = searchExtractOf('柑橘', '<p>'.str_repeat('知', $before).'柑橘'.str_repeat('識', $after).'</p>')[0];

    expect(mb_strpos(ltrim($words, '…'), '[柑橘]'))->toBe($left)
        ->and(str_starts_with($words, '…'))->toBe($before > $left);
})->with([
    'a short text' => [40, 2, 40],
    'the end of a text' => [300, 0, 50],
    'the middle of a text' => [300, 400, 30],
]);

test('the short way gives the start of the text, with the words that match in it (#123)', function (string $html, string $expected) {
    expect(searchWords(SearchExtract::ofStart($html, SearchText::parts(SearchText::question('kumquat')['wide']))))->toBe($expected);
})->with([
    'a short text' => ['<p>A <b>kumquat</b> tree</p>', 'A [kumquat] tree'],
    'a long one, whose match comes later' => ['<p>'.str_repeat('Lorem ipsum ', 40).'kumquat</p>', rtrim(str_repeat('Lorem ipsum ', 20)).'…'],
    'no text' => ['<p></p>', ''],
]);

test('the extract starts at the place with the most words of the question (#123)', function () {
    $html = '<p>A review. '.str_repeat('Lorem ipsum ', 60).'the weekly review of it. '.str_repeat('sit amet ', 60).'</p>';

    expect(searchExtractOf('weekly review', $html)[0])->toContain('the [weekly] [review] of it');
});

test('a cut is never inside a sign (#123)', function (string $sign) {
    // The place of the match moves by one sign at a time, so each cut falls beside each sign once
    foreach (range(0, 12) as $more) {
        $text = str_repeat($sign, 90 + $more).'kumquat'.str_repeat($sign, 400);
        [, $parts] = searchExtractOf('kumquat', '<p>'.$text.'</p>');
        foreach ($parts as $part) {
            expect(mb_check_encoding($part['text'], 'UTF-8'))->toBeTrue()
                ->and(str_replace([$sign, rtrim($sign, '. '), 'kumquat', '…', '.', ' '], '', $part['text']))->toBe('');
        }
    }
})->with([
    'a letter with two accents' => ["e\u{0301}\u{0323}."],
    'a family' => ['👨‍👩‍👧‍👦'],
    'a flag' => ['🇧🇪'],
    'a skin tone' => ['👍🏽'],
    'a Hindi syllable' => ['क्षि '],
    'a sign of four bytes' => ['𝔘.'],
]);

test('a pile of marks, broken bytes and very long texts take no long time and no error (#123)', function () {
    foreach (['a'.str_repeat("\u{0301}", 50_000).' kumquat', "kumquat \xC3\x28 \xFF end", str_repeat('kumquat ', 6_000), str_repeat('㌖', 50_000).' kumquat', str_repeat('a', 50_000).' kumquat'] as $text) {
        $start = hrtime(true);
        [$words, $parts] = searchExtractOf('kumquat', "<p>{$text}</p>");
        expect($words)->toContain('[kumquat]')
            ->and(json_encode($parts))->toBeString()
            ->and(strlen(implode('', array_column($parts, 'text'))))->toBeLessThan(2_000)
            ->and((hrtime(true) - $start) / 1_000_000)->toBeLessThan(1000);
    }
});

test('the title comes whole, with the words that match (#123)', function () {
    $title = 'Notes: '.str_repeat('a long title ', 14);

    expect(searchWords(SearchExtract::ofTitle($title, SearchText::parts(SearchText::question('note')['wide']))))->toBe('[Notes]: '.trim(substr($title, 7)));
});
