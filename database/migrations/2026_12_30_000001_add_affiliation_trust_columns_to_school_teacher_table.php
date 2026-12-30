<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * school_email_confirmed_at: the teacher clicked the emailed link for the
     * current school_email. That proves they control the address, not that the
     * address belongs to the school — verified_at (the access gate) is only set
     * when the address is trusted for the school (SchoolTeacher::
     * schoolEmailIsTrusted()) or the Founder approves it.
     *
     * approved_school_email: the address this link was last verified with. Kept
     * through the annual reset (which clears verified_at), so a teacher
     * re-verifying the same address isn't sent back to the Founder, and its
     * domain vouches for other teachers joining the same school.
     *
     * replacement_notified_at / replacement_objected_at: naming a replaced
     * teacher no longer moves their students on the spot. The replaced teacher
     * is emailed (notified_at); students move after the waiting period unless
     * they object (objected_at), which holds the transfer for the Founder.
     *
     * Backfill: every currently verified link counts as approved, so nobody
     * who has access today loses it or is queued for approval.
     */
    public function up(): void
    {
        Schema::table('school_teacher', function (Blueprint $table) {
            $table->timestamp('school_email_confirmed_at')->nullable()->after('verified_at');
            $table->string('approved_school_email')->nullable()->after('school_email_confirmed_at');
            $table->timestamp('replacement_notified_at')->nullable()->after('replacement_transferred_at');
            $table->timestamp('replacement_objected_at')->nullable()->after('replacement_notified_at');
        });

        DB::table('school_teacher')
            ->whereNotNull('verified_at')
            ->whereNotNull('school_email')
            ->where('school_email', '!=', '')
            ->update([
                'approved_school_email' => DB::raw('school_email'),
                'school_email_confirmed_at' => DB::raw('verified_at'),
            ]);
    }

    public function down(): void
    {
        Schema::table('school_teacher', function (Blueprint $table) {
            $table->dropColumn(['school_email_confirmed_at', 'approved_school_email', 'replacement_notified_at', 'replacement_objected_at']);
        });
    }
};
