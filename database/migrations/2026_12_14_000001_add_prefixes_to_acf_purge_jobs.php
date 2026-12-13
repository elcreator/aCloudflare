<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `acf_purge_jobs.prefixes`: URL prefixes purged with the row (`host/path`, as Cloudflare takes
 * them), e.g. a category with every facet and page of it.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('acf_purge_jobs') && !Schema::hasColumn('acf_purge_jobs', 'prefixes')) {
            Schema::table('acf_purge_jobs', function (Blueprint $table) {
                $table->text('prefixes')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('acf_purge_jobs') && Schema::hasColumn('acf_purge_jobs', 'prefixes')) {
            Schema::table('acf_purge_jobs', function (Blueprint $table) {
                $table->dropColumn('prefixes');
            });
        }
    }
};
