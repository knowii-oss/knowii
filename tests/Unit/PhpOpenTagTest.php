<?php

/*
 * Every PHP file of the code and of the tests starts with the open tag `<?php` (#1725). Without it, PHP prints the file as
 * text: a test file runs none of its tests and the run still passes, and a file of the application sends its code to the
 * output. A byte before the tag (a byte order mark, a blank line) sends output too. The files that the framework
 * generates (bootstrap/cache/) are not code of the project.
 */

/**
 * The PHP files of these folders that do not start with `<?php`, from the root, without the files under the skipped
 * folders
 *
 * @param  list<string>  $folders
 * @param  list<string>  $skipped  folders from the root, each with a slash at the end
 * @return list<string>
 */
function phpFilesWithoutOpenTag(string $root, array $folders, array $skipped = []): array
{
    $files = [];
    foreach ($folders as $folder) {
        foreach (applicationPhpFiles($root.'/'.$folder) as $path) {
            $file = substr($path, strlen($root) + 1);
            foreach ($skipped as $skippedFolder) {
                if (str_starts_with($file, $skippedFolder)) {
                    continue 2;
                }
            }
            if (preg_match('/\A<\?php(\s|\z)/', (string) file_get_contents($path, length: 6)) !== 1) {
                $files[] = $file;
            }
        }
    }
    sort($files);

    return $files;
}

test('every PHP file of app, bootstrap, config, database, lang, routes and tests starts with <?php (#1725)', function () {
    expect(phpFilesWithoutOpenTag(dirname(__DIR__, 2), ['app', 'bootstrap', 'config', 'database', 'lang', 'routes', 'tests'], ['bootstrap/cache/']))->toBe([]);
});

test('the guard finds a PHP file without the open tag, or with a byte before it (#1725)', function () {
    $root = sys_get_temp_dir().'/php-open-tag-'.bin2hex(random_bytes(4));
    mkdir($root.'/tests/Feature', recursive: true);
    mkdir($root.'/bootstrap/cache', recursive: true);
    $files = [
        'tests/Good.php' => "<?php\n\necho 1;\n",
        'tests/Feature/NoTag.php' => "\ntest('never runs', fn () => true);\n",
        'tests/Feature/ByteOrderMark.php' => "\u{FEFF}<?php\n",
        'tests/Feature/Short.php' => "<?=\$x;\n",
        'bootstrap/NoTag.php' => "return [];\n",
        'bootstrap/cache/Generated.php' => "return [];\n",
    ];
    foreach ($files as $path => $content) {
        file_put_contents($root.'/'.$path, $content);
    }

    try {
        expect(phpFilesWithoutOpenTag($root, ['tests', 'bootstrap'], ['bootstrap/cache/']))->toBe(['bootstrap/NoTag.php', 'tests/Feature/ByteOrderMark.php', 'tests/Feature/NoTag.php', 'tests/Feature/Short.php'])
            // A skipped folder is skipped only by its whole name
            ->and(phpFilesWithoutOpenTag($root, ['bootstrap'], ['bootstrap/cach/']))->toBe(['bootstrap/NoTag.php', 'bootstrap/cache/Generated.php']);
    } finally {
        foreach (array_keys($files) as $path) {
            unlink($root.'/'.$path);
        }
        rmdir($root.'/tests/Feature');
        rmdir($root.'/tests');
        rmdir($root.'/bootstrap/cache');
        rmdir($root.'/bootstrap');
        rmdir($root);
    }
});
