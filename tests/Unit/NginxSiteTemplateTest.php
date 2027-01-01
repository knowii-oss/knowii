<?php

use App\ApiRoutes;

/*
 * The nginx site template of deploy/server/ (#1172) keeps the rules of SELF_HOSTING.md: the limits of the body, with the
 * same upload routes, the live connections to Reverb, the forwarded values set by the proxy, the address of the visitor
 * from a file of the operator, no default server, and no access log for the live rooms (#1931).
 */

function nginxSiteTemplate(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/deploy/server/nginx-site.conf.template');
}

/**
 * The regular expression of the location of the upload routes in a text
 */
function nginxUploadLocation(string $text): ?string
{
    return preg_match('/^\s*location ~ (\^\/api\/v1\/\S+) \{/m', $text, $match) === 1 ? $match[1] : null;
}

test('the template has every placeholder and no value of one server (#1172)', function () {
    $template = nginxSiteTemplate();
    preg_match_all('/<([A-Z_]+)>/', $template, $matches);

    expect(array_values(array_unique($matches[1])))->toEqualCanonicalizing(['HOST_NAME', 'CERTIFICATE_FILE', 'CERTIFICATE_KEY_FILE', 'APP_PORT', 'REVERB_PORT', 'REAL_IP_INCLUDE'])
        ->and($template)->toContain('server_name <HOST_NAME>;')
        ->and($template)->toContain('ssl_certificate     <CERTIFICATE_FILE>;')
        ->and($template)->toContain('ssl_certificate_key <CERTIFICATE_KEY_FILE>;')
        ->and($template)->toContain('include <REAL_IP_INCLUDE>;')
        ->and($template)->not->toContain('default_server')
        ->and($template)->not->toMatch('/proxy_pass http:\/\/127\.0\.0\.1:\d/');
});

test('the template limits the body like SELF_HOSTING.md, with the same upload routes (#1172)', function () {
    $template = nginxSiteTemplate();
    $guide = (string) file_get_contents(dirname(__DIR__, 2).'/SELF_HOSTING.md');

    expect(nginxUploadLocation($template))->not->toBeNull()
        ->and(nginxUploadLocation($template))->toBe(nginxUploadLocation($guide))
        ->and($template)->toMatch('/^    client_max_body_size 1m;$/m')
        ->and($template)->toMatch('/^        client_max_body_size 55m;$/m');
});

test('the template keeps room for the headers of a page, as the guide says, and so does every location (#1937)', function () {
    $template = nginxSiteTemplate();
    $lines = "\n    proxy_buffer_size 16k;\n    proxy_buffers 8 16k;\n";

    expect($template)->toContain($lines)
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/SELF_HOSTING.md'))->toContain($lines)
        ->and(substr_count($template, 'proxy_buffer'))->toBe(2);
});

test('the example of the guide for PHP-FPM keeps the same room (#1937)', function () {
    expect((string) file_get_contents(dirname(__DIR__, 2).'/SELF_HOSTING.md'))
        ->toContain("\n        fastcgi_buffer_size 16k;\n        fastcgi_buffers 8 16k;\n");
});

test('the template writes no access log for the addresses of a live room, and sends them to the app like the others (#1931)', function () {
    $template = nginxSiteTemplate();
    preg_match('/^    location ~ (\S+\/room\S*) \{\n(.*?)\n    \}/ms', $template, $room);
    preg_match('/^    location \/ \{\n(.*?)\n    \}/ms', $template, $app);
    [, $pattern, $lines] = $room;

    expect($lines)->toBe("        access_log off;\n".$app[1])
        ->and(substr_count($template, 'access_log off;'))->toBe(1 + substr_count($template, '"access_log off;"'))
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/SELF_HOSTING.md'))->toContain("`{$pattern}`");

    $isRoom = static fn (string $address): bool => preg_match('~'.$pattern.'~', $address) === 1;
    $values = [ApiRoutes::PARAM_COMMUNITY => 'c1', ApiRoutes::PARAM_SPACE => 's1', ApiRoutes::PARAM_EVENT => 'e1', ApiRoutes::PARAM_USER_CUID => 'u1'];
    $rooms = array_filter((new ReflectionClass(ApiRoutes::class))->getConstants(), static fn (mixed $route, string $name): bool => is_string($route) && str_starts_with($name, 'COMMUNITY_SPACE_EVENT_ROOM'), ARRAY_FILTER_USE_BOTH);
    expect($rooms)->toHaveCount(11);
    foreach ($rooms as $route) {
        expect($isRoom('/'.ApiRoutes::path($route, $values)))->toBeTrue();
    }
    $event = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM, $values);
    expect($isRoom(dirname($event)))->toBeFalse()
        ->and($isRoom(dirname($event).'/replay'))->toBeFalse()
        ->and($isRoom($event.'s'))->toBeFalse();
});

test('the live connections go to Reverb, the rest to the app, with the forwarded values of the proxy (#1172)', function () {
    $template = nginxSiteTemplate();
    preg_match('/location ~ \^\/apps\?\/ \{(.*?)\n    \}/s', $template, $reverb);
    preg_match('/location \/ \{(.*?)\n    \}/s', $template, $app);
    $reverb = $reverb[1] ?? '';
    $app = $app[1] ?? '';

    expect($reverb)->toContain('proxy_pass http://127.0.0.1:<REVERB_PORT>;')
        ->and($reverb)->toContain('proxy_set_header Upgrade $http_upgrade;')
        ->and($reverb)->toContain('proxy_read_timeout 3600s;')
        ->and($app)->toContain('proxy_pass http://127.0.0.1:<APP_PORT>;');
    foreach (['X-Forwarded-For $remote_addr', 'X-Forwarded-Host $http_host', 'X-Forwarded-Port $server_port', 'X-Forwarded-Proto $scheme', 'X-Forwarded-Prefix ""'] as $header) {
        expect($app)->toContain("proxy_set_header {$header};");
    }
});
