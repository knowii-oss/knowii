<?php

namespace App\Providers;

use App\Actions\DeleteUser;
use App\Enums\KnowiiAccountDeletionProof;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\Inertia\OpenIdConnectController;
use App\Http\Controllers\OtherBrowserSessionsController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\UserProfileController;
use App\Http\Middleware\HideInstanceRoutes;
use App\Http\Middleware\ShareJetstreamData;
use App\Http\Resources\UserRecordingResource;
use App\Models\Event;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Support\AccountDeletion;
use App\Support\ActionProof;
use App\Support\InstanceAdministrators;
use App\Support\OidcEntitlements;
use App\Support\OpenIdConnect;
use App\Support\OwnedCommunities;
use App\Support\Pagination;
use App\Support\Rooms\OwnRecordings;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Jetstream\Http\Controllers\Inertia\ApiTokenController as JetstreamApiTokenController;
use Laravel\Jetstream\Http\Controllers\Inertia\OtherBrowserSessionsController as JetstreamOtherBrowserSessionsController;
use Laravel\Jetstream\Http\Controllers\Inertia\ProfilePhotoController as JetstreamProfilePhotoController;
use Laravel\Jetstream\Http\Controllers\Inertia\UserProfileController as JetstreamUserProfileController;
use Laravel\Jetstream\Http\Middleware\ShareInertiaData;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class JetstreamServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The API tokens page creates tokens with an expiry (#1267), and answers 404 for an id that is no token of the
        // account: the routes of Jetstream resolve our controller
        $this->app->bind(JetstreamApiTokenController::class, ApiTokenController::class);
        // "Sign out of other browsers" ends every other session of the account, whatever the session driver (ADR 0066),
        // and the browser forgets the pages that its history keeps
        $this->app->bind(JetstreamOtherBrowserSessionsController::class, OtherBrowserSessionsController::class);
        // The profile page keeps the set-up of the second factor open after a wrong code, with no code in the session
        $this->app->bind(JetstreamUserProfileController::class, UserProfileController::class);
        // The profile photos of Jetstream are off: their route answers 404
        $this->app->bind(JetstreamProfilePhotoController::class, ProfilePhotoController::class);
        // The account of the shared page data is an API resource (ADR 0005), never the model with its loaded relations
        $this->app->bind(ShareInertiaData::class, ShareJetstreamData::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePermissions();

        // On an address of the administrators of the instance (#1910), the token of another person is no token: it counts as not used
        Sanctum::authenticateAccessTokensUsing(static fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
            && (! HideInstanceRoutes::isInstanceAddress(request()) || InstanceAdministrators::has($token->tokenable instanceof User ? $token->tokenable : null)));

        Jetstream::deleteUsersUsing(DeleteUser::class);

        // The "Connected accounts" card of the profile settings (#1385, ADR 0045)
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withConnectedAccounts(...));
        // The deletion section: which proof the account needs, and the result of a new sign-in (#1521, ADR 0052)
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withAccountDeletion(...));
        // The communities that go with the account (#1910, ADR 0024)
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withOwnedCommunities(...));
        // The replays that the member decides about before the account goes (#1941, ADR 0104)
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withOwnReplays(...));
        // The recordings that the member said yes to, and the way out (#1941)
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withRecordings(...));
        // The profile form asks for the current password with a change of the email address when the account has one (#1706)
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withPasswordFlag(...));
        // The proof that the sensitive actions of the profile ask for (ADR 0078): a change of the address, the connected
        // accounts, "Sign out of other browsers"
        Jetstream::inertia()->whenRendering('Profile/Show', $this->withActionProof(...));
    }

    /**
     * The prop `actionProof` of the profile page (ADR 0078, App\Support\ActionProof::pageProp())
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>
     */
    final public function withActionProof(Request $request, array $data): array
    {
        $user = $request->user();

        return $user instanceof User ? [...$data, 'actionProof' => ActionProof::pageProp($request, $user)] : $data;
    }

    /**
     * The prop `accountDeletion` of the profile page (#1521, ADR 0052): the proof that the deletion needs (`password`,
     * `sign_in` or `unavailable`), the label of the provider, until when a recorded proof holds, whether the account has
     * two-factor authentication, and for one request the result of a proof (`status`: the time until which it holds, or
     * `error`) with the choice of the box "Also delete my posts, comments and messages" and the answer about the replays that went
     * with it.
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>
     */
    final public function withAccountDeletion(Request $request, array $data): array
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $data;
        }

        $session = $request->hasSession() ? $request->session() : null;
        $status = $session?->get(OpenIdConnectController::FLASH_DELETION_STATUS);
        $error = $session?->get(OpenIdConnectController::FLASH_DELETION_ERROR);
        $deleteContent = $session?->get(OpenIdConnectController::FLASH_DELETE_CONTENT);
        $replays = $session?->get(OpenIdConnectController::FLASH_REPLAYS);
        $proof = AccountDeletion::proofOf($user);

        $data['accountDeletion'] = [
            'proof' => $proof->value,
            'label' => OpenIdConnect::enabled() ? OpenIdConnect::label() : null,
            'confirmed_until' => $proof === KnowiiAccountDeletionProof::SignIn ? AccountDeletion::confirmedUntil($user)?->toIso8601String() : null,
            'two_factor' => $user->hasEnabledTwoFactorAuthentication(),
            'status' => is_string($status) ? $status : null,
            'error' => is_string($error) ? $error : null,
            'delete_content' => is_bool($deleteContent) ? $deleteContent : null,
            'replays' => is_string($replays) ? $replays : null,
        ];

        return $data;
    }

    /**
     * The prop `ownedCommunities` of the profile page (#1910, ADR 0024): the shared communities that go with the account, with the number
     * of members of each one, and the member who can still say yes to become its owner
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>
     */
    final public function withOwnedCommunities(Request $request, array $data): array
    {
        $user = $request->user();

        return $user instanceof User ? [...$data, 'ownedCommunities' => OwnedCommunities::listOf($user)] : $data;
    }

    /**
     * The prop `ownReplays` of the profile page (#1941, ADR 0104): the replays that show the member, with what "Take me out" does with each one,
     * for the question before the account goes. Empty for a member who is in none: a page that is open takes the older ones away. And
     * `openReplayRequests`: how many of their requests about a replay have no answer yet, and go with the account
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|int|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null|list<array<string, scalar|\DateTimeInterface|array<string, string>|null>>>
     */
    final public function withOwnReplays(Request $request, array $data): array
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $data;
        }
        $data['openReplayRequests'] = ReplayRequest::query()->where('user_id', $user->id)->whereNull('answered_at')->count();
        $films = OwnRecordings::filmsWith($user);
        if ($films->isEmpty()) {
            return [...$data, 'ownReplays' => []];
        }
        $events = Event::query()->whereIn('id', $films->pluck('event_id'))->orderByDesc('starts_at')->orderByDesc('id')->get();
        /** @var list<array<string, scalar|\DateTimeInterface|array<string, string>|null>> $own */
        $own = UserRecordingResource::collection(OwnRecordings::load($user, $events))->resolve($request);

        return [...$data, 'ownReplays' => $own];
    }

    /**
     * The prop `recordings` of the profile page (#1941, ADR 0104): the first page of `GET user/recordings`. Absent for a member who never said yes
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null|array{items: list<array<string, scalar|\DateTimeInterface|array<string, string>|null>>, pagination: array<string, int|null>}>
     */
    final public function withRecordings(Request $request, array $data): array
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $data;
        }
        $page = (new Pagination(OwnRecordings::PER_PAGE, 0))->apply(OwnRecordings::query($user));
        /** @var list<array<string, scalar|\DateTimeInterface|array<string, string>|null>> $items */
        $items = UserRecordingResource::collection(OwnRecordings::load($user, $page['items']))->resolve($request);

        return $items === [] ? $data : [...$data, 'recordings' => ['items' => $items, 'pagination' => $page['metadata']['pagination']]];
    }

    /**
     * The prop `accountHasPassword` of the profile page, with or without a provider: the profile form asks for the current
     * password with a change of the email address when the account has one (#1706, ADR 0058)
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>
     */
    final public function withPasswordFlag(Request $request, array $data): array
    {
        $user = $request->user();

        return $user instanceof User ? [...$data, 'accountHasPassword' => $user->hasPassword()] : $data;
    }

    /**
     * The props of the profile page, and when the instance has a provider the provider accounts of the member
     * (`connectedAccounts`: the label and the dates, never the subject) and whether the account has a password to sign
     * in with (`hasPassword`). Without a provider the props are absent and the page shows no card. With the entitlements
     * feature (#1386) the member also gets `entitlements`: the keys that the provider reported and the date of the check.
     *
     * @param  array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>  $data
     * @return array<string, bool|string|array<array-key, scalar|array<array-key, scalar|null>|null>|null>
     */
    final public function withConnectedAccounts(Request $request, array $data): array
    {
        $user = $request->user();
        if (! OpenIdConnect::enabled() || ! $user instanceof User) {
            return $data;
        }

        $identities = [];
        foreach ($user->identities()->orderBy('linked_at')->get() as $identity) {
            $identities[] = [
                'cuid' => $identity->cuid,
                'issuer' => $identity->issuer,
                'label' => OpenIdConnect::labelFor($identity->issuer),
                'current' => $identity->issuer === OpenIdConnect::issuer(),
                'linked_at' => $identity->linked_at->toIso8601String(),
                'last_used_at' => $identity->last_used_at?->toIso8601String(),
            ];
        }

        $data = [...$data, 'connectedAccounts' => $identities, 'hasPassword' => $user->hasPassword()];

        // "What your account gives access to" (#1386, ADR 0047): the keys and the date of the last check, for a member who
        // connected the provider account, when the instance reads entitlements. Absent otherwise
        if (OidcEntitlements::enabled()) {
            $issuer = OpenIdConnect::issuer() ?? '';
            $current = $user->identities()->where('issuer', $issuer)->first();
            if ($current !== null) {
                $data['entitlements'] = [
                    'keys' => $user->entitlements()->where('issuer', $issuer)->orderBy('key')->get()->map(static fn (UserEntitlement $entitlement): string => $entitlement->key)->values()->all(),
                    'checked_at' => $current->entitlements_checked_at?->toIso8601String(),
                ];
            }
        }

        return $data;
    }

    /**
     * Configure the roles and permissions that are available within the application.
     */
    protected function configurePermissions(): void
    {

        // The abilities of API tokens (ADR 0022, #689): read and write per area, and resources:create for the browser
        // extension (ADR 0018). Every API route names the abilities that it needs (routes/api.php).
        // WARNING: MUST remain aligned with API_TOKEN_PERMISSIONS (jetstream-inertia.intf.ts) and documentation/api/README.md
        $allPermissions = [
            'user:read',
            'user:write',
            // Deletes the own account (#1492, ADR 0043): never in the default set, it cannot be undone
            'account:delete',
            'communities:read',
            'communities:write',
            // Deletes a community that the member owns (ADR 0022, ADR 0035): never in the default set, it cannot be undone
            'communities:delete',
            'posts:read',
            'posts:write',
            'chat:read',
            'chat:write',
            // Direct messages (#1186, ADR 0028): never in the default set of a new token, they are private
            'messages:read',
            'messages:write',
            // Notifications (#1474, ADR 0042): never in the default set, they tell who writes to the member
            'notifications:read',
            'notifications:write',
            // Connected provider accounts (#1385, ADR 0045): never in the default set, they link the account to another service
            'identities:read',
            'identities:write',
            // The entitlement keys that the sign-in provider reports (#1386, ADR 0047): never in the default set, they say what the member bought
            'entitlements:read',
            'pages:read',
            'pages:write',
            'resources:read',
            'resources:write',
            'resources:create',
            // Events of events spaces (#1513, ADR 0053): reading is in the default set, writing is not
            'events:read',
            'events:write',
            // The live rooms (#1931, ADR 0092): never in the default set. The first one brings the member in a room, by name, for
            // everybody there to see; the second one acts on the people who are there. Neither holds the other
            'rooms:join',
            'rooms:run',
            // The answers of members to the events that the member hosts or manages (#1515, ADR 0053): never in the default
            // set, they are personal data of other members. A member reads and sets their own answer with events:read and
            // events:write
            'event-answers:read',
            // Programs (#1861, ADR 0085): reading is in the default set, writing is not. Each step follows the reading rule of
            // its target
            'programs:read',
            'programs:write',
            // Access groups (#1241, ADR 0025): a sync token from another system needs groups:write only
            'groups:read',
            'groups:write',
            // Member tags (#1389, ADR 0060): never in the default set, a token that syncs tags must not manage paid groups
            'member-tags:read',
            'member-tags:write',
            // Invitations from a file (#1390, ADR 0061): never in the default set, the rows hold the addresses of people who
            // are not members. A single invitation keeps communities:read and communities:write
            'invitations:read',
            'invitations:write',
            // Invite links (#1391, ADR 0062): never in the default set, a link opens the community to anyone who holds it
            'invite-links:read',
            'invite-links:write',
            // Reports of content (#1394, ADR 0081): never in the default set, a token that reads posts does not report in the name
            // of the member
            'reports:read',
            'reports:write',
            // The queue of the team (#1394): never in the default set, a case holds the names of the people who reported and
            // the content of other members. moderation:write is for the decision on a case
            'moderation:read',
            'moderation:write',
            // The administrators of the instance (#1910, ADR 0090): read, give and end the plans of a community. Never in the default
            // set, and offered to an administrator of an instance with plans only (ApiTokenController). The routes check the person
            // first, whatever the token can do
            ...InstanceAdministrators::ABILITIES,
        ];

        Jetstream::permissions($allPermissions);

        // A new token can read, nothing more, until the member chooses more (least privilege)
        Jetstream::defaultApiTokenPermissions(['user:read', 'communities:read', 'posts:read', 'chat:read', 'pages:read', 'resources:read', 'events:read', 'programs:read']);

        // TODO define the exact admin permissions
        Jetstream::role('admin', 'Administrator', $allPermissions)->description('Administrator users can perform any action.');
    }
}
