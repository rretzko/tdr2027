<x-layouts.app>
    <div class="mx-auto flex max-w-xl flex-col gap-4 py-8">
        <flux:heading size="xl">This page isn't available right now</flux:heading>

        <flux:text>
            While you're logged in as {{ auth()->user()->first_name }} {{ auth()->user()->last_name }} from Web Registration,
            you can only use their registration pages for this one Version. Their Students, Schools, Events and Settings pages
            stay private to them.
        </flux:text>

        @if (session('impersonation_version_id') !== null)
            <div>
                <flux:button variant="primary" :href="route('registrations.version', session('impersonation_version_id'))" wire:navigate>
                    Back to their registration page
                </flux:button>
            </div>
        @endif

        <flux:text size="sm" class="text-zinc-500">
            To leave, use "Return to Web Registration" in the banner above.
        </flux:text>
    </div>
</x-layouts.app>
