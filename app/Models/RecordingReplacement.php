<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log of an approved recording replaced by Event staff from Tab Room →
 * Add/Edit Scores (see RecordingReplacementService). The old file is kept
 * on S3 at previous_url.
 */
#[Fillable([
    'version_id', 'candidate_id', 'candidate_upload_file_id', 'file_type',
    'previous_url', 'previous_original_filename', 'previous_uploaded_by_user_id',
    'new_url', 'new_original_filename', 'flag_reason', 'scores_removed', 'replaced_by_user_id',
])]
class RecordingReplacement extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scores_removed' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replaced_by_user_id');
    }
}
