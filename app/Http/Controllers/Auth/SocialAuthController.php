<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\LoginMethod;
use App\Http\Controllers\Controller;
use App\Models\LoginEvent;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as OAuth2User;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

class SocialAuthController extends Controller
{
    /** @var list<string> */
    private const ALLOWED_PROVIDERS = ['google', 'facebook'];

    public function redirect(string $provider): SymfonyRedirectResponse|RedirectResponse
    {
        if (! in_array($provider, self::ALLOWED_PROVIDERS, strict: true)) {
            return redirect()->route('login')
                ->withErrors(['email' => 'Unsupported login provider.']);
        }

        return Socialite::driver($provider)->redirect();
    }

    public function callback(string $provider): RedirectResponse
    {
        if (! in_array($provider, self::ALLOWED_PROVIDERS, strict: true)) {
            return redirect()->route('login')
                ->withErrors(['email' => 'Unsupported login provider.']);
        }

        try {
            $socialUser = Socialite::driver($provider)->user();
        } catch (InvalidStateException) {
            return redirect()->route('login')
                ->withErrors(['email' => 'The OAuth state was invalid. Please try again.']);
        } catch (Throwable) {
            return redirect()->route('login')
                ->withErrors(['email' => 'We could not complete sign-in with '.ucfirst($provider).'. Please try again.']);
        }

        return DB::transaction(fn () => $this->handleSocialUser($provider, $socialUser));
    }

    private function handleSocialUser(string $provider, SocialiteUser $socialUser): RedirectResponse
    {
        $socialAccount = SocialAccount::with('user')
            ->where('provider', $provider)
            ->where('provider_user_id', (string) $socialUser->getId())
            ->first();

        if ($socialAccount !== null) {
            $this->updateTokens($socialAccount, $socialUser);
            Auth::login($socialAccount->user, remember: true);
            LoginEvent::record($socialAccount->user, LoginMethod::from($provider));
            session()->regenerate();

            return redirect()->intended(route('dashboard'));
        }

        $emailVerifiedByProvider = $this->providerVerifiedEmail($provider, $socialUser);

        if ($socialUser->getEmail() !== null) {
            $user = User::where('email', $socialUser->getEmail())->first();

            if ($user !== null) {
                if ($this->mayLinkByEmail($user, $emailVerifiedByProvider)) {
                    $this->createSocialAccount($user, $provider, $socialUser);
                    Auth::login($user, remember: true);
                    LoginEvent::record($user, LoginMethod::from($provider));
                    session()->regenerate();

                    return redirect()->intended(route('dashboard'));
                }

                // Not proof enough to sign in as this account. Logging in with
                // the account's password once, in this browser, connects the
                // provider (LinkPendingSocialAccount) — proving ownership the
                // way an email match can't.
                session(['social_link_pending' => [
                    ...$this->providerFields($provider, $socialUser),
                    'user_id' => $user->id,
                    'expires_at' => now()->addMinutes(30)->getTimestamp(),
                ]]);

                return redirect()->route('login')->with('social_notice', 'You already have a TheDirectorsRoom.com account with '.$socialUser->getEmail().'. Log in with your password once and we\'ll connect your '.ucfirst($provider).' login to it. Forgot your password? Use "Forgot your password?" below.');
            }
        }

        session([
            'social_oauth_payload' => [
                ...$this->providerFields($provider, $socialUser),
                'name' => $socialUser->getName(),
                'email' => $socialUser->getEmail(),
                'email_verified' => $emailVerifiedByProvider,
            ],
        ]);

        return redirect()->route('social.phone.check');
    }

    /**
     * An email match alone is not proof the person signing in owns the TDR
     * account. Linking (and signing them in) requires all of:
     *  - the provider vouches the email is the person's own (Google's
     *    email_verified; Facebook gives no such assurance, so never), and
     *  - the TDR account's email was itself verified — otherwise someone
     *    could have registered it in advance, waiting for the real owner
     *    to arrive by Google and land in an account they control, and
     *  - it isn't the Founder account, which always signs in by password.
     */
    private function mayLinkByEmail(User $user, bool $emailVerifiedByProvider): bool
    {
        return $emailVerifiedByProvider
            && $user->hasVerifiedEmail()
            && ! $user->isFounder();
    }

    private function providerVerifiedEmail(string $provider, SocialiteUser $socialUser): bool
    {
        if ($provider !== 'google' || ! $socialUser instanceof OAuth2User) {
            return false;
        }

        // Socialite's Google driver copies userinfo's email_verified here.
        return ($socialUser->user['email_verified'] ?? $socialUser->user['verified_email'] ?? false) === true;
    }

    /**
     * @return array{provider: string, provider_user_id: string, avatar: ?string, token: ?string, refresh_token: ?string}
     */
    private function providerFields(string $provider, SocialiteUser $socialUser): array
    {
        return [
            'provider' => $provider,
            'provider_user_id' => (string) $socialUser->getId(),
            'avatar' => $socialUser->getAvatar(),
            'token' => $socialUser instanceof OAuth2User ? $socialUser->token : null,
            'refresh_token' => $socialUser instanceof OAuth2User ? $socialUser->refreshToken : null,
        ];
    }

    private function createSocialAccount(User $user, string $provider, SocialiteUser $socialUser): void
    {
        $token = $socialUser instanceof OAuth2User ? $socialUser->token : null;
        $refreshToken = $socialUser instanceof OAuth2User ? $socialUser->refreshToken : null;

        SocialAccount::create([
            'user_id' => $user->id,
            'provider' => $provider,
            'provider_user_id' => (string) $socialUser->getId(),
            'provider_token' => $token,
            'provider_refresh_token' => $refreshToken,
            'provider_avatar' => $socialUser->getAvatar(),
        ]);
    }

    private function updateTokens(SocialAccount $account, SocialiteUser $socialUser): void
    {
        $token = $socialUser instanceof OAuth2User ? $socialUser->token : null;
        $refreshToken = $socialUser instanceof OAuth2User ? $socialUser->refreshToken : null;

        $account->update([
            'provider_token' => $token,
            'provider_refresh_token' => $refreshToken,
            'provider_avatar' => $socialUser->getAvatar(),
        ]);
    }
}
