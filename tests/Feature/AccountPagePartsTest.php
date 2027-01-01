<?php

use Laravel\Jetstream\Jetstream;

/*
 * The page of the account has parts of its own, each with its queries (JetstreamServiceProvider). They are registered for the whole process,
 * and many tests share one process: the page of a test asks for each part once, whatever ran before it.
 */
test('the page of the account has each of its parts once', function (int $_) {
    $parts = (fn (): array => $this->renderingCallbacks['Profile/Show'])->call(Jetstream::inertia());
    $names = array_map(static fn (Closure $part): string => (new ReflectionFunction($part))->getName(), $parts);

    expect($names)->toContain('withOwnReplays')->toBe(array_values(array_unique($names)));
})->with(['the first test' => 1, 'the next one' => 2]);
