<?php

/**
 * The module's routes, relative to the group `registerRoutingModule()` opens (the `mgr`
 * middleware is already applied). The prefix is a hash of the module name: never hardcode it.
 */

use Elcreator\aCloudflare\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PageController::class, 'index'])->name('aCloudflare.index');
