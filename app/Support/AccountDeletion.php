<?php

namespace App\Support;

use App\Enums\KnowiiAccountDeletionProof;
use App\Enums\KnowiiReplaysOfAccount;
use App\Models\Replay;
use App\Models\User;
use App\Support\Rooms\OwnRecordings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;

/**
 * Which proof the deletion of an account needs, and whether the proof of a new sign-in holds now (#1521, ADR 0052). The
 * proof is recorded by ConfirmAccountDeletion and used by DeleteUser::deleteAfterSignIn. Also the check of the code of
 * two-factor authentication of a deletion, for the page and for the API.
 *
 * 1. An account with a usable password: the password (nothing changes).
 * 2. No password, a connected account of the provider of the instance, and the provider configured: a new sign-in at the
 *    provider, recorded on the account (users.deletion_signed_in_at), so that a web session and an API token read it.
 * 3. No password and no way to make the proof: a refusal that tells the member to write to the operator of the site.
 */
final class AccountDeletion
{
    /**
     * The anchor of the deletion section on the profile page
     */
    public const string SECTION_ANCHOR = 'delete-account';

    public const string UNAVAILABLE_MESSAGE = 'This account has no password and no connected sign-in account, so it cannot confirm its deletion here. Write to the operator of this site to have it deleted.';

    /**
     * What the person decides, beside the proof
     */
    public const array CHOICES = ['delete_content', 'communities', 'replays', 'replay_events'];

    public const int MAX_REPLAYS = 10000;

    public const string REPLAYS_NOT_ANSWERED = 'You are in a replay. Choose first: take yourself out, or stay in it. Nothing was deleted.';

    public const string OTHER_REPLAYS = 'You are in another replay now. Read the list again and choose. Nothing was deleted.';

    public const string OTHER_COMMUNITIES = 'You own another community now, and it goes with your account too. Read the list again.';

    /**
     * @return array<string, list<string|Enum>>
     */
    public static function rulesOfChoices(): array
    {
        return [
            'delete_content' => ['sometimes', 'boolean'],
            'communities' => ['sometimes', 'array', 'max:1000'],
            'communities.*' => ['string', 'max:64'],
            'replays' => ['sometimes', 'nullable', Rule::enum(KnowiiReplaysOfAccount::class)],
            'replay_events' => ['sometimes', 'array', 'max:'.self::MAX_REPLAYS],
            'replay_events.*' => ['string', 'max:64'],
        ];
    }

    /**
     * A person who is in a replay says first what happens with it (#1941, ADR 0104): after the deletion nobody can take them out. No answer
     * is a refusal, whoever asks for the deletion: each of the two choices is for good, so none is made for them. `$read` holds the
     * cuids of the events that they read about: a replay that came since is a reason to ask again. Asked twice, as `checkCommunities`: a film
     * that is stored takes the lock of the account first.
     *
     * @param  ?array<array-key, string>  $read
     *
     * @throws ValidationException
     */
    public static function checkReplays(User $user, ?string $answer, ?array $read): void
    {
        $films = OwnRecordings::filmsWith($user);
        $refusal = match (true) {
            $films->isEmpty() => null,
            $answer === null => self::REPLAYS_NOT_ANSWERED,
            $read !== null && self::hasOtherThan($films, $read) => self::OTHER_REPLAYS,
            default => null,
        };
        if ($refusal !== null) {
            Log::warning('Account deletion refused', ['reason' => $answer === null ? 'replays_not_answered' : 'other_replays', 'user' => $user->cuid]);
            throw ValidationException::withMessages(['replays' => $refusal]);
        }
    }

    /**
     * Whether the person is in a replay that is not one of these events
     *
     * @param  array<array-key, string>  $read
     */
    public static function isInOtherReplays(User $user, array $read): bool
    {
        return self::hasOtherThan(OwnRecordings::filmsWith($user), $read);
    }

