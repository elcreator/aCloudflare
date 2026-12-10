<?php

namespace Elcreator\aCloudflare\Integrations;

use Illuminate\Contracts\Events\Dispatcher;

/**
 * sSeo: regenerated sitemap or saved settings purge `sitemap.xml`, `robots.txt` and `llms.txt`;
 * a new redirect purges its `old_url` (the edge may still hold the page that used to live there).
 *
 * PROPOSAL, not a confirmed hook: sSeo was not checked for events. The two string events below
 * are the names aCloudflare asks sSeo to fire; the redirect hook is the Eloquent `created` event
 * of a model class assumed to be `REDIRECT_MODEL`. Until confirmed, none of them may ever fire.
 */
final class SSeo extends Integration
{
    public const CLASS_NAME = 'Seiger\sSeo\sSeo';

    public const REDIRECT_MODEL = 'Seiger\sSeo\Models\sRedirect';

    public const EVENT_SITEMAP = 'sSeo.SitemapGenerated';

    public const EVENT_SETTINGS = 'sSeo.SettingsSaved';

    public const FILES = ['sitemap.xml', 'robots.txt', 'llms.txt'];

    protected function detectClass(): string
    {
        return self::CLASS_NAME;
    }

    protected function tables(): array
    {
        return ['s_redirects'];
    }

    public function register(Dispatcher $events): void
    {
        foreach ([self::EVENT_SITEMAP, self::EVENT_SETTINGS] as $event) {
            $this->on($events, $event, fn ($payload = []) => $this->filesChanged($payload));
        }

        $this->on($events, 'eloquent.created: ' . self::REDIRECT_MODEL, fn ($redirect = null) => $this->redirectAdded($redirect));
    }

    /** @param mixed $payload may name a `host` / `domain` (multisite) */
    public function filesChanged(mixed $payload): void
    {
        $host = self::strings(self::field($payload, 'host') ?? self::field($payload, 'domain'))[0] ?? null;

        // Relative: the purger puts them on `$host`, else on the site URL.
        $this->collector()->add(self::FILES, 'sseo', $host);
    }

    public function redirectAdded(mixed $redirect): void
    {
        $old = self::strings(self::field($redirect, 'old_url'));

        if ($old !== []) {
            $this->collector()->add($old, 'sseo_redirect');
        }
    }
}
