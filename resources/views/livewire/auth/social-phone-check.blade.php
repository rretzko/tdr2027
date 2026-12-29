<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-2 text-center">
        <flux:heading size="xl">One more step</flux:heading>
        <flux:subheading>
            Enter your cell phone number to create your account.
        </flux:subheading>
    </div>

    <flux:callout color="blue" icon="information-circle" heading="Already have an account?">
        <flux:callout.text>
            Your cell phone is your unique identifier on TheDirectorsRoom.com. If you already
            have an account, <flux:link :href="route('login')" wire:navigate>log in with your password</flux:link> instead.
        </flux:callout.text>
    </flux:callout>

    <form wire:submit="save" class="flex flex-col gap-6">
        <flux:input
            wire:model="cell_phone"
            label="Cell phone"
            type="tel"
            required
            autofocus
            autocomplete="tel"
            mask:dynamic="$input.replace(/\D/g, '').length > 10 ? '(999) 999-9999 x9999' : '(999) 999-9999'"
        />

        <flux:button type="submit" variant="primary">Continue</flux:button>
    </form>
</div>
