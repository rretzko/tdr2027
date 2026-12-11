<?php

declare(strict_types=1);

namespace App\Livewire\Founder;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\User;
use App\Support\NameSearch;
use Flux\Flux;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Founder help-desk tool for a teacher who can't log in: either email them the
 * standard reset link (the same one Forgot Password sends), or set a temporary
 * password the Founder can read out to them.
 */
#[Layout('components.layouts.app')]
class ResetTeacherPassword extends Component
{
    use PasswordValidationRules;

    public string $search = '';

    public ?int $selectedUserId = null;

    public string $newPassword = '';

    /**
     * @return Collection<int, User>
     */
    public function teachers(): Collection
    {
        $search = trim($this->search);

        if ($search === '') {
            return new Collection;
        }

        return User::query()
            ->ordered()
            ->whereHas('teacher')
            ->where(function (Builder $query) use ($search): void {
                $query->where(fn (Builder $names) => NameSearch::constrainUserQuery($names, $search))
                    ->orWhere('email', 'like', '%'.addcslashes($search, '\\%_').'%');
            })
            ->with(['teacher.schools' => fn ($query) => $query->wherePivot('is_active', true)])
            ->limit(15)
            ->get();
    }

    public function sendResetLink(int $userId): void
    {
        $user = $this->findTeacher($userId);

        $status = Password::sendResetLink(['email' => $user->email]);

        if ($status === Password::RESET_LINK_SENT) {
            Flux::toast(variant: 'success', text: "Reset link emailed to {$user->first_name} {$user->last_name} at {$user->email}.");

            return;
        }

        Flux::toast(variant: 'danger', text: match ($status) {
            Password::RESET_THROTTLED => "A reset link was just sent to {$user->email}. Wait a minute before sending another.",
            default => "The reset link couldn't be sent to {$user->email}.",
        });
    }

    public function openSetPassword(int $userId): void
    {
        $user = $this->findTeacher($userId);

        $this->selectedUserId = $userId;
        $this->newPassword = mb_strtolower($user->email);
        $this->resetValidation();

        Flux::modal('set-password')->show();
    }

    public function generatePassword(): void
    {
        $this->newPassword = Str::password(12, symbols: false);
        $this->resetValidation('newPassword');
    }

    public function savePassword(): void
    {
        $user = $this->findTeacher((int) $this->selectedUserId);

        // The teacher's own email is the default (matching how teachers reset
        // student passwords), so it's allowed even though it usually fails the
        // mixed-case/number rules. Anything else must meet them.
        if (mb_strtolower($this->newPassword) !== mb_strtolower($user->email)) {
            $this->validate(['newPassword' => $this->passwordLiveRules()]);
        }

        $user->forceFill([
            'password' => Hash::make($this->newPassword),
            'remember_token' => Str::random(60),
        ])->save();

        event(new PasswordReset($user));

        Flux::modal('set-password')->close();
        Flux::toast(variant: 'success', text: "Password set for {$user->first_name} {$user->last_name}. Ask them to change it after logging in.");

        $this->selectedUserId = null;
        $this->newPassword = '';
    }

    private function findTeacher(int $userId): User
    {
        return User::query()->whereHas('teacher')->findOrFail($userId);
    }

    public function render(): View
    {
        return view('livewire.founder.reset-teacher-password', [
            'teachers' => $this->teachers(),
        ]);
    }
}
