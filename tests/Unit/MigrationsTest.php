<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    acfReset();
});

it('creates the purge job, IP action and state tables', function () {
    expect(Schema::hasColumns('acf_purge_jobs', [
        'id', 'host', 'reason', 'urls', 'everything', 'status', 'attempts', 'cf_error', 'created_at', 'finished_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('acf_ip_actions', [
            'id', 'ip', 'zone_id', 'mode', 'note', 'source', 'cf_rule_id', 'expires_at', 'lifted_at', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('acf_state', ['key', 'value', 'updated_at']))->toBeTrue()
        ->and(Schema::hasColumns('acf_redirects', [
            'id', 'host', 'old_path', 'target', 'status', 'source', 'document_id', 'enabled', 'created_at', 'updated_at',
        ]))->toBeTrue();
});

it('stores a purge job with defaults', function () {
    Capsule::table('acf_purge_jobs')->insert(['host' => 'example.test', 'urls' => json_encode(['https://example.test/'])]);

    $row = Capsule::table('acf_purge_jobs')->first();

    expect($row->status)->toBe('queued')
        ->and((int) $row->attempts)->toBe(0)
        ->and((bool) $row->everything)->toBeFalse()
        ->and(json_decode($row->urls, true))->toBe(['https://example.test/']);
});

it('keys the state table by name', function () {
    Capsule::table('acf_state')->insert(['key' => 'ranges', 'value' => '[]']);

    expect(fn () => Capsule::table('acf_state')->insert(['key' => 'ranges', 'value' => '{}']))
        ->toThrow(\Illuminate\Database\QueryException::class);
});

it('adds both permissions in their own group and grants them to administrators', function () {
    $group = Capsule::table('permissions_groups')->where('name', 'aCloudflare')->first();

    expect($group)->not->toBeNull()
        ->and(Capsule::table('permissions')->where('group_id', $group->id)->orderBy('key')->pluck('key')->all())
        ->toBe(['acloudflare', 'acloudflare_manage'])
        ->and(Capsule::table('role_permissions')->where('role_id', 1)->orderBy('permission')->pluck('permission')->all())
        ->toBe(['acloudflare', 'acloudflare_manage']);
});

it('can run every migration again without duplicating anything', function () {
    foreach (acfMigrations() as $file) {
        (require $file)->up();
    }

    expect(Capsule::table('permissions')->whereIn('key', ['acloudflare', 'acloudflare_manage'])->count())->toBe(2)
        ->and(Capsule::table('role_permissions')->where('role_id', 1)->count())->toBe(2)
        ->and(Capsule::table('permissions_groups')->where('name', 'aCloudflare')->count())->toBe(1);
});

it('rolls back cleanly and comes back', function () {
    $files = array_reverse(acfMigrations());

    foreach ($files as $file) {
        (require $file)->down();
    }

    expect(Schema::hasTable('acf_purge_jobs'))->toBeFalse()
        ->and(Schema::hasTable('acf_redirects'))->toBeFalse()
        ->and(Schema::hasTable('acf_ip_actions'))->toBeFalse()
        ->and(Schema::hasTable('acf_state'))->toBeFalse()
        ->and(Capsule::table('permissions')->where('key', 'like', 'acloudflare%')->count())->toBe(0)
        ->and(Capsule::table('permissions_groups')->where('name', 'aCloudflare')->count())->toBe(0);

    foreach (array_reverse($files) as $file) {
        (require $file)->up();
    }

    expect(Schema::hasTable('acf_purge_jobs'))->toBeTrue()
        ->and(Capsule::table('permissions')->where('key', 'like', 'acloudflare%')->count())->toBe(2);
});
