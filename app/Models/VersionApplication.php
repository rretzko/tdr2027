<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VersionApplicationStatus;
use App\Observers\VersionApplicationObserver;
use App\Support\CandidateApplicationData;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'version_id', 'student_endorsement_body', 'parent_endorsement_body',
    'teacher_principal_endorsement_body', 'schedule_body', 'policies_body',
    'status', 'published_at', 'published_by_user_id',
])]
#[ObservedBy(VersionApplicationObserver::class)]
class VersionApplication extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VersionApplicationStatus::class,
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Version, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }

    public function isPublished(): bool
    {
        return $this->getRawOriginal('status') === VersionApplicationStatus::Published->value;
    }

    /**
     * Fills {{token}} placeholders in a Purifier-cleaned body. The result is
     * printed raw ({!! !!} on screen, DomPDF for the PDF), and the values
     * come from data other people control (a student's own name, emergency
     * contact, school, Version name), so each value is HTML-escaped here —
     * Purifier only ever saw the body, never these values. strtr(), not
     * str_replace(): it doesn't re-scan replaced text, so a value that
     * itself contains "{{teacherCellPhone}}" is not expanded a second time.
     */
    public static function mergeTokens(string $body, CandidateApplicationData $data): string
    {
        $replacements = [];

        foreach ($data->toTokenMap() as $key => $value) {
            $replacements["{{{$key}}}"] = e($value);
        }

        return strtr($body, $replacements);
    }
}
