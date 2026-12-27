<?php

use Tests\EmptyObjects;

/*
 * The rule that TestCase holds for each answer of the API: the payload holds no empty object
 */

test('an answer names each empty object of its payload', function (string $json, array $paths) {
    expect(EmptyObjects::in($json))->toBe($paths);
})->with([
    'the payload itself' => ['{"data":{}}', ['data']],
    'a field of an item' => ['{"data":[{"name":"Ada","can_open":{}}]}', ['data.0.can_open']],
    'two levels' => ['{"data":{"members":[{"can_open":{}}],"page":{}}}', ['data.members.0.can_open', 'data.page']],
    'empty lists, null and false' => ['{"data":{"members":[],"next":null,"done":false}}', []],
    'an empty list' => ['{"data":[]}', []],
    'a map that can be empty' => ['{"data":{"social_links":{}}}', []],
    'the metadata and the errors are always objects' => ['{"metadata":{},"errors":{}}', []],
    'no payload' => ['{"message":"Read"}', []],
]);