    /**
     * @param  Collection<int, Replay>  $films
     * @param  array<array-key, string>  $read
     */
    private static function hasOtherThan(Collection $films, array $read): bool
    {
        return $films->contains(static fn (Replay $film): bool => ! in_array($film->event->cuid, $read, true));
    }

    /**
     * The person read which shared communities go with the account (#1910, ADR 0024). `$read` holds their cuids: a community that is not in
     * it came since, for example after a yes, and nothing is deleted before the person reads it. Without a list, nothing is compared.
     *
     * Asked before the code of two-factor authentication, so a refusal uses no recovery code, and again with the row of the account locked: a
     * new owner takes that lock first, so no community comes after it.
     *
     * @param  ?array<array-key, string>  $read
     *
     * @throws ValidationException
     */
    public static function checkCommunities(User $user, ?array $read): void
    {
        if ($read !== null && OwnedCommunities::hasOtherThan($user, $read)) {
            Log::warning('Account deletion refused', ['reason' => 'other_communities', 'user' => $user->cuid]);
            throw ValidationException::withMessages(['communities' => self::OTHER_COMMUNITIES]);
        }
    }

    /**
     * The code of two-factor authentication, when it is on, for every account: with a password or with the proof of a
     * new sign-in, on the page and on the API. The password, or the proof of the sign-in, is checked before it. The wrong
     * codes count per account with every other place that checks a code (App\Support\SecondFactorTries).
     *
     * @throws ValidationException
     */
    public static function checkSecondFactor(User $user, ?string $code): void
    {
        SecondFactorTries::validate($user, $code, onWrongCode: static function () use ($user): void {
            Log::warning('Account deletion refused', ['reason' => 'wrong_code', 'user' => $user->cuid]);
        });
    }

    public static function proofOf(User $user): KnowiiAccountDeletionProof
    {
        if ($user->hasPassword()) {
            return KnowiiAccountDeletionProof::Password;
        }

        $issuer = OpenIdConnect::issuer();
        if (OpenIdConnect::enabled() && $issuer !== null && $user->identities()->where('issuer', $issuer)->exists()) {
            return KnowiiAccountDeletionProof::SignIn;
        }

        return KnowiiAccountDeletionProof::Unavailable;
    }

    /**
     * Until when the recorded proof holds: the time of the sign-in plus services.oidc.fresh_sign_in_seconds. Null when
     * there is no proof, or when it expired. Only an account without a password uses a proof.
     */
    public static function confirmedUntil(User $user): ?CarbonImmutable
    {
        $signedInAt = $user->deletion_signed_in_at;
        if ($signedInAt === null || $user->hasPassword()) {
            return null;
        }

        $until = CarbonImmutable::instance($signedInAt)->addSeconds(OpenIdConnect::freshSignInSeconds());

        return $until->isFuture() ? $until : null;
    }

    /**
     * The address of the page where the member makes the proof: the deletion section of the profile settings
     */
    public static function pageUrl(): string
    {
        return route('profile.show').'#'.self::SECTION_ANCHOR;
    }

    /**
     * The answer of the API to an account of case 2 without a valid proof: what to do, and where
     */
    public static function signInNeededMessage(): string
    {
        return sprintf(
            'A new sign-in is needed to delete this account. Open %s, choose "Confirm with %s", then send this request again within %s.',
            self::pageUrl(),
            OpenIdConnect::label(),
            self::duration(OpenIdConnect::freshSignInSeconds()),
        );
    }

    /**
     * The answer of the web deletion to an account of case 2 without a valid proof
     */
    public static function webSignInNeededMessage(): string
    {
        return sprintf(
            'Confirm with %s first. Then you can delete your account for %s.',
            OpenIdConnect::label(),
            self::duration(OpenIdConnect::freshSignInSeconds()),
        );
    }

    /**
     * "5 minutes", "1 minute", "90 seconds"
     */
    public static function duration(int $seconds): string
    {
        if ($seconds % 60 === 0) {
            $minutes = intdiv($seconds, 60);

            return $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return $seconds.' seconds';
    }
}
