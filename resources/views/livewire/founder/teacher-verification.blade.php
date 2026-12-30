<div>
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">Teacher Verification</flux:heading>
            <flux:subheading>Manually verify teachers' account and school emails or run the annual re-verification reset.</flux:subheading>
        </div>
        <flux:button icon="arrow-path" variant="danger" wire:click="confirmAnnualReset">
            Annual Reset &amp; Send Emails
        </flux:button>
    </div>

    <div class="mb-4 flex flex-wrap items-center gap-4">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            placeholder="Search teacher or school name..."
            class="max-w-sm"
            clearable
        />
        <flux:checkbox wire:model.live="pendingOnly" label="Show pending only" />
    </div>

    @if ($heldTransfers->isNotEmpty())
        <div class="mb-6 space-y-3">
            <flux:heading size="lg">Held transfers</flux:heading>
            <flux:text class="text-zinc-500">The teacher being replaced says they still teach there. No students move until you decide.</flux:text>

            @foreach ($heldTransfers as $held)
                @php
                    $newTeacher = $held->teacher->user;
                    $replaced = \App\Support\ReplacedTeacherStudentTransfer::resolveReplacedTeacher($held);
                @endphp
                <div wire:key="held-{{ $held->id }}" class="flex flex-col gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-amber-700 dark:bg-amber-950">
                    <div class="min-w-0">
                        <flux:text class="font-medium">{{ $held->school->name }}</flux:text>
                        <flux:text size="sm" class="text-zinc-600 dark:text-zinc-300">
                            {{ $newTeacher->first_name }} {{ $newTeacher->last_name }} ({{ $held->school_email ?? 'no school email' }})
                            says they replaced {{ $replaced !== null ? $replaced->user->first_name.' '.$replaced->user->last_name : ($held->replacing_teacher_name ?? 'another teacher') }}.
                        </flux:text>
                        <flux:text size="sm" class="text-zinc-500">Objected {{ $held->replacement_objected_at?->format('M j, Y') }}</flux:text>
                    </div>
                    <div class="flex shrink-0 flex-wrap gap-2">
                        <flux:button size="sm" variant="primary" icon="arrow-right" wire:click="completeHeldTransfer({{ $held->id }})"
                            wire:confirm="Move {{ $replaced?->user->first_name ?? 'the replaced teacher' }}'s current students at {{ $held->school->name }} to {{ $newTeacher->first_name }} {{ $newTeacher->last_name }}?">
                            Move students
                        </flux:button>
                        <flux:button size="sm" icon="x-mark" wire:click="cancelReplacement({{ $held->id }})"
                            wire:confirm="Cancel this replacement? No students will move.">
                            Cancel replacement
                        </flux:button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- Mobile: card list --}}
    <div class="flex flex-col gap-3 md:hidden">
        @forelse ($pivots as $pivot)
            @php
                $user = $pivot->teacher->user;
                $isPending  = filled($pivot->school_email) && blank($pivot->verified_at);
                $isVerified = filled($pivot->verified_at);
                $isAccountVerified = $user->hasVerifiedEmail();
            @endphp
            <div class="rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800">
                <div class="mb-2 flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <flux:text class="font-medium">
                            {{ $user->last_name }}, {{ $user->first_name }}
                        </flux:text>
                        <div class="flex items-center gap-1">
                            <flux:text size="sm" class="truncate text-zinc-500">{{ $user->email }}</flux:text>
                            @if ($isAccountVerified)
                                <flux:badge color="green" size="sm">Verified</flux:badge>
                            @else
                                <flux:badge color="yellow" size="sm">Pending</flux:badge>
                            @endif
                        </div>
                        <flux:text size="sm" class="font-medium text-zinc-700 dark:text-zinc-300">{{ $pivot->school->name }}</flux:text>
                        @if ($pivot->school_email)
                            <flux:text size="sm" class="truncate text-zinc-500">{{ $pivot->school_email }}</flux:text>
                        @endif
                    </div>
                    <div class="shrink-0">
                        @if ($isVerified)
                            <flux:badge color="green" size="sm">Verified</flux:badge>
                        @elseif ($pivot->isAwaitingApproval())
                            <flux:badge color="orange" size="sm">Awaiting approval</flux:badge>
                        @elseif ($isPending)
                            <flux:badge color="yellow" size="sm">Pending</flux:badge>
                        @else
                            <flux:badge color="zinc" size="sm">No Email</flux:badge>
                        @endif
                    </div>
                </div>
                @if (! $isAccountVerified)
                    <div class="mb-2 flex flex-wrap items-center gap-2">
                        <flux:text size="sm" class="text-zinc-500">Account email:</flux:text>
                        <flux:button size="sm" icon="check" variant="primary" wire:click="verifyUserEmail({{ $user->id }})">
                            Verify
                        </flux:button>
                        <flux:button size="sm" icon="envelope" wire:click="sendUserVerificationEmail({{ $user->id }})">
                            Send Email
                        </flux:button>
                    </div>
                @elseif (filled($user->email_verified_at))
                    <div class="mb-2 flex flex-wrap items-center gap-2">
                        <flux:text size="sm" class="text-zinc-500">Account email:</flux:text>
                        <flux:button size="sm" icon="x-mark" variant="danger" wire:click="revokeUserEmail({{ $user->id }})">
                            Revoke
                        </flux:button>
                    </div>
                @endif
                @if ($isPending)
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:text size="sm" class="text-zinc-500">School email:</flux:text>
                        <flux:button size="sm" icon="check" variant="primary" wire:click="verifyTeacher({{ $pivot->id }})">
                            {{ $pivot->isAwaitingApproval() ? 'Approve' : 'Verify' }}
                        </flux:button>
                        <flux:button size="sm" icon="envelope" wire:click="sendVerificationEmail({{ $pivot->id }})">
                            Send Email
                        </flux:button>
                    </div>
                @elseif ($isVerified)
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:text size="sm" class="text-zinc-500">School email:</flux:text>
                        <flux:button size="sm" icon="x-mark" variant="danger" wire:click="revokeTeacherVerification({{ $pivot->id }})">
                            Revoke
                        </flux:button>
                    </div>
                @endif
            </div>
        @empty
            <flux:text class="text-zinc-500">
                {{ filled($search) || $pendingOnly ? 'No matching teacher school records found.' : 'No teacher school records found.' }}
            </flux:text>
        @endforelse
    </div>

    {{-- Desktop: full table --}}
    <div class="hidden md:block">
        <flux:table>
            <flux:table.columns>
                <flux:table.column>Teacher</flux:table.column>
                <flux:table.column>Account Email</flux:table.column>
                <flux:table.column>School</flux:table.column>
                <flux:table.column>School Email</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($pivots as $pivot)
                    @php
                        $user = $pivot->teacher->user;
                        $isPending  = filled($pivot->school_email) && blank($pivot->verified_at);
                        $isVerified = filled($pivot->verified_at);
                        $isAccountVerified = $user->hasVerifiedEmail();
                    @endphp
                    <flux:table.row :key="$pivot->id">
                        <flux:table.cell>
                            <flux:text class="font-medium">
                                {{ $user->last_name }}, {{ $user->first_name }}
                            </flux:text>
                            <flux:text size="sm" class="text-zinc-500">{{ $user->email }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($isAccountVerified)
                                <div class="flex items-center gap-2">
                                    <flux:badge color="green">Verified</flux:badge>
                                    @if (filled($user->email_verified_at))
                                        <flux:button size="sm" icon="x-mark" variant="danger" wire:click="revokeUserEmail({{ $user->id }})">
                                            Revoke
                                        </flux:button>
                                    @endif
                                </div>
                            @else
                                <div class="flex items-center gap-2">
                                    <flux:badge color="yellow">Pending</flux:badge>
                                    <flux:button size="sm" icon="check" variant="primary" wire:click="verifyUserEmail({{ $user->id }})">
                                        Verify
                                    </flux:button>
                                    <flux:button size="sm" icon="envelope" wire:click="sendUserVerificationEmail({{ $user->id }})">
                                        Send Email
                                    </flux:button>
                                </div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $pivot->school->name }}</flux:table.cell>
                        <flux:table.cell class="text-zinc-500">{{ $pivot->school_email ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($isVerified)
                                <flux:badge color="green">Verified</flux:badge>
                            @elseif ($pivot->isAwaitingApproval())
                                <flux:tooltip content="They confirmed this address, but its domain isn't approved for this school yet.">
                                    <flux:badge color="orange">Awaiting approval</flux:badge>
                                </flux:tooltip>
                            @elseif ($isPending)
                                <flux:badge color="yellow">Pending</flux:badge>
                            @else
                                <flux:badge color="zinc">No Email</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($isPending)
                                <div class="flex items-center gap-2">
                                    <flux:button size="sm" icon="check" variant="primary" wire:click="verifyTeacher({{ $pivot->id }})">
                                        {{ $pivot->isAwaitingApproval() ? 'Approve' : 'Verify' }}
                                    </flux:button>
                                    <flux:button size="sm" icon="envelope" wire:click="sendVerificationEmail({{ $pivot->id }})">
                                        Send Email
                                    </flux:button>
                                </div>
                            @elseif ($isVerified)
                                <div class="flex items-center gap-2">
                                    <flux:text size="sm" class="text-zinc-400">{{ $pivot->verified_at->format('M j, Y') }}</flux:text>
                                    <flux:button size="sm" icon="x-mark" variant="danger" wire:click="revokeTeacherVerification({{ $pivot->id }})">
                                        Revoke
                                    </flux:button>
                                </div>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-zinc-500">
                            {{ filled($search) || $pendingOnly ? 'No matching teacher school records found.' : 'No teacher school records found.' }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    {{-- Annual reset confirmation modal --}}
    <flux:modal name="confirm-annual-reset" class="w-full max-w-md">
        <div class="space-y-4">
            <flux:heading>Annual Verification Reset</flux:heading>
            <flux:text>
                This will clear the school email verification <strong>and deactivate</strong> every active
                school link that has a school email on file, then immediately queue a re-verification email
                to each of those teachers. This action cannot be undone.
            </flux:text>
            <flux:text>
                Until a teacher clicks their link (valid 30 days), they lose access to their students, disappear
                from students' teacher lists and invitation eligibility, and lose any co-teacher grants. Clicking
                the link reactivates the school link automatically. Links with no school email are left alone.
            </flux:text>
            <flux:callout variant="warning" icon="exclamation-triangle">
                <flux:callout.text>Typically run on September 1 each year.</flux:callout.text>
            </flux:callout>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="resetAllAndSendEmails" wire:loading.attr="disabled">
                    Reset All &amp; Send Emails
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
