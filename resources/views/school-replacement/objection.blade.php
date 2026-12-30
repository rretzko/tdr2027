<x-layouts.auth>
    <div class="flex flex-col gap-4 text-center">
        @php
            $newTeacher = $schoolTeacher->teacher->user->first_name.' '.$schoolTeacher->teacher->user->last_name;
            $schoolName = $schoolTeacher->school->name;
        @endphp

        @if ($objected)
            <flux:heading size="lg">Thanks, we've got it</flux:heading>
            @if ($alreadyMoved)
                <flux:text class="text-zinc-500">
                    Your students at {{ $schoolName }} had already moved to {{ $newTeacher }}. TheDirectorsRoom.com will
                    check with you both and move them back if this was a mistake.
                </flux:text>
            @else
                <flux:text class="text-zinc-500">
                    Your students at {{ $schoolName }} will stay with you. TheDirectorsRoom.com will check with you both
                    before anything changes. You can close this page.
                </flux:text>
            @endif
        @else
            <flux:heading size="lg">Do you still teach at {{ $schoolName }}?</flux:heading>
            <flux:text class="text-zinc-500">
                {{ $newTeacher }} has told us they replaced you there. If you still teach at {{ $schoolName }}, tell us
                and your students won't move until we've checked.
            </flux:text>

            <form method="POST" action="{{ $action }}">
                @csrf
                <flux:button type="submit" variant="primary" class="w-full">I still teach here</flux:button>
            </form>

            <flux:text size="sm" class="text-zinc-400">
                If they did replace you, you don't need to do anything.
            </flux:text>
        @endif
    </div>
</x-layouts.auth>
