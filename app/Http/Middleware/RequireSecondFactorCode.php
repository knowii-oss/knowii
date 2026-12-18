<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SecondFactorSettingsCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings of a second factor that is on ask for a code of the second factor, beside the confirmation of the password
 * (ADR 0078, App\Support\SecondFactorSettingsCode). A session with the password alone reads none of them: a request that
 * expects JSON gets 423, a form gets the error of the field `code`.
 */
class RequireSecondFactorCode
{
    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || SecondFactorSettingsCode::isConfirmed($request, $user)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => SecondFactorSettingsCode::NEEDED_MESSAGE], Response::HTTP_LOCKED);
        }

        throw ValidationException::withMessages(['code' => SecondFactorSettingsCode::NEEDED_MESSAGE]);
    }
}
