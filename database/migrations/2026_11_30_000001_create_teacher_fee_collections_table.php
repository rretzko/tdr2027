<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A teacher's own record of fee money a student handed them (check, cash,
 * other), or handed back (refund, stored negative). Internal to the teacher:
 * it is NOT money the Version received and never counts in any Version
 * balance or reconciliation, only toward what the student still owes. See
 * docs/plans/teacher-fee-collections.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_fee_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidate_id')->constrained('candidates')->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained('teachers')->cascadeOnDelete();
            // App\Enums\FeeType: registration | participation | housing
            $table->string('fee_type');
            // App\Enums\PaymentType: check | cash | other | refund
            $table->string('payment_type');
            // Signed cents; a refund is negative.
            $table->integer('amount');
            $table->string('reference_number')->nullable();
            $table->text('comments')->nullable();
            $table->date('paid_at');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['candidate_id', 'fee_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_fee_collections');
    }
};
