<?php

use App\Http\Controllers\StoredFileController;
use App\Support\Files\FileAddress;

/*
 * The web servers that send the images of the members (#1945, ADR 0098) keep the address, the folder and the time that the
 * application gives. tools/test/web-server-files.sh asks the real web server of the production image.
 */

function filesOfTheServer(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

test('the web server of the image keeps the address and the time of the application', function () {
    preg_match('/\t@files \{\n\t\tpath_regexp \^(\S+)\.\*\[\^\/\]\$\n\t\tfile\n\t\tnot path \*\.php\n\t\}\n\theader @files Cache-Control "([^"]+)"/', filesOfTheServer('docker/production/Caddyfile'), $match);

    expect($match[1] ?? null)->toBe(FileAddress::START)->and($match[2] ?? null)->toBe(StoredFileController::KEEP);
});

test('the example of nginx keeps them too', function () {
    preg_match('/location (\/files\/) \{\s+add_header Cache-Control "([^"]+)";\s+try_files \$uri \/index\.php\?\$query_string;\s+\}/', filesOfTheServer('SELF_HOSTING.md'), $match);

    expect($match[1] ?? null)->toBe(FileAddress::START)->and($match[2] ?? null)->toBe(StoredFileController::KEEP);
});

test('the image makes the links of the configuration at its start', function () {
    expect(filesOfTheServer('docker/production/entrypoint.sh'))->toContain("\nphp artisan storage:link --force\n")
        ->and(filesOfTheServer('config/filesystems.php'))->toContain("public_path('".trim(FileAddress::START, '/')."') => storage_path('app/public'),");
});

test('only the front page of the application runs as a program', function () {
    $nginx = filesOfTheServer('SELF_HOSTING.md');
    preg_match_all('/^ *location ([^{\n]*php[^{\n]*) \{\n([^}]*)\}/m', $nginx, $locations);

    expect(array_map(trim(...), $locations[1]))->toBe(['= /index.php', '~* \.php(/|$)'])
        ->and($locations[2][0])->toContain('fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;')
        ->and(trim($locations[2][1]))->toBe('return 404;')
        ->and($nginx)->not->toContain('$fastcgi_script_name')
        ->and(filesOfTheServer('docker/production/Caddyfile'))->toContain("path_regexp (?i)\\.php(/|$)\n\t\tnot path /index.php /index.php/*\n\t}\n\trewrite @program /index.php\n\n\tphp_server {\n\t\ttry_files {path} index.php\n\t}");
});
