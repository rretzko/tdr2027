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
        Schema::create('rehearsal_manager_ensembles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('versions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // NULL = every Ensemble of the Version's Event, including ones added later.
            $table->foreignId('ensemble_id')->nullable()->constrained('ensembles')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['version_id', 'user_id', 'ensemble_id'], 'rehearsal_mgr_ensembles_unique');
        });

        // Everyone already holding Rehearsal Manager keeps access to every Ensemble.
        $now = now();

        DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', 'Rehearsal Manager')
            ->where('model_has_roles.model_type', 'App\\Models\\User')
            ->whereNotNull('model_has_roles.version_id')
            ->select('model_has_roles.version_id', 'model_has_roles.model_id')
            ->distinct()
            ->get()
            ->each(fn (object $row) => DB::table('rehearsal_manager_ensembles')->insert([
                'version_id' => $row->version_id,
                'user_id' => $row->model_id,
                'ensemble_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('rehearsal_manager_ensembles');
    }
};
