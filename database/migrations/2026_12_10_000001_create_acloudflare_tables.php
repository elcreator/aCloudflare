<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * aCloudflare's own tables.
 *
 *   acf_purge_jobs  every purge asked of Cloudflare: per host, why, which URLs (or everything), and how
 *                   it ended, with Cloudflare's error code when it failed.
 *   acf_ip_actions  IP blocks/challenges/allows the site placed at the edge, so they can be listed,
 *                   expired and lifted (`cf_rule_id` is Cloudflare's id of the rule).
 *   acf_state       internal key/value state (cursors, cached ranges, last doctor run). Never the
 *                   API token: that lives in core/custom/.env or a file outside the web root.
 *
 * Idempotent: each table is created only when missing.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('acf_purge_jobs')) {
            Schema::create('acf_purge_jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('host', 191)->default('');
                $table->string('reason', 64)->default('');
                // JSON list of URLs; null when Purge Everything was asked (kept when a URL purge escalated).
                $table->longText('urls')->nullable();
                // Not named `all`: reserved in MySQL/PostgreSQL and clashes with Model::all().
                $table->boolean('everything')->default(false);
                // queued | running | done | failed
                $table->string('status', 16)->default('queued');
                $table->unsignedInteger('attempts')->default(0);
                $table->string('cf_error', 500)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('finished_at')->nullable();

                $table->index(['status', 'created_at']);
                $table->index(['host', 'created_at']);
            });
        }

        if (!Schema::hasTable('acf_ip_actions')) {
            Schema::create('acf_ip_actions', function (Blueprint $table) {
                $table->bigIncrements('id');
                // An address or a CIDR range, IPv4 or IPv6.
                $table->string('ip', 64);
                // block | challenge | js_challenge | managed_challenge | whitelist
                $table->string('mode', 32);
                $table->string('note', 500)->default('');
                // Who placed it: manager, mcp, panic, aAnalytics ...
                $table->string('source', 64)->default('');
                $table->string('cf_rule_id', 64)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('lifted_at')->nullable();
                $table->timestamps();

                $table->index('ip');
                $table->index(['lifted_at', 'expires_at']);
            });
        }

        if (!Schema::hasTable('acf_state')) {
            Schema::create('acf_state', function (Blueprint $table) {
                $table->string('key', 191)->primary();
                $table->longText('value')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('acf_state');
        Schema::dropIfExists('acf_ip_actions');
        Schema::dropIfExists('acf_purge_jobs');
    }
};
