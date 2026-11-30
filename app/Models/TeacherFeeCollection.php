<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FeeType;
use App\Enums\PaymentType;
use Database\Factories\TeacherFeeCollectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fee money a student handed their teacher (or the teacher handed back, as a
 * negative refund). The teacher's internal record only: it counts toward
 * what the student still owes, never toward what the Version has received.
 * See docs/plans/teacher-fee-collections.md.
 */
#[Fillable([
    'candidate_id', 'teacher_id', 'fee_type', 'payment_type', 'amount',
    'reference_number', 'comments', 'paid_at', 'recorded_by_user_id',
])]
class TeacherFeeCollection extends Model
{
    /** @use HasFactory<TeacherFeeCollectionFactory> */
    use HasFactory;

    /** The payment types a teacher can record. */
    public const PAYMENT_TYPES = [PaymentType::Check, PaymentType::Cash, PaymentType::Other, PaymentType::Refund];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fee_type' => FeeType::class,
            'payment_type' => PaymentType::class,
            'paid_at' => 'date',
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
     * @return BelongsTo<Teacher, $this>
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
