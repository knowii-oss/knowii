<?php

/*
 * The matrix of HiddenSpacesAnswerAsMissingTest (the rules are written there) for a signed-in person who is not a member,
 * rule 1: the same answer for a space or an item that exists and that the person cannot read, and for one that does not
 * exist, on every kind of route. The helpers are in tests/Pest.php.
 */

beforeEach(function () {
    hiddenSpacesSetUp($this);
});

test('a reader who cannot read a space gets the answer of a space or an item that does not exist, before any item is read', function (string $reader, string $kind) {
    hiddenReaderGetsTheAnswerOfMissing($reader, $kind);
})->with(HIDDEN_READER_GROUPS['non members'])->with(HIDDEN_KIND_NAMES);

test('the same in a public community that everybody with an account can join, whose page without access offers "Join" (#1910)', function (string $reader, string $kind) {
    $this->c['community']->forceFill(['visibility' => 'public', 'join_policy' => 'open'])->save();
    hiddenReaderGetsTheAnswerOfMissing($reader, $kind);
})->with(HIDDEN_READER_GROUPS['non members'])->with(HIDDEN_KIND_NAMES);
