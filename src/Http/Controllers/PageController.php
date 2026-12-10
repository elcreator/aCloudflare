<?php

namespace Elcreator\aCloudflare\Http\Controllers;

use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Ui;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;

/**
 * The module page: server-rendered Blade (no evo-ui needed), with a small script that posts the
 * actions to the JSON endpoints under the page's own URL (the module prefix is a hash: the
 * base URL comes from the request, never hardcoded).
 */
final class PageController extends Controller
{
    public function index(Request $request): string
    {
        try {
            $data = $this->actions()->status();
        } catch (ActionException) {
            return View::make('aCloudflare::denied')->render();
        }

        // Stale figures are fetched after this response; the page shows what is stored.
        GraphQl::make()->refreshLater();

        return View::make('aCloudflare::page', [
            'd' => $data,
            // Path only: behind Flexible SSL the origin sees http, and an absolute http URL would be mixed content.
            'baseUrl' => rtrim($request->getBaseUrl() . $request->getPathInfo(), '/'),
            'csrf' => self::csrfToken(),
            'evoUi' => Ui::hasEvoUi(),
            'theme' => Ui::evoTheme(),
        ])->render();
    }
}
