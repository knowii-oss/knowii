<?php

use App\Enums\KnowiiModerationGround;

/*
 * The sentence of each rule of a removal (#1480) says the words of the content policy (section 2), in the template and in
 * the hosted text: the author reads both.
 */

/**
 * The list of section 2 of the text, by its number
 *
 * @return array<int, string>
 */
function moderationGroundPolicy(string $file): array
{
    $files = glob(dirname(__DIR__, 2).'/'.$file) ?: [];
    expect($files)->not->toBe([]);
    $text = (string) file_get_contents($files[0]);
    $section = explode("\n## 3.", explode("\n## 2.", $text)[1])[0];
    preg_match_all('/^(\d+)\. (.+)$/m', $section, $items);

    return array_combine(array_map(intval(...), $items[1]), $items[2]);
}

test('each rule of the platform has the words of its item of the content policy (#1480)', function (string $file) {
    $policy = moderationGroundPolicy($file);
    $rules = array_values(array_filter(KnowiiModerationGround::cases(), static fn (KnowiiModerationGround $ground): bool => $ground !== KnowiiModerationGround::CommunityRules));
    expect(count($policy))->toBe(count($rules));

    foreach ($rules as $index => $ground) {
        $item = $policy[$index + 1];
        $sentence = $ground->explanation();
        expect($sentence)->toStartWith('The content policy forbids ');
        $words = mb_ucfirst(substr($sentence, strlen('The content policy forbids ')));
        // The item can go on after these words ("We report it to the authorities.")
        expect($item)->toStartWith($words);
    }
})->with(['the template' => ['resources/legal-templates/content-policy.md'], 'the hosted text' => ['deploy/*/legal/content-policy.md']]);

test('a rule of the community points to the note, which it requires (#1480)', function () {
    expect(KnowiiModerationGround::CommunityRules->explanation())->toBe('Each community can add its own rules. The note of the team says which rule it is, and why.')
        ->and(KnowiiModerationGround::CommunityRules->needsNote())->toBeTrue()
        ->and(array_keys(KnowiiModerationGround::explanations()))->toBe(KnowiiModerationGround::toStringArray());
});
