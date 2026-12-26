<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmPassword;
use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Fortify\EnableTwoFactorAuthentication;
use App\Actions\Fortify\GenerateNewRecoveryCodes;
use App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Constants;
use App\Http\Controllers\Inertia\NewPasswordController;
use App\Http\Controllers\Inertia\PasswordResetLinkController;
use App\Http\Controllers\Inertia\RegisteredUserController;
use App\Http\Controllers\Inertia\TwoFactorAuthenticatedSessionController;
use App\Http\Requests\TwoFactorLoginRequest;
use App\Http\Responses\FailedPasswordResetResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasswordUpdateResponse;
use App\Http\Responses\TwoFactorLoginResponse;
use App\Http\Responses\VerifyEmailResponse;
use App\Models\User;
use App\Support\EndedSession;
use App\Support\Landing;
use App\Support\OpenIdConnect;
use App\Support\Turnstile;
use App\Support\TwoFactorAuthenticationProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Actions\ConfirmPassword as FortifyConfirmPassword;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes as FortifyGenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\PasswordUpdateResponse as PasswordUpdateResponseContract;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TwoFactorAuthenticationProviderContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\VerifyEmailResponse as VerifyEmailResponseContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController as FortifyNewPasswordController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController as FortifyRegisteredUserController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController as FortifyTwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest as FortifyTwoFactorLoginRequest;
use PragmaRX\Google2FA\Google2FA;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The link of the address check lands on the page of a community that it carries (#1612, ADR 0057)
        $this->app->singleton(VerifyEmailResponseContract::class, VerifyEmailResponse::class);
        // After the code of the second factor, a sign-in link lands on the page that it carries (#1612, ADR 0057)
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);
        // After the sign-out, the browser forgets the pages of the member that its history keeps
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        // The answer of a change of the password says how many API tokens went with the password of before (ADR 0078)
        $this->app->singleton(PasswordUpdateResponseContract::class, PasswordUpdateResponse::class);
        // The password reset form gives the same answer for every address, and the broker runs in a queued job
        // (documentation/architecture/backend.md)
        $this->app->bind(FortifyPasswordResetLinkController::class, PasswordResetLinkController::class);
        // The page of the reset gives the same answer for every link that does not work, does the same work for every
        // address, and has the limiter `password-update` (App\Support\PasswordResetBroker)
        $this->app->bind(FortifyNewPasswordController::class, NewPasswordController::class);
        $this->app->singleton(FailedPasswordResetResponseContract::class, FailedPasswordResetResponse::class);
        // The sign-up form gives the same answer for every address: it queues one job, and the account is made when the link
        // of its mail is opened (ADR 0065)
        $this->app->bind(FortifyRegisteredUserController::class, RegisteredUserController::class);
        // A sign-in takes the same time for an address with and without an account: the first step of every password
        // sign-in checks a dummy hash when there is no hash to compare (documentation/architecture/backend.md)
        $this->app->scoped(RedirectsIfTwoFactorAuthenticatable::class, RedirectIfTwoFactorAuthenticatable::class);
        // A challenge of the second factor for an account that has none any more ends on the sign-in page (ADR 0059)
        $this->app->bind(FortifyTwoFactorLoginRequest::class, TwoFactorLoginRequest::class);
        // The codes of the challenge count per account, with every other place that checks a code (App\Support\
        // SecondFactorTries). The challenge has no other limiter (config `fortify.limiters.two-factor` is null): the page
        // shows the words of the tries of the account
        $this->app->bind(FortifyTwoFactorAuthenticatedSessionController::class, TwoFactorAuthenticatedSessionController::class);
        // An account whose address was never verified cannot turn the second factor on (ADR 0059): "Enable", new recovery
        // codes and the confirmation are refused
        $this->app->bind(FortifyEnableTwoFactorAuthentication::class, EnableTwoFactorAuthentication::class);
        $this->app->bind(FortifyGenerateNewRecoveryCodes::class, GenerateNewRecoveryCodes::class);
        $this->app->bind(FortifyConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthentication::class);
        // The second factor signs out the other devices of the account when it is confirmed (above), turned off, or when
        // its recovery codes are made again (ADR 0066)
        $this->app->bind(FortifyDisableTwoFactorAuthentication::class, DisableTwoFactorAuthentication::class);
        // Every place that asks for the current password counts the wrong passwords for what signed the request in
        // (App\Support\PasswordTries): the confirmation of the password, "Sign out of other browsers" and the deletion
        // of the account call this action
        $this->app->bind(FortifyConfirmPassword::class, ConfirmPassword::class);
        // Every check of a code of the authenticator app refuses the code when the cache of the last code that passed fails
        // (App\Support\TwoFactorAuthenticationProvider): a code passes once
        $this->app->singleton(TwoFactorAuthenticationProviderContract::class, static fn (Application $app): TwoFactorAuthenticationProvider => new TwoFactorAuthenticationProvider(
            $app->make(Google2FA::class),
            $app->make(CacheRepository::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);

        // The sign-up page shows the Turnstile widget when the instance has its keys (#737), and the answer of the form.
        // Replaces the view of Jetstream, which boots before this provider
        Fortify::registerView(fn (Request $request) => Inertia::render('Auth/Register', [
            'turnstileSiteKey' => Turnstile::siteKey(),
            // "Check your inbox" after the form, in the place of the form (ADR 0065)
            'status' => session('status'),
            'opensProgram' => Landing::waitsForProgram($request),
        ]));
        // The sign-in page: `?provider=1` goes straight to the OpenID Connect provider when the instance has one (#1385).
        // Replaces the view of Jetstream. The page gets the provider (button, error) from the shared props
        Fortify::loginView(function (Request $request) {
            if (OpenIdConnect::enabled() && $request->boolean('provider')) {
                return redirect()->route('oidc.redirect');
            }

            return Inertia::render('Auth/Login', [
                'canResetPassword' => Route::has('password.request'),
                'status' => session('status'),
                // The words of a session that the server ended, for one request: the page shows them as a warning
                'warning' => session(EndedSession::WARNING_KEY),
                // The person comes from a link to a program (#1883): the page says it, and names nothing
                'opensProgram' => Landing::waitsForProgram($request),
            ]);
        });
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        RateLimiter::for('login', function (Request $request) {
            $username = $request->input(Fortify::username());

            if (! is_string($username)) {
                $username = '';
            }

            $username = Str::lower($username);

            $throttleKey = Str::transliterate($username.'|'.$request->ip());

            // Per address and IP address, and per IP address alone for any addresses (the web and the API sign-in)
            return [
                Limit::perMinute(5)->by($throttleKey),
                Limit::perMinute(Constants::SIGN_INS_PER_IP_PER_MINUTE)->by('login-ip|'.$request->ip()),
            ];
        });

        // The confirmation of the password (`POST /user/confirm-password`): its wrong tries count per session or token, with
        // the other places that ask for the password (App\Support\PasswordTries, ADR 0067), and the route has a limit per
        // account, over all its sessions and tokens. Config `fortify.limiters.confirm-password` names this limiter in the
        // place of the limit of Fortify
        RateLimiter::for('confirm-password', static function (Request $request): Limit {
            $user = $request->user();
            $key = $user instanceof User ? 'account:'.$user->cuid : 'ip:'.$request->ip();

            return Limit::perMinute(Constants::PASSWORD_CONFIRMATIONS_PER_ACCOUNT_PER_MINUTE)->by('confirm-password:'.$key);
        });
    }
}
