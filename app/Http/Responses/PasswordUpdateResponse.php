<?php

namespace App\Http\Responses;

use App\Actions\Fortify\UpdateUserPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\PasswordUpdateResponse as PasswordUpdateResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer of a change of the password (ADR 0078): as the answer of Fortify, with the number of API tokens that the change
 * removed. JSON: `removed_api_tokens`. A form: the flash value `flash.removed_api_tokens` of the page (Jetstream shares it)
 */
class PasswordUpdateResponse implements PasswordUpdateResponseContract
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $removed = $request->attributes->get(UpdateUserPassword::REMOVED_TOKENS_ATTRIBUTE);
        $removed = is_int($removed) ? $removed : 0;

        return $request->wantsJson()
            ? new JsonResponse(['removed_api_tokens' => $removed], 200)
            : back()->with('status', Fortify::PASSWORD_UPDATED)->with('flash', ['removed_api_tokens' => $removed]);
    }
}
