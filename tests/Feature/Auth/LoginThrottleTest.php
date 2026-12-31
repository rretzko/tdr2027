<?php

declare(strict_types=1);

use App\Livewire\Auth\Login;
use App\Livewire\Auth\SfdiLogin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

use function Pest\Laravel\post;

uses(RefreshDatabase::class);

function loginThrottleFailTdr(string $identifier, string $password = 'wrong-password'): void
{
    Livewire::test(Login::class)
        ->set('identifier', $identifier)
        ->set('password', $password)
        ->call('login');
}

test('rewriting the same phone number differently does not earn fresh guesses', function () {
    User::factory()->create(['cell_phone' => '2015551234']);

    foreach (['2015551234', '201-555-1234', '(201) 555-1234', '201.555.1234', '201 555 1234'] as $spelling) {
        loginThrottleFailTdr($spelling);
    }

    // Sixth try, yet another spelling, with the right password: still locked.
    Livewire::test(Login::class)
        ->set('identifier', '201/555/1234')
        ->set('password', 'password')
        ->call('login')
        ->assertHasErrors('identifier');

    expect(Auth::check())->toBeFalse();
});

test('padding or recasing the email does not earn fresh guesses', function () {
    User::factory()->create(['email' => 'jane@example.com']);

    foreach (['jane@example.com', ' jane@example.com', 'JANE@example.com', 'jane@example.com ', '  Jane@Example.com'] as $spelling) {
        loginThrottleFailTdr($spelling);
    }

    Livewire::test(Login::class)
        ->set('identifier', "\tjane@example.com")
        ->set('password', 'password')
        ->call('login')
        ->assertHasErrors('identifier');

    expect(Auth::check())->toBeFalse();
});

test('email and phone share one counter for the same account', function () {
    User::factory()->create(['email' => 'jane@example.com', 'cell_phone' => '2015551234']);

    foreach (range(1, 3) as $_) {
        loginThrottleFailTdr('jane@example.com');
    }
    foreach (range(1, 2) as $_) {
        loginThrottleFailTdr('2015551234');
    }

    Livewire::test(Login::class)
        ->set('identifier', 'jane@example.com')
        ->set('password', 'password')
        ->call('login')
        ->assertHasErrors('identifier');

    expect(Auth::check())->toBeFalse();
});

test('the StudentFolder login and Fortify POST /login count against the same account', function () {
    User::factory()->create(['email' => 'student@example.com']);

    foreach (range(1, 3) as $_) {
        loginThrottleFailTdr('student@example.com');
    }

    Livewire::test(SfdiLogin::class)
        ->set('email', 'Student@Example.com')
        ->set('password', 'wrong-password')
        ->call('login');

    post('/login', ['email' => 'student@example.com', 'password' => 'wrong-password']);

    Livewire::test(SfdiLogin::class)
        ->set('email', 'student@example.com')
        ->set('password', 'password')
        ->call('login')
        ->assertHasErrors('email');

    post('/login', ['email' => 'student@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('email');

    expect(Auth::check())->toBeFalse();
});

test('a correct password under the limit still signs in and clears the counter', function () {
    $user = User::factory()->create(['cell_phone' => '2015551234']);

    foreach (range(1, 4) as $_) {
        loginThrottleFailTdr('201-555-1234');
    }

    Livewire::test(Login::class)
        ->set('identifier', '(201) 555-1234')
        ->set('password', 'password')
        ->call('login')
        ->assertRedirect(route('dashboard'));

    expect(Auth::id())->toBe($user->id);
});

test('another account on the same IP is not locked out', function () {
    User::factory()->create(['email' => 'target@example.com']);
    $other = User::factory()->create(['email' => 'colleague@example.com']);

    foreach (range(1, 6) as $_) {
        loginThrottleFailTdr('target@example.com');
    }

    Livewire::test(Login::class)
        ->set('identifier', 'colleague@example.com')
        ->set('password', 'password')
        ->call('login')
        ->assertRedirect(route('dashboard'));

    expect(Auth::id())->toBe($other->id);
});
