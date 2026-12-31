<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Enums\LoginMethod;
use App\Models\LoginEvent;
use App\Models\User;
use App\Support\LoginThrottle;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * StudentFolder.info's own login — email/password (not cell phone, per
 * TeacherRegister/Login's shared credential), no social login, no
 * cross-portal "Register as a Teacher" link, matching the same
 * no-cross-promotion decision already applied to the welcome/register
 * pages (project_architecture_decisions.md item 7). Mirrors Login's own
 * throttling shape, keyed on email instead of cell_phone.
 */
#[Layout('components.layouts.auth-sfdi')]
class SfdiLogin extends Component
{
    public string $email = '';

    public string $password = '';

    public bool $remember = false;

    public function login(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::whereRaw('LOWER(email) = ?', [Str::lower(trim($this->email))])->first();
        $throttleKey = LoginThrottle::key($this->email, $user, request()->ip());

        LoginThrottle::ensureNotLimited($throttleKey, 'email');

        if (! $user || ! $user->password || ! Hash::check($this->password, $user->password)) {
            LoginThrottle::hit($throttleKey);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        LoginThrottle::clear($throttleKey);

        Auth::login($user, $this->remember);
        LoginEvent::record($user, LoginMethod::Email);

        session()->regenerate();

        $this->redirectIntended(route('dashboard'), navigate: true);
    }
}
