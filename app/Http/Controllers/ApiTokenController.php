<?php

namespace App\Http\Controllers;

use App\Constants;
use App\Models\User;
use App\Support\ActionProof;
use App\Support\PlainText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Response;
use Laravel\Jetstream\Http\Controllers\Inertia\ApiTokenController as JetstreamApiTokenController;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The API tokens page of Jetstream, with an expiry chosen by the member (#1267, ADR 0022): 30 days, 90 days (default),
 * 1 year or never. Sanctum refuses an expired token (expires_at).
 *
 * A change or a deletion of a token answers 404 for an id that is not a number, or that is not a token of the account. The
 * permissions of a new token are a list of texts, as for a change: any other value is a validation error.
 *
 * The creation and the change of a token ask for the proof of the sensitive actions of the account (the middleware
 * `action.proof` of their routes, ADR 0078) and have a limit per account; the deletion asks for nothing.
 */
class ApiTokenController extends JetstreamApiTokenController
{
    /**
     * The page lists each token with what it shows and what its forms send (the id of the route of Jetstream): never the
     * owner columns of the token. The tokens are read without becoming a relation of the account (ADR 0005)
     *
     * @return Response
     */
    public function index(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        // WARNING: aligned with the props of the page (Pages/API/Index.tsx, ApiToken)
        return Jetstream::inertia()->render($request, 'API/Index', [
            'tokens' => $user->tokens()->get()->map(static fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_ago' => $token->last_used_at?->diffForHumans(),
                'expires_at' => $token->expires_at,
                'created_at' => $token->created_at,
            ])->all(),
            'availablePermissions' => Jetstream::$permissions,
            'defaultPermissions' => Jetstream::$defaultPermissions,
            // The proof that the creation and the change of a token ask for (ADR 0078): a kind, a label and dates, no model
            'actionProof' => ActionProof::pageProp($request, $user),
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function store(Request $request)
    {
        // The name of a token is one line of plain text (ADR 0069)
        $input = $request->all();
        PlainText::clean($input, ['name']);
        /** @var array{name: string, expires_in?: string, permissions?: array<array-key, string>} $validated */
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'expires_in' => ['sometimes', 'string', Rule::in(Constants::API_TOKEN_EXPIRY_CHOICES)],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string'],
        ])->validate();

        $expiresIn = $validated['expires_in'] ?? Constants::API_TOKEN_DEFAULT_EXPIRY;
        $expiresAt = $expiresIn === 'never' ? null : now()->addDays((int) $expiresIn);

        /** @var User $user */
        $user = $request->user();
        $token = $user->createToken($validated['name'], Jetstream::validPermissions($validated['permissions'] ?? []), $expiresAt);

        return back()->with('flash', [
            'token' => explode('|', $token->plainTextToken, 2)[1],
        ]);
    }

    /**
     * @param  string  $tokenId
     * @return RedirectResponse
     */
    public function update(Request $request, $tokenId)
    {
        abort_unless(self::isTokenId($tokenId), 404);

        return parent::update($request, $tokenId);
    }

    /**
     * @param  string  $tokenId
     * @return RedirectResponse
     */
    public function destroy(Request $request, $tokenId)
    {
        abort_unless(self::isTokenId($tokenId), 404);

        /** @var User $user */
        $user = $request->user();
        $user->tokens()->where('id', $tokenId)->firstOrFail()->delete();

        return back(303);
    }

    /**
     * The id of a token is a whole number that fits its column: any other value is no token
     */
    private static function isTokenId(string $tokenId): bool
    {
        return ctype_digit($tokenId) && strlen($tokenId) <= 18;
    }
}
