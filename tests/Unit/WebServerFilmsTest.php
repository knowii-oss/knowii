<?php

use App\Exceptions\StorageUnavailableException;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlaceSettings;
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
        // One for the films of today, and one for the films of another disk
        ->and(substr_count($caddyfile, 'file_server'))->toBe(2);
});

/**
 * What each web server sends from the folder of the added places: its pattern
 *
 * @return array<string, string>
 */
function webServerPatternsOfPlaces(): array
{
    preg_match('/@one path_regexp (\S+)\n/', webServerFile('docker/production/Caddyfile'), $caddy);
    preg_match('/location ~ (\S*_places\S*) \{/', webServerFile('SELF_HOSTING.md'), $nginx);

    return ['Caddy' => $caddy[1] ?? '', 'nginx' => $nginx[1] ?? ''];
}

test('each web server sends the films of another disk, and no other file of it (#1943)', function () {
    foreach (webServerPatternsOfPlaces() as $server => $pattern) {
        $sends = static fn (string $path): bool => preg_match('#'.$pattern.'#', FilmResponse::ADDRESS_OF_PLACES.$path) === 1;

        expect($sends('disk2/films/a1b2/Film9.mp4'))->toBeTrue($server)->and($sends('2tb/films/a1b2/Film9.mp4'))->toBeTrue($server);
        foreach ([PlaceMark::FILE, 'disk2/'.PlaceMark::FILE, 'disk2/course-materials/a1b2/c.pdf', 'disk2/course-materials/a1b2/c.mp4', 'disk2/films/one.mp4', 'disk2/films/a1b2/one.txt', 'disk2/films/a1b2/../../x/one.mp4',
            'disk2/films/a1b2/.mp4', 'disk2/films/a1b2/one.mp4/x', '../app/films/a1b2/one.mp4', 'x/disk2/films/a1b2/one.mp4'] as $other) {
            expect($sends($other))->toBeFalse("{$server}: {$other}");
        }
    }
});

test('the web server of the image reads another disk in the folder of the places, and says "at the moment" when it is away (#1943)', function () {
    $caddyfile = webServerFile('docker/production/Caddyfile');
    preg_match('/@place header '.FilmResponse::HEADER.' (\S+)\n.*?root \* (\S+)\n.*?uri strip_prefix (\S+)\n/s', $caddyfile, $block);
    preg_match('/handle @place \{\n(.*?)\n\t\t\}\n/s', $caddyfile, $away);

    expect(array_slice($block, 1))->toBe([FilmResponse::ADDRESS_OF_PLACES.'*', '/app/storage/'.PlaceSettings::FOLDER, rtrim(FilmResponse::ADDRESS_OF_PLACES, '/')])
        ->and($away[1] ?? '')->toContain('respond "'.StorageUnavailableException::CANNOT_OPEN.'" 503')->toContain('Cache-Control no-store')->toContain('Retry-After 300')
        ->and(webServerFile('bootstrap/app.php'))->toContain("\$headers = ['Cache-Control' => 'no-store', 'Retry-After' => '300'];");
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

test('the example of nginx reads another disk in the folder of the places, follows no link there, and says 503 when it is away (#1943)', function () {
    preg_match('/location ~ \S*_places\S* \{\n(.*?)\n    \}\n/s', webServerFile('SELF_HOSTING.md'), $location);
    $folder = '/var/www/knowii/storage/'.PlaceSettings::FOLDER;

    expect($location[1] ?? '')->toContain("        internal;\n")->toContain("        alias {$folder}/$1;\n")->toContain("        disable_symlinks on from={$folder};\n")
        ->toContain("        add_header X-Content-Type-Options nosniff;\n")->toContain('        error_page 403 404 = @disk_away;')
        // Every other name, and a person who opens the address, get a 404
        ->and(webServerFile('SELF_HOSTING.md'))->toContain("    location /_places/ {\n        return 404;\n    }\n")
        ->toMatch('/location @disk_away \{\n        if \(\$upstream_http_x_accel_redirect = ""\) \{\n            return 404;\n        \}\n        add_header Retry-After 300 always;\n        return 503;\n    \}/');
});
