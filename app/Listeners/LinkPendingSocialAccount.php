<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Finishes a social login SocialAuthController wouldn't link by email alone:
 * once the person logs in to that same account (by password) in the same
 * browser within 30 minutes, the provider is connected, so next time the
 * Google/Facebook button signs them straight in.
 */
class LinkPendingSocialAccount
{
    public function handle(Login $event): void
    {
        if (! app()->bound('session')) {
            return;
        }

        /** @var array{provider: string, provider_user_id: string, avatar: ?string, token: ?string, refresh_token: ?string, user_id: int, expires_at: int}|null $pending */
        $pending = session()->pull('social_link_pending');

        if ($pending === null
            || $pending['expires_at'] < now()->getTimestamp()
            || ! $event->user instanceof User
            || $event->user->id !== $pending['user_id']) {
            return;
        }

        $alreadyLinked = SocialAccount::where('provider', $pending['provider'])
            ->where('provider_user_id', $pending['provider_user_id'])
            ->exists();

        if ($alreadyLinked) {
            return;
        }

        SocialAccount::create([
            'user_id' => $event->user->id,
            'provider' => $pending['provider'],
            'provider_user_id' => $pending['provider_user_id'],
            'provider_token' => $pending['token'],
            'provider_refresh_token' => $pending['refresh_token'],
            'provider_avatar' => $pending['avatar'],
        ]);
    }
}
