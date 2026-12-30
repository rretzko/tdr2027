<?php

declare(strict_types=1);

use App\Enums\LoginMethod;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SocialPhoneCheck;
use App\Models\LoginEvent;
use App\Models\SocialAccount;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;

use function Pest\Laravel\get;
use function Pest\Laravel\travel;
use function Pest\Laravel\withSession;

uses(RefreshDatabase::class);

// ── Helper ────────────────────────────────────────────────────────────────────

/**
 * $emailVerified mirrors Google's userinfo email_verified, which Socialite
 * keeps in the raw user array.
 */
function fakeSocialUser(string $id, string $name, ?string $email, string $token = 'tok', bool $emailVerified = false): SocialiteUser
{
    return (new SocialiteUser)
        ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $emailVerified])
        ->map([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'token' => $token,
        ]);
}

// ── Provider validation ───────────────────────────────────────────────────────

test('redirect rejects non-allowed provider', function () {
    get(route('social.redirect', 'twitter'))
        ->assertRedirect(route('login'));
});

test('callback rejects non-allowed provider', function () {
    get(route('social.callback', 'twitter'))
        ->assertRedirect(route('login'));
});

// ── New user: callback stores payload and redirects to phone check ─────────────

test('new user via google callback stores payload and redirects to phone check', function () {
    $social = fakeSocialUser('google-uid-123', 'Jane Smith', 'jane@example.com');
    Socialite::shouldReceive('driver->user')->andReturn($social);

    get(route('social.callback', 'google'))
        ->assertRedirect(route('social.phone.check'));

    expect(User::where('email', 'jane@example.com')->exists())->toBeFalse();
    expect(session('social_oauth_payload.provider'))->toBe('google');
    expect(session('social_oauth_payload.email'))->toBe('jane@example.com');
    expect(session('social_oauth_payload.provider_user_id'))->toBe('google-uid-123');
});

test('new user via facebook callback stores payload and redirects to phone check', function () {
    $social = fakeSocialUser('fb-uid-111', 'Bob Jones', 'bob@example.com', 'fb-tok');
    Socialite::shouldReceive('driver->user')->andReturn($social);

    get(route('social.callback', 'facebook'))
        ->assertRedirect(route('social.phone.check'));

    expect(User::where('email', 'bob@example.com')->exists())->toBeFalse();
    expect(session('social_oauth_payload.provider'))->toBe('facebook');
});

// ── SocialPhoneCheck: new phone creates teacher ───────────────────────────────

test('phone check creates new teacher when phone is not registered', function () {
    session([
        'social_oauth_payload' => [
            'provider' => 'google',
            'provider_user_id' => 'google-uid-123',
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
            'email_verified' => true,
            'avatar' => null,
            'token' => 'tok',
            'refresh_token' => null,
        ],
    ]);

    Livewire::test(SocialPhoneCheck::class)
        ->set('cell_phone', '5551234567')
        ->call('save')
        ->assertRedirect(route('social.profile.complete'));

    $user = User::where('email', 'jane@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->cell_phone)->toBe('5551234567');
    expect($user->hasRole('Teacher'))->toBeTrue();
    expect($user->email_verified_at)->not->toBeNull();
    expect($user->first_name)->toBe('Jane');
    expect($user->last_name)->toBe('Smith');
    expect(Teacher::where('user_id', $user->id)->exists())->toBeTrue();
    expect(SocialAccount::where('provider', 'google')->where('provider_user_id', 'google-uid-123')->exists())->toBeTrue();
    expect(Auth::id())->toBe($user->id);
    expect(session()->has('social_oauth_payload'))->toBeFalse();
    expect(LoginEvent::where('user_id', $user->id)->value('method'))->toBe(LoginMethod::Google);
});

// ── SocialPhoneCheck: existing phone is refused, never linked ─────────────────

test('phone check refuses a phone already on an account without linking or logging in', function () {
    $user = User::factory()->create();
    $user->forceFill(['cell_phone' => '5551234567'])->save();

    session([
        'social_oauth_payload' => [
            'provider' => 'google',
            'provider_user_id' => 'google-uid-999',
            'name' => 'Some Name',
            'email' => 'different@example.com',
            'avatar' => null,
            'token' => 'tok',
            'refresh_token' => null,
        ],
    ]);

    // Masked input as typed in the browser — must still match the stored digits.
    Livewire::test(SocialPhoneCheck::class)
        ->set('cell_phone', '(555) 123-4567')
        ->call('save')
        ->assertHasErrors(['cell_phone'])
        ->assertNoRedirect();

    expect(Auth::check())->toBeFalse();
    expect(SocialAccount::where('provider', 'google')->where('provider_user_id', 'google-uid-999')->exists())->toBeFalse();
    expect(User::where('cell_phone', '5551234567')->count())->toBe(1);
    expect(User::where('email', 'different@example.com')->exists())->toBeFalse();
    expect(LoginEvent::where('user_id', $user->id)->exists())->toBeFalse();
    // Payload kept so a mistyped number can be corrected without restarting OAuth.
    expect(session('social_oauth_payload.provider_user_id'))->toBe('google-uid-999');
});

test('phone check can continue with a new phone after an existing one is refused', function () {
    User::factory()->create()->forceFill(['cell_phone' => '5551234567'])->save();

    session([
        'social_oauth_payload' => [
            'provider' => 'google',
            'provider_user_id' => 'google-uid-777',
            'name' => 'New Person',
            'email' => 'new.person@example.com',
            'avatar' => null,
            'token' => 'tok',
            'refresh_token' => null,
        ],
    ]);

    Livewire::test(SocialPhoneCheck::class)
        ->set('cell_phone', '5551234567')
        ->call('save')
        ->assertHasErrors(['cell_phone'])
        ->set('cell_phone', '5559876543')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('social.profile.complete'));

    $newUser = User::where('email', 'new.person@example.com')->firstOrFail();
    expect($newUser->cell_phone)->toBe('5559876543');
    expect(Auth::id())->toBe($newUser->id);
});

