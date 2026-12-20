<?php

/*
 * The nginx site template of deploy/server/ (#1172) keeps the rules of SELF_HOSTING.md: the limits of the body, with the
 * same upload routes, the live connections to Reverb, the forwarded values set by the proxy, the address of the visitor
 * from a file of the operator, and no default server.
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
