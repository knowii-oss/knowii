<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SecondFactorSettingsCode;
use App\Support\SecondFactorTries;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The code of the second factor that the settings of a second factor that is on ask for, beside the password (ADR 0078).
 * A code counts with every other place that checks a code (App\Support\SecondFactorTries): a wrong code counts for the account,
 * and a recovery code is used up.
 */
class SecondFactorCodeController extends Controller
{
    /**
     * Whether the session confirmed a code a short time ago, or needs none
     *
     * @throws AuthenticationException
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return response()->json(['confirmed' => SecondFactorSettingsCode::isConfirmed($request, $user)]);
    }

    /**
     * Confirm a code of the authenticator app, or a recovery code
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }
        $code = $request->input('code');
        if ($code !== null && (! is_string($code) || strlen($code) > 64)) {
            throw ValidationException::withMessages(['code' => __('The provided two factor authentication code was invalid.')]);
        }

        SecondFactorTries::validate($user, $code);
        SecondFactorSettingsCode::record($request, $user);

        return response()->json(['confirmed' => true]);
    }
}
