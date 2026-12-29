<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Web Registration's "Impersonate teacher" and "Preview as student"
        // log the manager in as another real user. Any teacher can create an
        // Event and become its Event Manager, so those two actions now need
        // the Founder to approve the Event first (Event::allowsImpersonation()).
        Schema::table('events', function (Blueprint $table) {
            $table->timestamp('impersonation_approved_at')->nullable()->after('platform_fee_includes_storage');
        });

        // Real Events in use today keep working: any Event with an Active or
        // Closed Version, or with a Web Registration Manager assigned on one
        // of its Versions. Self-created Sandbox-only Events start unapproved.
        $now = now();

        $eventIdsWithLiveVersions = DB::table('versions')
            ->whereIn('status', ['active', 'closed'])
            ->pluck('event_id');

        $eventIdsWithWebRegistrationManagers = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('versions', 'versions.id', '=', 'model_has_roles.version_id')
            ->where('roles.name', 'Web Registration Manager')
            ->where('model_has_roles.model_type', 'App\\Models\\User')
            ->pluck('versions.event_id');

        $eventIds = $eventIdsWithLiveVersions->merge($eventIdsWithWebRegistrationManagers)->unique()->values();

        if ($eventIds->isNotEmpty()) {
            DB::table('events')->whereIn('id', $eventIds->all())->update(['impersonation_approved_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('impersonation_approved_at');
        });
    }
};
