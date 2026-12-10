<?php

namespace Elcreator\aCloudflare\Http\Controllers;

use Illuminate\Support\Facades\View;

/**
 * The module page. A placeholder until the settings page lands.
 */
final class PageController
{
    public function index(): string
    {
        $allowed = function_exists('evo') && evo()->hasPermission('acloudflare');

        return View::make($allowed ? 'aCloudflare::page' : 'aCloudflare::denied')->render();
    }
}
