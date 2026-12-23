<?php

/*
 * The words of the sign-in, the sign-up and the sensitive actions, in plain English: what to do next, never a word of the
 * framework. The framework gives the keys that are not here (documentation/architecture/backend.md, "The words of an
 * error"). The answer of a public form never tells whether an account exists.
 */
return [
    // The same words for every address, with and without an account
    'failed' => 'The email address or the password is not correct. Try again, or use "Forgot your password?".',

    // A wrong current password, on every form that asks for it
    'password' => 'The password is not correct. Try again.',

    // A form that takes a code of the app only: the sign-in and the set-up of the second factor
    'app_code' => 'This code is not correct. Enter the code that your app shows now.',

    // A form that takes a code of the app or a recovery code in one field
    'app_or_recovery_code' => 'This code is not correct. Enter the code that your app shows now, or a recovery code.',

    'recovery_code' => 'This recovery code is not correct, or you already used it. Enter another one.',

    // Two empty fields whose message depends on the form: a `name` is also the name of a community or of a group, and a
    // `password` is the one of the account or a new one. The actions of the account give these messages to their validators
    'name_missing' => 'Enter your name.',
    'new_password_missing' => 'Choose a password.',
];