// ── Returning users ───────────────────────────────────────────────────────────

test('existing user by provider_user_id is logged in and token updated', function () {
    $user = User::factory()->create();
    SocialAccount::create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_user_id' => 'google-uid-456',
        'provider_token' => 'old-token',
    ]);

    $social = fakeSocialUser('google-uid-456', 'Jane Smith', $user->email, 'new-token');
    Socialite::shouldReceive('driver->user')->andReturn($social);

    get(route('social.callback', 'google'))
        ->assertRedirect(route('dashboard'));

    expect(Auth::id())->toBe($user->id);
    expect(SocialAccount::where('provider_user_id', 'google-uid-456')->first()->provider_token)
        ->toBe('new-token');
    expect(LoginEvent::where('user_id', $user->id)->value('method'))->toBe(LoginMethod::Google);
});

test('a Google login whose verified email matches a verified account is linked and signed in', function () {
    $user = User::factory()->create(['email' => 'existing@example.com']);
    expect(SocialAccount::count())->toBe(0);

    $social = fakeSocialUser('google-uid-789', 'Existing User', 'existing@example.com', emailVerified: true);
    Socialite::shouldReceive('driver->user')->andReturn($social);

    get(route('social.callback', 'google'))
        ->assertRedirect(route('dashboard'));

    expect(SocialAccount::where('user_id', $user->id)->where('provider', 'google')->exists())->toBeTrue();
    expect(Auth::id())->toBe($user->id);
    expect(LoginEvent::where('user_id', $user->id)->value('method'))->toBe(LoginMethod::Google);
});

test('an email match is not linked or signed in when it is not proof of ownership', function (string $provider, bool $providerVerified, bool $accountVerified, string $email) {
    $user = $email === 'rick@mfrholdings.com'
        ? makeFounder()
        : User::factory()->create(['email' => $email, 'email_verified_at' => $accountVerified ? now() : null]);

    Socialite::shouldReceive('driver->user')->andReturn(fakeSocialUser('uid-1', 'Someone', $email, emailVerified: $providerVerified));

    get(route('social.callback', $provider))
        ->assertRedirect(route('login'))
        ->assertSessionHas('social_notice');

    expect(Auth::check())->toBeFalse()
        ->and(SocialAccount::count())->toBe(0)
        ->and(session('social_link_pending.user_id'))->toBe($user->id);
})->with([
    'Google, email not verified by Google' => ['google', false, true, 'a@example.com'],
    'Facebook (gives no email assurance)' => ['facebook', true, true, 'b@example.com'],
    'TDR account email never verified (could be pre-registered by someone else)' => ['google', true, false, 'c@example.com'],
    'the Founder account' => ['google', true, true, 'rick@mfrholdings.com'],
]);

