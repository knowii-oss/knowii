<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ActionProof;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The state of the proof of the sensitive actions of the session (ADR 0078): the kind of proof of the account and until when
 * the proof of this session holds. The page asks it when its dialog opens and when its tab gets the focus again: a sign-in
 * link opened in another tab proves the session of both tabs
 */
class ActionProofController extends Controller
{
    /**
     * @throws AuthenticationException
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return response()->json([
            'kind' => ActionProof::kindOf($user),
            'proved_until' => ActionProof::provedUntil($request, $user)?->toIso8601String(),
        ]);
    }
}
