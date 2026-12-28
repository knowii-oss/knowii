<?php

use App\Support\Films\FilmResponse;
use App\Support\Films\MediaDisk;

/*
 * The web servers that send the stored films (#1937, ADR 0096) read what FilmResponse writes: the header, the address and the
 * folder. tools/test/web-server-films.sh asks the real web server of the production image.
 */

function webServerFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

/**
 * The folder of the films, from the folder of the application
 */
function webServerFilmsFolder(): string
{
    $filesystems = webServerFile('config/filesystems.php');
    expect($filesystems)->toContain("'".MediaDisk::DISK."' => [\n            'driver' => 'local',\n            'root' => storage_path('app/replays'),");

    return 'storage/app/replays/'.MediaDisk::FILMS;
}

test('the web server of the image sends the film that the application names, and hides its address (#1937)', function () {
    $caddyfile = webServerFile('docker/production/Caddyfile');
    preg_match('/\tintercept \{\n(.*?)\n\t\}/s', $caddyfile, $block);
    $header = FilmResponse::HEADER;

    expect($block[1] ?? '')->toContain("@film header {$header} ".FilmResponse::ADDRESS.'*')
        ->toContain('root * /app/'.webServerFilmsFolder()."\n")
        ->toContain("rewrite * {http.intercept.header.{$header}}\n")
        ->toContain('uri strip_prefix '.rtrim(FilmResponse::ADDRESS, '/')."\n")
        ->toContain("header -{$header}\n")
        ->and(substr_count($caddyfile, 'file_server'))->toBe(1);
});

test('the image always lets its web server send the films, before it reads the settings (#1937)', function () {
    $entrypoint = webServerFile('docker/production/entrypoint.sh');

    expect($entrypoint)->toContain("\nexport REPLAYS_SENT_BY=".FilmResponse::SENT_BY_WEB_SERVER."\n")
        ->and(strpos($entrypoint, 'export REPLAYS_SENT_BY'))->toBeLessThan((int) strpos($entrypoint, 'php artisan config:cache'));
});

test('the example of nginx sends the same folder, and no browser opens its address (#1937)', function () {
    preg_match('/location (\S+) \{\s+internal;\s+alias (\S+);\s+add_header X-Content-Type-Options nosniff;\s+\}/', webServerFile('SELF_HOSTING.md'), $location);

    expect($location[1] ?? null)->toBe(FilmResponse::ADDRESS)
        ->and($location[2] ?? null)->toBe('/var/www/knowii/'.webServerFilmsFolder().'/');
});
