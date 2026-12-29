<?php

namespace App\Http\Controllers;

use App\Constants;
use App\Models\User;
use App\Support\ActionProof;
use App\Support\FeatureParts;
use App\Support\InstanceAdministrators;
use App\Support\PlainText;
use App\Support\Rooms\RoomPlaces;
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
 *
 * The abilities of a feature that this instance does not have are not offered (#1908, ADR 0087), and the ones of the administrators of
 * the instance are offered to them only (#1910). A token that has one keeps it: the page shows it, and its owner can take it away.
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

        /** @var list<string> $permissions */
        $permissions = Jetstream::$permissions;
        /** @var list<string> $defaults */
        $defaults = Jetstream::$defaultPermissions;

        $tokens = $user->tokens()->get();

        // WARNING: aligned with the props of the page (Pages/API/Index.tsx, ApiToken)
        return Jetstream::inertia()->render($request, 'API/Index', [
            'tokens' => $tokens->map(static fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_ago' => $token->last_used_at?->diffForHumans(),
                'expires_at' => $token->expires_at,
                'created_at' => $token->created_at,
            ])->all(),
            'availablePermissions' => self::offered($user, $permissions),
            'defaultPermissions' => self::offered($user, $defaults),
            // A token that has one of these shows it as "Off on this instance". Nobody reads of an ability of the administrators
            // whose tokens have none
            'offPermissions' => array_values(array_filter(
                self::refused($user),
                static fn (string $ability): bool => ! in_array($ability, InstanceAdministrators::ABILITIES, true)
                    || $tokens->contains(static fn (PersonalAccessToken $token): bool => in_array($ability, $token->abilities ?? [], true)),
            )),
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
        /** @var list<string> $wanted */
        $wanted = Jetstream::validPermissions($validated['permissions'] ?? []);
        $token = $user->createToken($validated['name'], self::offered($user, $wanted), $expiresAt);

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

        /** @var array{permissions?: array<array-key, string>} $validated */
        $validated = $request->validate(['permissions' => ['array'], 'permissions.*' => ['string']]);

        /** @var User $user */
        $user = $request->user();
        $token = $user->tokens()->where('id', $tokenId)->firstOrFail();
        /** @var list<string> $held */
        $held = $token->abilities ?? [];
        /** @var list<string> $wanted */
        $wanted = Jetstream::validPermissions($validated['permissions'] ?? []);
        // An ability that is not offered stays when the token has it and the owner did not take it away. Nobody adds one
        $refused = array_diff(self::refused($user), $held);
        $token->forceFill([
            'abilities' => array_values(array_diff($wanted, $refused)),
        ])->save();
        // A place in a live room ends with the token that asked for it (#1931, ADR 0093)
        RoomPlaces::checkAll();

        return back(303);
    }

    /**
     * The abilities that this account cannot put on a token: of a feature that this instance does not have, and of the administrators
     *
     * @return list<string>
     */
    private static function refused(User $user): array
    {
        return array_values(array_unique([...FeatureParts::abilitiesOff(), ...InstanceAdministrators::abilitiesRefusedTo($user)]));
    }

    /**
     * @param  array<array-key, string>  $abilities
     * @return list<string>
     */
    private static function offered(User $user, array $abilities): array
    {
        return array_values(array_diff($abilities, self::refused($user)));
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
        // A place in a live room ends with the token that asked for it (#1931, ADR 0093)
        RoomPlaces::checkAll();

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
