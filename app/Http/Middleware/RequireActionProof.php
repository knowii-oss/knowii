<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Support\ActionProof;
use App\Support\RequestCredential;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A sensitive action of an account asks for a proof (ADR 0078, App\Support\ActionProof): the password confirmed a short time
 * ago, or a new sign-in recorded in the session for an account without a password.
 *
 * 1. A session with the proof goes on.
 * 2. An API token of an account with a password goes on: the ability of the route decides. An API token of an account
 *    without a password is refused with a business error (422) that sends the member to the page: a new sign-in needs a
 *    browser.
 * 3. A session without the proof:
 *    1. On the API: a business error (422) that says which proof, with the address of the page (`metadata.proof_url`).
 *    2. A request that expects JSON: 423, as the confirmation of the password of the framework, with the words of the proof.
 *    3. A page of an account with a password: the page that confirms the password, then back (as `password.confirm`).
 *    4. A page of an account without a password: back, with the words of the proof as the error `proof`.
 */
class RequireActionProof
{
    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws BusinessException
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if (RequestCredential::isToken($user)) {
            if ($user->hasPassword()) {
                return $next($request);
            }

            throw new BusinessException(ActionProof::tokenRefusedMessage(), 0, null, ['proof' => [ActionProof::tokenRefusedMessage()]], ['proof_url' => ActionProof::pageUrl()]);
        }

        if (ActionProof::isProved($request, $user)) {
            return $next($request);
        }

        $message = ActionProof::neededMessage($user);
        if ($request->is('api/*')) {
            throw new BusinessException($message, 0, null, ['proof' => [$message]], ['proof_url' => ActionProof::pageUrl(), 'proof' => ActionProof::kindOf($user)]);
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'proof' => ActionProof::kindOf($user)], Response::HTTP_LOCKED);
        }
        if (ActionProof::kindOf($user) === ActionProof::PASSWORD) {
            return redirect()->guest(route('password.confirm'));
        }

        throw ValidationException::withMessages(['proof' => $message]);
    }
}
