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
Route::post('/zones/detect', [ApiController::class, 'detectZones'])->name('aCloudflare.zones_detect');
Route::post('/realip', [ApiController::class, 'realIp'])->name('aCloudflare.realip');
Route::post('/rules/apply', [ApiController::class, 'applyRules'])->name('aCloudflare.rules_apply');
Route::post('/rules/remove', [ApiController::class, 'removeRules'])->name('aCloudflare.rules_remove');
Route::post('/rules/bypass', [ApiController::class, 'saveBypass'])->name('aCloudflare.rules_bypass');
Route::post('/rules/part', [ApiController::class, 'toggleRulePart'])->name('aCloudflare.rules_part');
Route::post('/rules/check', [ApiController::class, 'checkRulePath'])->name('aCloudflare.rules_check');
Route::post('/doctor/run', [ApiController::class, 'runDoctor'])->name('aCloudflare.doctor_run');
Route::post('/doctor/fix', [ApiController::class, 'fixSetting'])->name('aCloudflare.doctor_fix');
Route::post('/doctor/origin', [ApiController::class, 'checkOrigin'])->name('aCloudflare.doctor_origin');
Route::post('/doctor/scan', [ApiController::class, 'scanTemplates'])->name('aCloudflare.doctor_scan');
Route::post('/analytics/refresh', [ApiController::class, 'refreshAnalytics'])->name('aCloudflare.analytics_refresh');
Route::post('/turnstile/keys', [ApiController::class, 'saveTurnstileKeys'])->name('aCloudflare.turnstile_keys');
Route::post('/analytics/rum', [ApiController::class, 'webAnalytics'])->name('aCloudflare.analytics_rum');
Route::post('/security/waf', [ApiController::class, 'saveWaf'])->name('aCloudflare.security_waf');
Route::post('/security/waf/apply', [ApiController::class, 'applyWaf'])->name('aCloudflare.security_waf_apply');
Route::post('/security/waf/remove', [ApiController::class, 'removeWaf'])->name('aCloudflare.security_waf_remove');
Route::post('/security/panic', [ApiController::class, 'underAttack'])->name('aCloudflare.security_panic');
Route::post('/security/calm', [ApiController::class, 'calm'])->name('aCloudflare.security_calm');
Route::post('/security/toggles/read', [ApiController::class, 'readToggles'])->name('aCloudflare.security_toggles_read');
Route::post('/security/toggle', [ApiController::class, 'setToggle'])->name('aCloudflare.security_toggle');
Route::post('/security/ip/place', [ApiController::class, 'placeIp'])->name('aCloudflare.security_ip_place');
Route::post('/security/ip/lift', [ApiController::class, 'liftIp'])->name('aCloudflare.security_ip_lift');
Route::post('/security/suggestion/accept', [ApiController::class, 'acceptSuggestion'])->name('aCloudflare.security_suggestion_accept');
Route::post('/security/suggestion/dismiss', [ApiController::class, 'dismissSuggestion'])->name('aCloudflare.security_suggestion_dismiss');
Route::post('/redirects/save', [ApiController::class, 'saveRedirect'])->name('aCloudflare.redirects_save');
Route::post('/redirects/delete', [ApiController::class, 'deleteRedirect'])->name('aCloudflare.redirects_delete');
Route::post('/redirects/apply', [ApiController::class, 'applyRedirects'])->name('aCloudflare.redirects_apply');
Route::post('/redirects/remove', [ApiController::class, 'removeRedirects'])->name('aCloudflare.redirects_remove');
Route::post('/redirects/suggestion/accept', [ApiController::class, 'acceptRedirectSuggestion'])->name('aCloudflare.redirects_suggestion_accept');
Route::post('/redirects/suggestion/dismiss', [ApiController::class, 'dismissRedirectSuggestion'])->name('aCloudflare.redirects_suggestion_dismiss');
