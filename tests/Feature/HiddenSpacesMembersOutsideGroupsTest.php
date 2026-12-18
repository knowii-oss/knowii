<?php

/*
 * The matrix of HiddenSpacesAnswerAsMissingTest (the rules are written there) for a member outside the access groups of
 * the space, rule 2: the member may learn that the space exists, and nothing of what is in it, on every kind of route.
 * The helpers are in tests/Pest.php.
 */

beforeEach(function () {
    hiddenSpacesSetUp($this);
});

test('a reader who cannot read a space gets the answer of a space or an item that does not exist, before any item is read', function (string $reader, string $kind) {
    hiddenReaderGetsTheAnswerOfMissing($reader, $kind);
})->with(['a member outside the groups', 'a member outside the groups who asks for JSON'])->with(HIDDEN_KIND_NAMES);
