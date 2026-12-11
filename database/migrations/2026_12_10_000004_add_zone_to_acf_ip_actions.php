<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `acf_ip_actions.zone_id`: IP Access Rules are per zone, so a block on a multi-zone site is one
 * row per zone, and the expiry (another process) must know which zone to delete the rule from.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('acf_ip_actions') && !Schema::hasColumn('acf_ip_actions', 'zone_id')) {
            Schema::table('acf_ip_actions', function (Blueprint $table) {
                $table->string('zone_id', 32)->default('');
                $table->index(['ip', 'zone_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('acf_ip_actions') && Schema::hasColumn('acf_ip_actions', 'zone_id')) {
            Schema::table('acf_ip_actions', function (Blueprint $table) {
                $table->dropIndex(['ip', 'zone_id']);
                $table->dropColumn('zone_id');
            });
        }
    }
};
