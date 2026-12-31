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
use Livewire\Component;

class Login extends Component
{
    public string $identifier = '';

    public string $password = '';

    public bool $remember = false;

    public function login(): void
    {
        $this->validate([
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = $this->findUser();
        $throttleKey = LoginThrottle::key($this->identifier, $user, request()->ip());

        LoginThrottle::ensureNotLimited($throttleKey, 'identifier');

        if (! $user || ! $user->password || ! Hash::check($this->password, $user->password)) {
            LoginThrottle::hit($throttleKey);

            throw ValidationException::withMessages([
                'identifier' => trans('auth.failed'),
            ]);
        }

        LoginThrottle::clear($throttleKey);

        Auth::login($user, $this->remember);
        LoginEvent::record($user, $this->identifierMethod());

        session()->regenerate();

        $this->redirectIntended(route('dashboard'), navigate: true);
    }

    protected function findUser(): ?User
    {
        if (str_contains($this->identifier, '@')) {
            return User::whereRaw('LOWER(email) = ?', [Str::lower(trim($this->identifier))])->first();
        }

        return User::where('cell_phone', preg_replace('/\D/', '', $this->identifier))->first();
    }

    protected function identifierMethod(): LoginMethod
    {
        return str_contains($this->identifier, '@') ? LoginMethod::Email : LoginMethod::CellPhone;
    }
}
