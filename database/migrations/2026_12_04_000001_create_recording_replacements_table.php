<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per approved recording replaced from Tab Room → Add/Edit Scores →
 * Change Recordings. The replaced file stays on S3 (previous_url) so the
 * change can be reviewed or undone by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recording_replacements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('candidate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('candidate_upload_file_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_type');
            $table->string('previous_url');
            $table->string('previous_original_filename')->nullable();
            $table->foreignId('previous_uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('new_url');
            $table->string('new_original_filename')->nullable();
            $table->string('flag_reason')->nullable();
            $table->unsignedInteger('scores_removed')->default(0);
            $table->foreignId('replaced_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recording_replacements');
    }
};
