<?php

/*
 * The nginx site of the media server (deploy/server/nginx-rooms-site.conf.template, #1930, ADR 0092)
 */

function nginxRoomsTemplate(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/deploy/server/nginx-rooms-site.conf.template');
}

test('the template has every placeholder and no value of one server (#1930)', function () {
    preg_match_all('/<([A-Z_]+)>/', nginxRoomsTemplate(), $matches);

    expect(array_values(array_unique($matches[1])))->toEqualCanonicalizing(['ROOMS_HOST_NAME', 'CERTIFICATE_FILE', 'CERTIFICATE_KEY_FILE', 'ROOMS_PORT'])
        ->and(nginxRoomsTemplate())->not->toContain('default_server');
});

test('only the connection to a room goes through, with a limit for each address, and nothing is written down (#1930)', function () {
    $template = nginxRoomsTemplate();
    preg_match_all('/^    location (.*) \{$/m', $template, $locations);
    $lines = array_map(trim(...), explode("\n", $template));

    expect($locations[1])->toBe(['~ ^/rtc(/|$)', '/'])
        ->and(substr_count($template, 'proxy_pass '))->toBe(1)
        ->and($lines)->toContain(
            'limit_req_zone $binary_remote_addr zone=knowii_rooms_<ROOMS_PORT>:1m rate=5r/s;',
            'limit_req zone=knowii_rooms_<ROOMS_PORT> burst=40 nodelay;',
            'return 404;',
            'access_log off;',
            'error_log /dev/null emerg;',
            'proxy_pass http://127.0.0.1:<ROOMS_PORT>;',
            'proxy_set_header Upgrade $http_upgrade;',
            'proxy_read_timeout 3600s;',
            'limit_req_status 429;',
            'client_max_body_size 1k;',
            'proxy_set_header X-Forwarded-For "";',
            'if ($request_uri !~ "^/rtc[/?]|^/rtc$") {',
        );
});
