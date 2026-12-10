<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `acf_purge_jobs.zone_id`: the zone a purge was sent to. A queued row (merge window, retry) is
 * sent later by another process, which must not have to guess the zone back from a host.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('acf_purge_jobs') && !Schema::hasColumn('acf_purge_jobs', 'zone_id')) {
            Schema::table('acf_purge_jobs', function (Blueprint $table) {
                $table->string('zone_id', 32)->default('');
                $table->index(['zone_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('acf_purge_jobs') && Schema::hasColumn('acf_purge_jobs', 'zone_id')) {
            Schema::table('acf_purge_jobs', function (Blueprint $table) {
                $table->dropIndex(['zone_id', 'status']);
                $table->dropColumn('zone_id');
            });
        }
    }
};
