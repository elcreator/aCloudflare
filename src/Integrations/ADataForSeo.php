<?php

namespace Elcreator\aCloudflare\Integrations;

use Illuminate\Contracts\Events\Dispatcher;

/**
 * aDataForSeo: after a one-click fix is applied, purge the pages it changed.
 *
 * PROPOSAL, not a confirmed hook: aDataForSeo was not checked for an event. `EVENT` is the name
 * aCloudflare asks it to fire, with `{document_id?, url?, urls?}`. A fix written through the
 * document manager already fires the document events, which {@see \Elcreator\aCloudflare\Listeners\DocumentEvents}
 * handles; this covers fixes that write elsewhere (TVs, settings).
 */
final class ADataForSeo extends Integration
{
    public const CLASS_NAME = 'Elcreator\aDataForSeo\aDataForSeoServiceProvider';

    public const EVENT = 'aDataForSeo.FixApplied';

    protected function detectClass(): string
    {
        return self::CLASS_NAME;
    }

    public function register(Dispatcher $events): void
    {
        $this->on($events, self::EVENT, fn ($payload = []) => $this->fixApplied($payload));
    }

    public function fixApplied(mixed $payload): void
    {
        $urls = [...self::strings(self::field($payload, 'url')), ...self::strings(self::field($payload, 'urls'))];
        $id = self::ids(self::field($payload, 'document_id'))[0] ?? null;

        if ($id !== null && ($url = $this->tree()->url($id)) !== null) {
            $urls[] = $url;
        }

        if ($urls !== []) {
            $this->collector()->add($urls, 'adataforseo', null, $id);
        }
    }
}
