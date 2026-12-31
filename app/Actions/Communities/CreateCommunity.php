<?php

namespace App\Actions\Communities;

use App\Constants;
use App\Contracts\Communities\CreatesCommunities;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Exceptions\PlanRefusalException;
use App\Exceptions\TechnicalException;
use App\Models\Community;
use App\Models\User;
use App\Rules\AvailableCommunityName;
use App\Support\CommunityPlan;
use App\Support\LegalPages;
use App\Support\OwnedCommunities;
use App\Support\PersonalCommunities;
use App\Support\PlainText;
use App\Support\PlanGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateCommunity implements CreatesCommunities
{
    /**
     * Validate and create a new community for the given user. The request can say who joins a shared one: by invitation (the default) or
     * open. Where the first plan has no private communities (#1910), it has to say that the new one is public and open.
     *
     * @throws PlanRefusalException
     * @throws TechnicalException
     * @throws AuthorizationException
     * @throws ValidationException
     */
    final public function create(User $user, array $input): Community
    {
        Gate::forUser($user)->authorize('create', new Community);
        Log::info('Processing request to create a new community');

        Log::debug('Validating the input');

        PlainText::clean($input, ['name'], ['description']);
        $validator = Validator::make($input, [
            // WARNING: Those validation rules must match those in the community creation form in Dashboard.tsx and those in UpdateCommunityName.php
            // The fields MUST also match the ones listed in CommunityApiController
            'name' => ['required', 'string', 'min:'.Constants::MIN_LENGTH_COMMUNITY_NAME, 'max:'.Constants::MAX_LENGTH_COMMUNITY_NAME, 'regex:'.Constants::ALLOWED_COMMUNITY_NAME_CHARACTERS_REGEX],
            // Nullable allows empty strings to be passed in
            // Note that the CommunityResource transforms null to an empty string
            // Reference: https://laravel.com/docs/11.x/validation#a-note-on-optional-fields
            'description' => ['nullable', 'string', 'max:'.Constants::MAX_LENGTH_COMMUNITY_DESCRIPTION],
            'visibility' => ['required', Rule::enum(KnowiiCommunityVisibility::class)],
            'join_policy' => ['sometimes', 'required', Rule::enum(KnowiiCommunityJoinPolicy::class)],
        ]);

        // A shared community needs a name that no other shared community has (ADR 0033, #1136). The reserved names
        // hold for every community, a personal one too (ADR 0036): its address comes from its name
        $personal = static fn (Fluent $input): bool => $input->get('visibility') === KnowiiCommunityVisibility::Personal->value;
        $validator->sometimes('name', [new AvailableCommunityName(null, $user)], static fn (Fluent $input): bool => ! $personal($input));
        $validator->sometimes('name', [new AvailableCommunityName(null, $user, false)], $personal);

        $validator->validate();

        /** @var array{name: string, description?: string|null, visibility: string, join_policy?: string} $input */
        $input = $validator->validated();

        Log::debug('Input validated');

        Log::debug('Saving the new community');

        $communityName = $input['name'];
        // The owner of a shared community accepts the DPA in the create dialog: Knowii records the date and the version
        // of the text (#1353). A personal community holds nobody else's data: nothing to accept. An instance without the
        // text of the agreement shows none in the dialog (#1653): the community is created, and no agreement is recorded
        $shared = $input['visibility'] !== KnowiiCommunityVisibility::Personal->value;
        $acceptsDpa = $shared && LegalPages::exists('dpa');
        if ($shared) {
            PlanGate::forNewCommunity($input['visibility'], $input['join_policy'] ?? null);
        } elseif (isset($input['join_policy'])) {
            throw ValidationException::withMessages(['join_policy' => PersonalCommunities::NO_JOINS]);
        }

        return DB::transaction(static function () use ($user, $input, $communityName, $shared, $acceptsDpa): Community {
            // The most shared communities that one account owns (ADR 0077). The row of the account is locked, so that two
            // creates at the same moment count one after the other
            if ($shared) {
                User::query()->whereKey($user->id)->lockForUpdate()->value('id');
                $limit = OwnedCommunities::messageFor($user);
                if ($limit !== null) {
                    throw ValidationException::withMessages(['visibility' => $limit]);
                }
            }

            try {
                $retVal = $user->ownedCommunities()->create([
                    'name' => $communityName,
                    // Slug is generated automatically
                    'description' => $input['description'] ?? null,
                    'visibility' => $input['visibility'],
                    'join_policy' => $input['join_policy'] ?? KnowiiCommunityJoinPolicy::Invitation->value,
                    'dpa_accepted_at' => $acceptsDpa ? now() : null,
                    'dpa_version' => $acceptsDpa ? LegalPages::updated('dpa') : null,
                ]);
                CommunityPlan::start($retVal);

                Log::info('New community created successfully', ['community' => $retVal->cuid]);

                return $retVal;
            } catch (\Exception $e) {
                // Another community took the name after the rule above read it
                if ($shared && $e instanceof UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['name' => AvailableCommunityName::MESSAGE]);
                }
                Log::warning('Failed to create the community', ['exception' => $e]);
                throw new TechnicalException('We could not create the community', null, $e);
            }
        });
    }
}
