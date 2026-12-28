<?php

/*
 * `->not->toContain()` takes one text. With several texts, Pest fails only when ALL of them are there, so the check says
 * less than it reads. A message for the failure is one more text for it too. Write one call for each text, and
 * `expect(str_contains($page, $text))->toBeFalse($message)` for a message.
 */

/**
 * The lines of a PHP file that give several texts, or a spread list, to `->not->toContain()` or `->not->toContainEqual()`
 *
 * @return list<int>
 */
function linesWithSeveralTextsNotContained(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $text = static fn (int $at): string => $tokens[$at]->text ?? '';
    $lines = [];
    foreach ($tokens as $at => $token) {
        if (! $token->is(['toContain', 'toContainEqual']) || $text($at + 1) !== '(') {
            continue;
        }
        // Pest takes `->not->` and `->not()->`
        $not = $text($at - 2) === ')' && $text($at - 3) === '(' ? $at - 4 : $at - 2;
        if ($text($not) !== 'not' || ! ($tokens[$not - 1] ?? $token)->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            continue;
        }
        $isSeveral = $text($at + 2) === '...' && $text($at + 3) !== ')';
        $depth = 0;
        for ($next = $at + 1; isset($tokens[$next]); $next++) {
            if ($tokens[$next]->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $depth++;
            } elseif ($tokens[$next]->is([')', ']', '}'])) {
                $depth--;
            }
            if ($depth === 0) {
                break;
            }
            // A comma after the last text is no second one
            $isSeveral = $isSeveral || ($depth === 1 && $text($next) === ',' && $text($next + 1) !== ')');
        }
        if ($isSeveral) {
            $lines[] = $token->line;
        }
    }

    return $lines;
}

test('no test gives several texts to one ->not->toContain()', function () {
    $root = dirname(__DIR__, 2);
    $found = [];
    foreach (applicationPhpFiles($root.'/tests') as $path) {
        foreach (linesWithSeveralTextsNotContained((string) file_get_contents($path)) as $line) {
            $found[] = substr($path, strlen($root) + 1).':'.$line;
        }
    }

    expect($found)->toBe([]);
});

test('the guard finds several texts and a spread list, on one line and on many', function (string $call, bool $isFound) {
    expect(linesWithSeveralTextsNotContained("<?php\n\nexpect(\$page){$call};\n"))->toBe($isFound ? [3 + substr_count(strstr($call, 'toContain', true) ?: '', "\n")] : []);
})->with([
    'two texts' => ["->not->toContain('a', 'b')", true],
    'a message' => ['->not->toContain($text, "the page {$name}")', true],
    'a spread list' => ['->not->toContain(...$texts)', true],
    'a text and a spread list' => ["->not->toContain('a', ...\$texts)", true],
    'the call of not()' => ["->not()->toContain('a', 'b')", true],
    'on many lines' => ["\n    ->not\n    ->toContain(\n        'a', // the first\n        'b',\n    )", true],
    'later in the chain' => ["->toBeString()->and(\$other)->not->toContain(\$list['x'], 'b')", true],
    'equal items' => ['->not->toContainEqual(1, 2)', true],
    'one text' => ["->not->toContain('a')", false],
    'one text with a comma after it' => ["->not->toContain(\n    'a',\n)", false],
    'one text for each call' => ["->not->toContain('a')->not->toContain('b')", false],
    'a comma inside the text' => ["->not->toContain('a, b')", false],
    'a call and a list in the text' => ["->not->toContain(implode(',', ['a', 'b']))", false],
    'braces in the text' => ['->not->toContain("{$a[0]}, {$b}")', false],
    'several texts that are there' => ["->toContain('a', 'b')", false],
]);
