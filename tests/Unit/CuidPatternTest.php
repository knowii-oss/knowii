<?php

use App\Constants;
use Visus\Cuid2\Cuid2;

/*
 * The pattern of a cuid (#1398): one definition, `Constants::CUID_PATTERN`. A rule that takes a cuid as input reads the
 * constant, so the rules cannot drift apart.
 */

/**
 * The PHP files of the application (app/, routes/ and bootstrap/) that define a constant CUID_PATTERN or write the
 * pattern itself
 *
 * @return list<string>
 */
function cuidPatternDefinitions(): array
{
    $root = dirname(__DIR__, 2);
    $found = [];

    foreach (['app', 'routes', 'bootstrap'] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (str_starts_with($path, 'bootstrap/cache/')) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match('/const\s+(?:string\s+)?CUID_PATTERN\b/', $code) === 1 || str_contains($code, '[a-z][a-z0-9]{1,31}')) {
                $found[] = $path;
            }
        }
    }

    sort($found);

    return $found;
}

test('a cuid that the models make matches the pattern, and a text that is not a cuid does not (#1398)', function () {
    for ($i = 0; $i < 20; $i++) {
        $cuid = (new Cuid2(24))->toString();
        expect(preg_match(Constants::CUID_PATTERN, $cuid))->toBe(1, $cuid);
    }

    foreach (['', 'a', 'Abcdef', '9abcdef', 'abc-def', 'abc def', str_repeat('a', 33), "abcdef\n"] as $text) {
        expect(preg_match(Constants::CUID_PATTERN, $text))->toBe(0, var_export($text, true));
    }
});

test('the pattern of a cuid has one definition, in Constants (#1398)', function () {
    expect(cuidPatternDefinitions())->toBe(['app/Constants.php']);
});
