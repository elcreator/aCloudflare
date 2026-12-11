<?php

/**
 * The module's routes, relative to the group `registerRoutingModule()` opens (the `mgr`
 * middleware is already applied). The prefix is a hash of the module name: never hardcode it.
 * Every change is a POST with the CSRF token; the controllers check it and the permission.
 */

use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PageController::class, 'index'])->name('aCloudflare.index');
Route::get('/status', [ApiController::class, 'status'])->name('aCloudflare.status');
Route::post('/purge', [ApiController::class, 'purge'])->name('aCloudflare.purge');
Route::post('/purge-everything', [ApiController::class, 'purgeEverything'])->name('aCloudflare.purge_everything');
Route::post('/layout/dismiss', [ApiController::class, 'dismissLayout'])->name('aCloudflare.layout_dismiss');
Route::post('/token', [ApiController::class, 'saveToken'])->name('aCloudflare.token');
Route::post('/token/check', [ApiController::class, 'checkToken'])->name('aCloudflare.token_check');
Route::post('/zones', [ApiController::class, 'saveZones'])->name('aCloudflare.zones');
Route::post('/realip', [ApiController::class, 'realIp'])->name('aCloudflare.realip');
Route::post('/rules/apply', [ApiController::class, 'applyRules'])->name('aCloudflare.rules_apply');
Route::post('/rules/remove', [ApiController::class, 'removeRules'])->name('aCloudflare.rules_remove');
Route::post('/rules/bypass', [ApiController::class, 'saveBypass'])->name('aCloudflare.rules_bypass');
Route::post('/doctor/run', [ApiController::class, 'runDoctor'])->name('aCloudflare.doctor_run');
Route::post('/doctor/fix', [ApiController::class, 'fixSetting'])->name('aCloudflare.doctor_fix');
Route::post('/doctor/origin', [ApiController::class, 'checkOrigin'])->name('aCloudflare.doctor_origin');
Route::post('/doctor/scan', [ApiController::class, 'scanTemplates'])->name('aCloudflare.doctor_scan');
Route::post('/analytics/refresh', [ApiController::class, 'refreshAnalytics'])->name('aCloudflare.analytics_refresh');
Route::post('/turnstile/keys', [ApiController::class, 'saveTurnstileKeys'])->name('aCloudflare.turnstile_keys');
Route::post('/analytics/rum', [ApiController::class, 'webAnalytics'])->name('aCloudflare.analytics_rum');
