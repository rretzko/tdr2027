<?php

declare(strict_types=1);

namespace App\Livewire\Founder;

use App\Mail\SchoolEmailVerificationMail;
use App\Models\Pivots\SchoolTeacher;
use App\Models\User;
use App\Support\ReplacedTeacherStudentTransfer;
use App\Support\ReplacementTransferNotice;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL as UrlFacade;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class TeacherVerification extends Component
{
    public bool $pendingOnly = false;

    public string $search = '';

    /**
     * @return Collection<int, SchoolTeacher>
     */
    public function pivots(): Collection
    {
        $query = SchoolTeacher::with(['teacher.user', 'school']);

        if ($this->pendingOnly) {
            $query->where(function ($outer): void {
                $outer->where(function ($inner): void {
                    $inner->whereNotNull('school_email')->whereNull('verified_at');
                })->orWhereHas('teacher.user', function ($inner): void {
                    $inner->where('email_unverifiable', false)->whereNull('email_verified_at');
                });
            });
        }

        if (filled($this->search)) {
            $search = $this->search;

            $query->where(function ($outer) use ($search): void {
                $outer->whereHas('teacher.user', function ($inner) use ($search): void {
                    $inner->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$search}%"])
                        ->orWhereRaw("CONCAT(last_name, ' ', first_name) like ?", ["%{$search}%"]);
                })->orWhereHas('school', function ($inner) use ($search): void {
                    $inner->where('name', 'like', "%{$search}%");
                });
            });
        }

        return $query->get()->sortBy(function (SchoolTeacher $p): string {
            $rank = match (true) {
                $p->isAwaitingApproval() => '0',
                filled($p->school_email) && blank($p->verified_at) => '1',
                ! $p->teacher->user->hasVerifiedEmail() => '2',
                blank($p->school_email) => '3',
                default => '4',
            };

            return $rank.'|'.($p->teacher->user->last_name ?? '').'|'.($p->teacher->user->first_name ?? '');
        })->values();
    }

    /**
     * Also how a link awaiting approval is approved. SchoolTeacherObserver
     * records the address as approved (so its domain vouches for the next
     * teacher at this school) and starts any replaced-teacher notice.
     */
    public function verifyTeacher(int $id): void
    {
        $pivot = SchoolTeacher::with(['teacher.user', 'school'])->findOrFail($id);

        $wasAwaiting = $pivot->isAwaitingApproval();
        $pivot->update(['verified_at' => now()]);

        $name = $pivot->teacher->user->first_name.' '.$pivot->teacher->user->last_name;
        Flux::toast(text: $wasAwaiting ? "{$name} approved at {$pivot->school->name}." : "{$name} manually verified at {$pivot->school->name}.", variant: 'success');
    }

    /**
     * Replacements the replaced teacher objected to, not yet moved.
     *
     * @return Collection<int, SchoolTeacher>
     */
    public function heldTransfers(): Collection
    {
        return ReplacementTransferNotice::heldQuery()
            ->with(['teacher.user', 'school', 'replacedTeacher.user'])
            ->orderBy('replacement_objected_at')
            ->get();
    }

    public function completeHeldTransfer(int $id): void
    {
        $pivot = SchoolTeacher::with(['teacher.user', 'school'])->findOrFail($id);

        if (! ReplacementTransferNotice::isHeld($pivot) || ! $pivot->is_active || $pivot->verified_at === null) {
            Flux::toast(text: 'That transfer is no longer waiting on you.', variant: 'warning');

            return;
        }

        $count = ReplacedTeacherStudentTransfer::transfer($pivot);

        $name = $pivot->teacher->user->first_name.' '.$pivot->teacher->user->last_name;
        Flux::toast(text: "{$count} ".str('student')->plural($count)." moved to {$name} at {$pivot->school->name}.", variant: 'success');
    }

    /**
     * The replaced teacher still teaches there: drop the replacement so
     * nothing moves. The new teacher keeps their own link to the school.
     */
    public function cancelReplacement(int $id): void
    {
        $pivot = SchoolTeacher::with(['teacher.user', 'school'])->findOrFail($id);

        $pivot->update([
            'replaced_teacher_id' => null,
            'replacing_teacher_name' => null,
            'replacement_notified_at' => null,
            'replacement_objected_at' => null,
        ]);

        $name = $pivot->teacher->user->first_name.' '.$pivot->teacher->user->last_name;
        Flux::toast(text: "Replacement cancelled. {$name} stays linked to {$pivot->school->name}; no students move.", variant: 'success');
    }

    public function revokeTeacherVerification(int $id): void
    {
        $pivot = SchoolTeacher::with(['teacher.user', 'school'])->findOrFail($id);

        if (blank($pivot->verified_at)) {
            return;
        }

        // Revoking is distrust: the address no longer vouches for re-verifying
        // itself or for other teachers on its domain.
        $pivot->update(['verified_at' => null, 'school_email_confirmed_at' => null, 'approved_school_email' => null]);

        $name = $pivot->teacher->user->first_name.' '.$pivot->teacher->user->last_name;
        Flux::toast(text: "{$name}'s school email verification at {$pivot->school->name} revoked.", variant: 'success');
    }

    public function sendVerificationEmail(int $id): void
    {
        $pivot = SchoolTeacher::with(['teacher.user', 'school'])->findOrFail($id);

        if (blank($pivot->school_email) || filled($pivot->verified_at)) {
            return;
        }

        $url = UrlFacade::temporarySignedRoute(
            'school-email.verify',
            now()->addDays(3),
            ['schoolTeacher' => $pivot->id, 'email' => $pivot->school_email],
        );

        Mail::to($pivot->school_email)->send(new SchoolEmailVerificationMail($pivot, $url));

        $name = $pivot->teacher->user->first_name.' '.$pivot->teacher->user->last_name;
        Flux::toast(text: "Verification email sent to {$name} at {$pivot->school_email}.", variant: 'success');
    }

    public function verifyUserEmail(int $userId): void
    {
        $user = User::findOrFail($userId);

        if ($user->hasVerifiedEmail()) {
            return;
        }

        $user->markEmailAsVerified();

        Flux::toast(text: "{$user->first_name} {$user->last_name}'s account email manually verified.", variant: 'success');
    }

    public function revokeUserEmail(int $userId): void
    {
        $user = User::findOrFail($userId);

        if (blank($user->email_verified_at)) {
            return;
        }

        $user->forceFill(['email_verified_at' => null])->save();

        Flux::toast(text: "{$user->first_name} {$user->last_name}'s account email verification revoked.", variant: 'success');
    }

    public function sendUserVerificationEmail(int $userId): void
    {
        $user = User::findOrFail($userId);

        if ($user->hasVerifiedEmail()) {
            return;
        }

        $user->sendEmailVerificationNotification();

        Flux::toast(text: "Verification email sent to {$user->first_name} {$user->last_name} at {$user->email}.", variant: 'success');
    }

    public function confirmAnnualReset(): void
    {
        $this->modal('confirm-annual-reset')->show();
    }

    public function resetAllAndSendEmails(): void
    {
        // Per-row update(), not a bulk whereNotNull()->update() — a bulk
        // query-builder statement skips Eloquent model events entirely, so
        // SchoolTeacherObserver (which auto-revokes co_teacher_grants when
        // verification lapses, docs/plans/co-teacher-definition.md §3)
        // would never fire. Same fix already applied to
        // Schools\Index::deactivate()/saveEdit().
        //
        // Only currently-active rows: a row already inactive was deactivated
        // on purpose (teacher left), so it gets no email and can't be revived
        // by accident. is_active comes back via SchoolTeacherObserver::updating()
        // once the teacher re-verifies.
        $pivots = SchoolTeacher::with(['teacher.user', 'school'])
            ->whereNotNull('school_email')
            ->where('is_active', true)
            ->get();

        $count = 0;
        foreach ($pivots as $pivot) {
            $pivot->update(['verified_at' => null, 'is_active' => false]);

            $url = UrlFacade::temporarySignedRoute(
                'school-email.verify',
                now()->addDays(30),
                ['schoolTeacher' => $pivot->id, 'email' => $pivot->school_email],
            );

            Mail::to($pivot->school_email)->queue(new SchoolEmailVerificationMail($pivot, $url));
            $count++;
        }

        $this->modal('confirm-annual-reset')->close();
        Flux::toast(text: "Annual reset complete. Verification emails queued for {$count} teacher(s).", variant: 'success');
    }

    public function render(): View
    {
        return view('livewire.founder.teacher-verification', [
            'pivots' => $this->pivots(),
            'heldTransfers' => $this->heldTransfers(),
        ]);
    }
}
