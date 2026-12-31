{{--
    Confirmation step for a signed link emailed to someone. Opening the link
    (GET) only shows this page; the button POSTs back to the same signed URL,
    which is what acts. School and corporate mail scanners open every link in
    an email, so a GET must never approve, deny or verify anything.
--}}
<x-layouts.auth>
    <div class="flex flex-col gap-4 text-center">
        <flux:heading size="lg">{{ $heading }}</flux:heading>
        <flux:text class="text-zinc-500">{{ $message }}</flux:text>

        <form method="POST" action="{{ $action }}">
            @csrf
            <flux:button type="submit" :variant="$buttonVariant ?? 'primary'" class="w-full">{{ $buttonLabel }}</flux:button>
        </form>

        <flux:text size="sm" class="text-zinc-400">Nothing changes until you press the button.</flux:text>
    </div>
</x-layouts.auth>
