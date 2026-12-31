<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Responses\SfdiAwareLogoutResponse;
use App\Models\User;
use App\Support\LoginThrottle;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->singleton(LogoutResponse::class, SfdiAwareLogoutResponse::class);

        // Auth::user() is already gone by the time SfdiAwareLogoutResponse
        // resolves (session invalidated first) — this listener runs while
        // the user is still available (fired from within the guard's own
        // logout() call) and stashes the role on the request's attribute
        // bag, which survives the session invalidation that follows.
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user instanceof User && $event->user->student !== null) {
                request()->attributes->set('logged_out_as_sfdi_student', true);
            }
        });

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        Fortify::loginView(fn () => view('auth.login'));

        // POST /login is still routed even though the app's own login pages
        // are Livewire. It shares their per-account counter (LoginThrottle)
        // so it can't be used as a second set of guesses.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $email = (string) $request->input(Fortify::username());
            $user = User::whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])->first();
            $throttleKey = LoginThrottle::key($email, $user, $request->ip());

            LoginThrottle::ensureNotLimited($throttleKey, Fortify::username());

            if ($user === null || $user->password === null || ! Hash::check((string) $request->input('password'), $user->password)) {
                LoginThrottle::hit($throttleKey);

                return null;
            }

            LoginThrottle::clear($throttleKey);

            return $user;
        });
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', [
            'token' => $request->route('token'),
            'email' => $request->query('email', ''),
        ]));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        Fortify::verifyEmailView(fn () => view('auth.verify-email'));

        RateLimiter::for('social-callback', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip()
            );
        });
    }
}
