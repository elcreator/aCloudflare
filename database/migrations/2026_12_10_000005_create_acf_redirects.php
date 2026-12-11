<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `acf_redirects`: the package's own redirect list, synced to Cloudflare Single Redirects.
 *
 *   source  manual (added in the manager) | move (an alias change or move of a document) |
 *           suggestion (an accepted 404 suggestion while sSeo is not installed)
 *   host    '' = every site; else the host the old URL lives on
 *
 * One row per (host, old_path): a second entry for the same old address replaces the target.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('acf_redirects')) {
            Schema::create('acf_redirects', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('host', 191)->default('');
                $table->string('old_path', 1024);
                $table->string('target', 2048);
                $table->unsignedSmallInteger('status')->default(301);
                $table->string('source', 16)->default('manual');
                $table->unsignedInteger('document_id')->nullable();
                $table->boolean('enabled')->default(true);
                $table->timestamps();

                $table->index(['host', 'source']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('acf_redirects');
    }
};
