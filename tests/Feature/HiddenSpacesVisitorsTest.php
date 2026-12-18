<?php

/*
 * The matrix of HiddenSpacesAnswerAsMissingTest (the rules are written there) for a visitor, rule 1: a visitor gets the
 * same answer for a space or an item that exists and that it cannot read, and for one that does not exist, on every kind
 * of route. The helpers are in tests/Pest.php.
 */

beforeEach(function () {
    hiddenSpacesSetUp($this);
});

test('a reader who cannot read a space gets the answer of a space or an item that does not exist, before any item is read', function (string $reader, string $kind) {
    hiddenReaderGetsTheAnswerOfMissing($reader, $kind);
})->with(['a visitor', 'a visitor who asks for JSON'])->with(HIDDEN_KIND_NAMES);
