<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Pivots\SchoolTeacher;
use App\Support\ReplacementTransferNotice;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SchoolEmailVerificationController extends Controller
{
    public function verify(Request $request, SchoolTeacher $schoolTeacher): View
    {
        // The signed URL is only valid for the address it was sent to — if school_email
        // has since changed, this link no longer corresponds to a real verification.
        if ($schoolTeacher->school_email === null || $schoolTeacher->school_email !== $request->query('email')) {
            throw new NotFoundHttpException;
        }

        if ($schoolTeacher->verified_at === null) {
            // Clicking proves the teacher controls this address — not that it
            // belongs to the school. Verified (the access gate) only when the
            // address is trusted for this school; otherwise it waits for the
            // Founder, whom SchoolTeacherObserver alerts on this save. The
            // observer also starts any replaced-teacher notice once verified.
            $schoolTeacher->update([
                'school_email_confirmed_at' => $schoolTeacher->school_email_confirmed_at ?? now(),
                ...($schoolTeacher->schoolEmailIsTrusted() ? ['verified_at' => now()] : []),
            ]);
        }

        $schoolTeacher->refresh();

        return view('school-email.verified', [
            'school' => $schoolTeacher->school,
            'awaitingApproval' => $schoolTeacher->verified_at === null,
            'replacementTransferDate' => ReplacementTransferNotice::isWaiting($schoolTeacher)
                ? ReplacementTransferNotice::transferDate($schoolTeacher)
                : null,
        ]);
    }
}
