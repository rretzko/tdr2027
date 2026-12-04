<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CandidateUploadStatus;
use App\Models\Candidate;
use App\Models\CandidateUploadFile;
use App\Models\Recording;
use App\Models\RecordingReplacement;
use App\Models\Score;
use App\Models\ScoreCategory;
use App\Models\User;
use App\Support\Reports\TabRoomReportCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Event staff replacing a teacher-approved recording from Tab Room →
 * Add/Edit Scores → Change Recordings.
 *
 * Unlike a teacher re-upload (which goes back to Pending), the new file is
 * treated as approved by the candidate's teacher and goes straight to the
 * judges. The replaced file is kept on S3 and the change is logged in
 * recording_replacements. Every score in the matching score category is
 * removed (all Rooms, all judges), since it was given for different audio.
 *
 * Deliberately ignores the teacher cut-off lock (registrationClosedToTeachers)
 * — this is the staff override. The caller gates on the Version being open.
 */
class RecordingReplacementService
{
    public function __construct(private readonly RecordingReviewService $review) {}

    /**
     * @return array{replacement: RecordingReplacement, warning: string|null}
     */
    public function replace(Candidate $candidate, CandidateUploadFile $upload, UploadedFile $file, User $actor): array
    {
        abort_unless($upload->candidate_id === $candidate->id, 404);
        abort_unless($upload->getRawOriginal('status') === CandidateUploadStatus::Approved->value, 422);

        $slot = $upload->versionUploadFile;
        $version = $candidate->version;
        $reviewResult = $this->review->evaluate($file, $slot, $version->uploadFiles);

        $path = $file->store("candidateUploads/{$candidate->id}", 's3');
        abort_if($path === false, 500, 'The recording could not be stored.');

        $approverId = (int) ($candidate->teacher()->value('user_id') ?? $actor->id);
        $now = now();

        $replacement = DB::transaction(function () use ($candidate, $upload, $slot, $actor, $path, $reviewResult, $approverId, $now): RecordingReplacement {
            $previousUrl = $upload->url;
            $previousOriginalFilename = $upload->original_filename;
            $previousUploadedBy = $upload->uploaded_by_user_id;

            $upload->update([
                'url' => $path,
                'voice_part_id' => $candidate->voice_part_id,
                'uploaded_by_user_id' => $actor->id,
                ...$reviewResult,
                'status' => CandidateUploadStatus::Approved->value,
                'uploaded_at' => $now,
                'decided_at' => $now,
                'decided_by_user_id' => $approverId,
            ]);

            Recording::updateOrCreate(
                [
                    'version_id' => $candidate->version_id,
                    'candidate_id' => $candidate->id,
                    'file_type' => $slot->name,
                ],
                [
                    'uploaded_by' => $actor->id,
                    'voice_part_id' => $candidate->voice_part_id,
                    'approved_at' => $now,
                    'approved_by' => $approverId,
                    'url' => $path,
                    'duration_seconds' => $reviewResult['duration_seconds'],
                ],
            );

            $scoresRemoved = $this->removeScoresForCategory($candidate, $slot->name);

            return RecordingReplacement::create([
                'version_id' => $candidate->version_id,
                'candidate_id' => $candidate->id,
                'candidate_upload_file_id' => $upload->id,
                'file_type' => $slot->name,
                'previous_url' => $previousUrl,
                'previous_original_filename' => $previousOriginalFilename,
                'previous_uploaded_by_user_id' => $previousUploadedBy,
                'new_url' => $path,
                'new_original_filename' => $reviewResult['original_filename'],
                'flag_reason' => $reviewResult['flag_reason'],
                'scores_removed' => $scoresRemoved,
                'replaced_by_user_id' => $actor->id,
            ]);
        });

        TabRoomReportCache::forget($version);

        return ['replacement' => $replacement, 'warning' => $reviewResult['flag_reason']];
    }

    /**
     * The upload's slot name is the score category name (same rule as
     * AdjudicationService::recordingsForCandidate()), compared
     * case-insensitively.
     */
    private function removeScoresForCategory(Candidate $candidate, string $slotName): int
    {
        $target = mb_strtolower(trim($slotName));

        $categoryIds = ScoreCategory::whereIn(
            'id',
            Score::where('version_id', $candidate->version_id)
                ->where('candidate_id', $candidate->id)
                ->select('score_category_id'),
        )
            ->get()
            ->filter(fn (ScoreCategory $category): bool => mb_strtolower(trim($category->description)) === $target)
            ->pluck('id');

        if ($categoryIds->isEmpty()) {
            return 0;
        }

        return Score::where('version_id', $candidate->version_id)
            ->where('candidate_id', $candidate->id)
            ->whereIn('score_category_id', $categoryIds)
            ->delete();
    }
}
