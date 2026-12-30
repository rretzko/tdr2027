<x-layouts.auth>
    <div class="flex flex-col gap-2 text-center">
        @if ($awaitingApproval)
            <flux:heading size="lg">School email confirmed</flux:heading>
            <flux:text class="text-zinc-500">
                Thanks for confirming your school email for {{ $school->name }}. TheDirectorsRoom.com will review and
                approve the link, usually within a day. You'll have access to {{ $school->name }} students once it's
                approved. You can close this page.
            </flux:text>
        @else
            <flux:heading size="lg">School email verified</flux:heading>
            <flux:text class="text-zinc-500">
                Your school email has been verified for {{ $school->name }}. You can close this page.
            </flux:text>

            @if ($replacementTransferDate !== null)
                <flux:text class="text-zinc-500">
                    We've let the teacher you replaced know. Their current students will move to you on
                    {{ $replacementTransferDate->format('F j, Y') }} unless they tell us they still teach there.
                </flux:text>
            @endif
        @endif
    </div>
</x-layouts.auth>