test('logging in with the account password afterwards connects the refused provider', function () {
    $user = User::factory()->create(['email' => 'owner@example.com', 'password' => 'secret-pass-1']);
    Socialite::shouldReceive('driver->user')->andReturn(fakeSocialUser('fb-uid-9', 'Owner', 'owner@example.com'));

    get(route('social.callback', 'facebook'))->assertRedirect(route('login'));
    expect(SocialAccount::count())->toBe(0);

    Livewire::test(Login::class)
        ->set('identifier', 'owner@example.com')
        ->set('password', 'secret-pass-1')
        ->call('login')
        ->assertHasNoErrors();

    expect(SocialAccount::where('user_id', $user->id)->where('provider', 'facebook')->where('provider_user_id', 'fb-uid-9')->exists())->toBeTrue()
        ->and(session()->has('social_link_pending'))->toBeFalse();
});

test('a pending link is not attached to a different account, nor after it expires', function () {
    User::factory()->create(['email' => 'owner@example.com']);
    $other = User::factory()->create(['email' => 'other@example.com', 'password' => 'secret-pass-1']);
    Socialite::shouldReceive('driver->user')->andReturn(fakeSocialUser('fb-uid-9', 'Owner', 'owner@example.com'));

    get(route('social.callback', 'facebook'));
    Livewire::test(Login::class)->set('identifier', 'other@example.com')->set('password', 'secret-pass-1')->call('login');
    expect(SocialAccount::count())->toBe(0);

    Auth::logout();
    get(route('social.callback', 'facebook'));
    travel(31)->minutes();
    $owner = User::where('email', 'owner@example.com')->first();
    Auth::login($owner);
    expect(SocialAccount::count())->toBe(0);
});

test('the login page shows the social-login notice', function () {
    get(route('login'))->assertOk();

    withSession(['social_notice' => 'You already have a TheDirectorsRoom.com account with x@example.com.'])
        ->get(route('login'))
        ->assertSee('You already have a TheDirectorsRoom.com account with x@example.com.');
});

test('a new account from Facebook is not marked verified and gets the verification email', function () {
    Notification::fake();
    session(['social_oauth_payload' => [
        'provider' => 'facebook', 'provider_user_id' => 'fb-1', 'name' => 'New Person', 'email' => 'new@example.com',
        'email_verified' => false, 'avatar' => null, 'token' => 'tok', 'refresh_token' => null,
    ]]);

    Livewire::test(SocialPhoneCheck::class)->set('cell_phone', '5550001111')->call('save');

    $user = User::where('email', 'new@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
});

test('the Founder address only counts as the Founder once verified', function () {
    $founder = makeFounder();
    $founder->forceFill(['email_verified_at' => null])->save();
    expect($founder->refresh()->isFounder())->toBeFalse();

    $founder->markEmailAsVerified();
    expect($founder->refresh()->isFounder())->toBeTrue();
});

// ── Error handling ────────────────────────────────────────────────────────────

test('invalid oauth state redirects to login with error', function () {
    Socialite::shouldReceive('driver->user')
        ->andThrow(new InvalidStateException);

    get(route('social.callback', 'google'))
        ->assertRedirect(route('login'));
});

test('general oauth exception redirects to login with error', function () {
    Socialite::shouldReceive('driver->user')
        ->andThrow(new Exception('Provider unreachable'));

    get(route('social.callback', 'google'))
        ->assertRedirect(route('login'));
});

// ── UI presence ───────────────────────────────────────────────────────────────

test('login page shows social login buttons', function () {
    get(route('login'))
        ->assertOk()
        ->assertSee(route('social.redirect', 'google'))
        ->assertSee(route('social.redirect', 'facebook'));
});

test('teacher register page shows social login buttons', function () {
    get(route('tdr.register'))
        ->assertOk()
        ->assertSee(route('social.redirect', 'google'))
        ->assertSee(route('social.redirect', 'facebook'));
});

test('student register page does not show social login buttons', function () {
    get(route('sfdi.register'))
        ->assertOk()
        ->assertDontSee(route('social.redirect', 'google'))
        ->assertDontSee(route('social.redirect', 'facebook'));
});
