<?php

use App\Support\Visit;
use Illuminate\Http\Request;
use Tests\TestCase;

uses(TestCase::class);

test('a person makes a visit with a GET, and a full one asks for the whole page', function (string $method, array $headers, bool $isMade, bool $isFull) {
    $names = array_map(static fn (string $name): string => 'HTTP_'.strtoupper(str_replace('-', '_', $name)), array_keys($headers));
    $request = Request::create('/', $method, server: array_combine($names, array_values($headers)));

    expect(Visit::isMade($request))->toBe($isMade)->and(Visit::isFull($request))->toBe($isFull);
})->with([
    'a full load' => ['GET', [], true, true],
    'a link of the application' => ['GET', ['X-Inertia' => 'true'], true, true],
    'a reload of some props' => ['GET', ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'SpacePages/Show', 'X-Inertia-Partial-Data' => 'program'], true, false],
    'a reload of all props but one' => ['GET', ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'SpacePages/Show', 'X-Inertia-Partial-Except' => 'quiz'], true, false],
    'HEAD' => ['HEAD', [], false, false],
    'Purpose, as Inertia sends it' => ['GET', ['Purpose' => 'prefetch'], false, false],
    'Sec-Purpose of a page that the browser prepares' => ['GET', ['Sec-Purpose' => 'prefetch;prerender'], false, false],
    'X-Moz' => ['GET', ['X-Moz' => 'prefetch'], false, false],
    'a write' => ['POST', [], false, false],
]);
