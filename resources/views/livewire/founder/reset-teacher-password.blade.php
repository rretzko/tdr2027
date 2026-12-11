<div x-data="{ targetName: '' }">
    <div class="mb-6">
        <flux:heading size="xl">Reset Teacher Password</flux:heading>
        <flux:subheading>Search for a teacher by name or email, then email them a reset link or set a temporary password.</flux:subheading>
    </div>

    <flux:input wire:model.live.debounce.300ms="search" placeholder="Search by name or email..." icon="magnifying-glass" class="mb-4 sm:max-w-xs" autofocus />

    @if (trim($search) === '')
        <flux:text class="text-zinc-500">Start typing a name or email to see matches.</flux:text>
    @elseif ($teachers->isEmpty())
        <flux:text class="text-zinc-500">No teachers match "{{ $search }}".</flux:text>
    @else
        <div class="flex flex-col gap-2">
            @foreach ($teachers as $user)
                <div wire:key="teacher-{{ $user->id }}" class="flex flex-col gap-3 rounded-md border border-zinc-200 bg-white p-3 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700 dark:bg-zinc-800">
                    <div class="min-w-0">
                        <flux:text class="font-medium">{{ $user->first_name }} {{ $user->last_name }}</flux:text>
                        <flux:text size="sm" class="text-zinc-500">
                            {{ $user->email }}
                            @if ($user->teacher->schools->isNotEmpty())
                                &middot; {{ $user->teacher->schools->pluck('name')->join(', ') }}
                            @endif
                        </flux:text>
                        @if ($user->password === null)
                            <flux:text size="sm" class="text-zinc-500">No password yet (social login only).</flux:text>
                        @endif
                    </div>
                    <div class="flex shrink-0 gap-2">
                        <flux:button size="sm" variant="primary" icon="envelope" wire:click="sendResetLink({{ $user->id }})">
                            Email reset link
                        </flux:button>
                        <flux:button size="sm" icon="key"
                            x-on:click="targetName = @js($user->first_name.' '.$user->last_name)"
                            wire:click="openSetPassword({{ $user->id }})">
                            Set password
                        </flux:button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <flux:modal name="set-password" class="md:w-md">
        <form wire:submit="savePassword" class="space-y-6">
            <div>
                <flux:heading size="lg">Set Password for <span x-text="targetName"></span></flux:heading>
                <flux:text class="mt-2">This replaces their current password and logs them out of any "remember me" sessions. Give them the new password and ask them to change it after logging in.</flux:text>
            </div>

            <div class="flex items-end gap-2">
                <div class="flex-1">
                    <flux:input wire:model="newPassword" label="New password" autocomplete="off" />
                </div>
                <flux:button type="button" icon="sparkles" wire:click="generatePassword">Generate</flux:button>
            </div>
            <flux:text size="sm" class="text-zinc-500">Defaults to their email address. Anything else needs at least 8 characters, with upper and lower case letters and a number.</flux:text>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Set password</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
