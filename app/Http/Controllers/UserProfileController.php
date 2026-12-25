<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Laravel\Jetstream\Http\Controllers\Inertia\UserProfileController as JetstreamUserProfileController;

/**
 * The profile page of Jetstream. A set-up of the second factor that the member leaves ends when the page loads again. After
 * a wrong code the page loads again too, and the set-up goes on: the member types the next code. Jetstream knows this load
 * by the code in the old input of the form. The session keeps no code (`dontFlash` in bootstrap/app.php), so the error of
 * the form tells it here.
 */
class UserProfileController extends JetstreamUserProfileController
{
    /**
     * @param  int  $currentTime
     */
    protected function neverFinishedConfirmingTwoFactorAuthentication(Request $request, $currentTime): bool
    {
        return ! self::codeWasRefused($request) && parent::neverFinishedConfirmingTwoFactorAuthentication($request, $currentTime);
    }

    /**
     * Whether the request before this one sent a code of the set-up, and got an error
     */
    private static function codeWasRefused(Request $request): bool
    {
        $errors = $request->session()->get('errors');

        return $errors instanceof ViewErrorBag && $errors->getBag(ConfirmTwoFactorAuthentication::ERROR_BAG)->has('code');
    }
}
