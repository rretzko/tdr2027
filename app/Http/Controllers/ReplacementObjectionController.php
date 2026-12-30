<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Pivots\SchoolTeacher;
use App\Models\Teacher;
use App\Support\ReplacedTeacherStudentTransfer;
use App\Support\ReplacementTransferNotice;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Signed, unauthenticated "I still teach here" link from
 * ReplacedTeacherNoticeMail. GET only asks — school mail scanners prefetch
 * links, so a GET must never change anything. POST records the objection,
 * which holds the transfer for the Founder.
 */
class ReplacementObjectionController extends Controller
{
    public function show(Request $request, SchoolTeacher $schoolTeacher, Teacher $teacher): View
    {
        $this->ensureStillTheReplacedTeacher($schoolTeacher, $teacher);

        return view('school-replacement.objection', [
            'schoolTeacher' => $schoolTeacher->loadMissing(['school', 'teacher.user']),
            'action' => $request->fullUrl(),
            'objected' => $schoolTeacher->replacement_objected_at !== null,
            'alreadyMoved' => false,
        ]);
    }

    public function store(Request $request, SchoolTeacher $schoolTeacher, Teacher $teacher): View
    {
        $this->ensureStillTheReplacedTeacher($schoolTeacher, $teacher);

        $alreadyMoved = ReplacementTransferNotice::object($schoolTeacher);

        return view('school-replacement.objection', [
            'schoolTeacher' => $schoolTeacher->loadMissing(['school', 'teacher.user']),
            'action' => $request->fullUrl(),
            'objected' => true,
            'alreadyMoved' => $alreadyMoved,
        ]);
    }

    /**
     * The link names the teacher it was sent to. If the new teacher has since
     * changed who they replaced (or cancelled it), this link no longer applies.
     */
    private function ensureStillTheReplacedTeacher(SchoolTeacher $schoolTeacher, Teacher $teacher): void
    {
        if ($schoolTeacher->replacement_notified_at === null
            || ReplacedTeacherStudentTransfer::resolveReplacedTeacher($schoolTeacher)?->id !== $teacher->id) {
            throw new NotFoundHttpException;
        }
    }
}
