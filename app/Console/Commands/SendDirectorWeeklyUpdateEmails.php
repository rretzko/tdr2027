<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EventStatus;
use App\Enums\UnsubscribableEmail;
use App\Enums\VersionInvitationStatus;
use App\Mail\DirectorWeeklyUpdateMail;
use App\Models\EmailUnsubscribe;
use App\Models\Version;
use App\Models\VersionInvitation;
use App\Services\DirectorWeeklyUpdateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Every Wednesday morning, emails each director with an Obligated or
 * Participating version_invitations row on an Active Version a participation
 * update on their students' progress. Invited directors (who haven't accepted
 * the Version's obligation) and Rejected ones are skipped, as are Versions
 * whose adjudication has started and directors who unsubscribed.
 *
 * One failed send is logged and skipped rather than aborting the run, so a
 * single bad address can't stop every other director's update.
 */
class SendDirectorWeeklyUpdateEmails extends Command
{
    protected $signature = 'versions:send-director-weekly-update';

    protected $description = 'Email each obligated/participating director of an Active Version a weekly update on their students\' registration progress.';

    public function handle(DirectorWeeklyUpdateService $updates): int
    {
        $invitations = VersionInvitation::query()
            ->whereIn('status', [
                VersionInvitationStatus::Obligated->value,
                VersionInvitationStatus::Participating->value,
            ])
            ->whereIn('version_id', Version::query()
                ->where('status', EventStatus::Active->value)
                ->beforeAdjudication()
                ->select('id'))
            ->with(['version.event', 'version.fees', 'teacher.user'])
            ->get();

        $emailsSent = 0;
        $failures = 0;
        $unsubscribed = EmailUnsubscribe::where('email_type', UnsubscribableEmail::DirectorWeeklyUpdate->value)
            ->pluck('user_id')
            ->flip();

        foreach ($invitations as $invitation) {
            $user = $invitation->teacher->user;
            $email = $user?->email;

            if ($user === null || $email === null || $email === '' || $unsubscribed->has($user->id)) {
                continue;
            }

            try {
                Mail::to($email)->send(new DirectorWeeklyUpdateMail($updates->updateFor($invitation), $user));
                $emailsSent++;
            } catch (Throwable $e) {
                $failures++;
                Log::warning('SendDirectorWeeklyUpdateEmails: failed to send weekly update', [
                    'version_invitation_id' => $invitation->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('SendDirectorWeeklyUpdateEmails: sent director weekly update emails', [
            'invitations' => $invitations->count(),
            'emails_sent' => $emailsSent,
            'failures' => $failures,
        ]);

        $this->info("Sent {$emailsSent} director weekly update email(s) for {$invitations->count()} invitation(s) ({$failures} failure(s)).");

        return self::SUCCESS;
    }
}
