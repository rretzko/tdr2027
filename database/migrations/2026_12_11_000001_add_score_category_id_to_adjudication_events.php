<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The score category a judge was working on when they opened a candidate
 * in Category mode on the Adjudicate page. Null means Student mode, which
 * also covers every row logged before Category mode existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('adjudication_events', function (Blueprint $table) {
            $table->foreignId('score_category_id')->nullable()->after('recording_id')->constrained('score_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('adjudication_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('score_category_id');
        });
    }
};
