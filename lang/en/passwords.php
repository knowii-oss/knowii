<?php

use App\Http\Responses\FailedPasswordResetResponse;

/*
 * The words of the password reset. The form that asks for the link has its own answer, the same for every address
 * (App\Http\Responses\PasswordResetLinkRequestResponse).
 */
return [
    'reset' => 'Your new password is saved. Sign in with it.',

    // One answer for every link that does not work and for every address
    'token' => FailedPasswordResetResponse::MESSAGE,
    'user' => FailedPasswordResetResponse::MESSAGE,
];
