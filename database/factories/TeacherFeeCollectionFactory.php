<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\FeeType;
use App\Enums\PaymentType;
use App\Models\Candidate;
use App\Models\Teacher;
use App\Models\TeacherFeeCollection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TeacherFeeCollection>
 */
class TeacherFeeCollectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'candidate_id' => Candidate::factory(),
            'teacher_id' => Teacher::factory(),
            'fee_type' => FeeType::Participation->value,
            'payment_type' => PaymentType::Check->value,
            'amount' => 3000,
            'reference_number' => null,
            'comments' => null,
            'paid_at' => now()->toDateString(),
            'recorded_by_user_id' => null,
        ];
    }

    public function forFeeType(FeeType $feeType): static
    {
        return $this->state(fn (): array => ['fee_type' => $feeType->value]);
    }
}
