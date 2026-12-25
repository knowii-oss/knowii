<?php

/*
 * The messages of the validation that a person meets on the account pages. The framework gives every other message, also
 * the other sizes of `min` and `max` (documentation/architecture/backend.md, "The words of an error"). The API gives the
 * same messages as the pages.
 */
return [
    'confirmed' => 'The two entries are not the same. Type the same :attribute in both fields.',
    'email' => 'Enter a valid email address, for example name@example.com.',
    'max' => [
        'string' => 'Use at most :max characters for the :attribute.',
    ],
    'min' => [
        'string' => 'Use at least :min characters for the :attribute.',
    ],
    'password' => [
        'uncompromised' => 'This password is in a list of leaked passwords. Choose another one.',
    ],
    // Every address takes the rule Constants::RULE_WEB_ADDRESS. The same words as WAY_IN_URL_MESSAGE (space-lock-screen.schema.ts)
    'url' => 'Use an address that starts with http:// or https://',

    // Only attributes that mean the same thing in every form
    'custom' => [
        'current_password' => [
            'required' => 'Enter your current password.',
        ],
        'email' => [
            'required' => 'Enter an email address.',
        ],
        'password' => [
            'required' => 'Enter your password.',
        ],
        // The text of the box depends on the legal texts of the instance (#1653): the message names none
        'terms' => [
            'accepted' => 'Tick this box to create your account.',
        ],
        'username' => [
            'regex' => 'Use only the letters a to z, numbers and dashes for the username.',
            'string' => 'Enter a username.',
        ],
    ],

    // The name of a field as the pages show it, when it is not its key
    'attributes' => [
        'email' => 'email address',
    ],
];
