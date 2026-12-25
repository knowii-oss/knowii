<?php

declare(strict_types=1);

// PHP has these ones without a package or a setting
const EXTENSIONS_OF_PHP = ['date', 'filter', 'hash', 'json', 'libxml', 'pcre', 'session'];

it('names each PHP extension that Composer requires in the guide for a server', function () {
    $read = static fn (string $file): array => json_decode((string) file_get_contents(dirname(__DIR__, 2).'/'.$file), true, flags: JSON_THROW_ON_ERROR);
    $required = [$read('composer.json')['require'], ...array_column($read('composer.lock')['packages'], 'require')];
    $extensions = collect($required)
        ->flatMap(static fn (array $require): array => array_keys($require))
        ->filter(static fn (string $name): bool => str_starts_with($name, 'ext-'))
        ->map(static fn (string $name): string => substr($name, 4))
        ->unique()
        ->diff(EXTENSIONS_OF_PHP);

    preg_match('/^The required PHP extensions are: (.+)$/m', (string) file_get_contents(dirname(__DIR__, 2).'/SELF_HOSTING.md'), $list);
    preg_match_all('/`([a-z0-9_]+)`/', $list[1] ?? '', $named);

    expect($extensions)->toContain('curl', 'intl', 'openssl', 'sodium')
        ->and($extensions->diff($named[1])->values()->all())->toBe([]);
});
