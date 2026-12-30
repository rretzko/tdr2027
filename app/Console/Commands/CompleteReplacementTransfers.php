<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pivots\SchoolTeacher;
use App\Support\ReplacedTeacherStudentTransfer;
use App\Support\ReplacementTransferNotice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Moves a replaced teacher's students once ReplacementTransferNotice's
 * waiting period has passed with no objection.
 *
 * Also sends the notice for any verified replacement that was never
 * notified — links that named a teacher before this flow existed and were
 * still waiting to transfer when it deployed. Only picked replacements
 * (replaced_teacher_id): unmatched legacy free-typed names are repaired by
 * hand (docs/plans/replaced-teacher-transfer-fix.md, Phase 2).
 */
class CompleteReplacementTransfers extends Command
{
    protected $signature = 'teachers:complete-replacement-transfers';

    protected $description = 'Move replaced teachers\' students once the notice period has passed without an objection.';

    public function handle(): int
    {
        $notified = 0;

        SchoolTeacher::query()
            ->whereNotNull('replaced_teacher_id')
            ->whereNull('replacement_notified_at')
            ->whereNull('replacement_transferred_at')
            ->where('is_active', true)
            ->whereNotNull('verified_at')
            ->each(function (SchoolTeacher $pivot) use (&$notified): void {
                if (ReplacementTransferNotice::send($pivot)) {
                    $notified++;
                }
            });

        $moved = 0;

        ReplacementTransferNotice::dueQuery()->each(function (SchoolTeacher $pivot) use (&$moved): void {
            $count = ReplacedTeacherStudentTransfer::transfer($pivot);
            $moved += $count;

            Log::info('CompleteReplacementTransfers: replacement transfer completed', [
                'school_teacher_id' => $pivot->id,
                'students_moved' => $count,
            ]);
        });

        $this->info("Notices sent: {$notified}. Students moved: {$moved}.");

        return self::SUCCESS;
    }
}
