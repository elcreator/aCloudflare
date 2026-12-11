<?php

namespace Elcreator\aCloudflare\Integrations;

use Illuminate\Contracts\Events\Dispatcher;

/** The built-in soft adapters. */
final class Integrations
{
    /** @return list<Integration> */
    public static function all(): array
    {
        return [new SCommerce(), new SSeo(), new ADataForSeo(), new AImage()];
    }

    public static function register(Dispatcher $events): void
    {
        foreach (self::all() as $integration) {
            $integration->register($events);
        }
    }
}
