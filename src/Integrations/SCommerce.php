<?php

namespace Elcreator\aCloudflare\Integrations;

use Elcreator\aCloudflare\Support\Config;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * sCommerce: a product save, content save, duplicate or stock change purges the product page,
 * its category pages and their parent listings, and the home page.
 *
 * The event names come from the roadmap; their payloads were not checked against sCommerce, so
 * they are read defensively: `product` (model or array; else the payload itself) with
 * `link`/`url`, and categories as `categories`/`category` ids or models (Evo documents).
 */
final class SCommerce extends Integration
{
    public const CLASS_NAME = 'Seiger\sCommerce\sCommerce';

    public const EVENTS = [
        'sCommerceAfterProductSave',
        'sCommerceAfterProductContentSave',
        'sCommerceAfterProductDuplicate',
        'sCommerce.ProductStockChanged',
    ];

    protected function detectClass(): string
    {
        return self::CLASS_NAME;
    }

    protected function tables(): array
    {
        return ['s_products'];
    }

    public function register(Dispatcher $events): void
    {
        foreach (self::EVENTS as $event) {
            // Fired through invokeEvent (`evolution.` prefix) or as a plain string event.
            foreach (['evolution.' . $event, $event] as $name) {
                $this->on($events, $name, fn ($payload = []) => $this->productChanged($payload));
            }
        }
    }

    public function productChanged(mixed $payload): void
    {
        $product = self::field($payload, 'product') ?? $payload;
        $urls = [];

        foreach (['link', 'url'] as $key) {
            foreach (self::strings(self::field($product, $key)) as $url) {
                $urls[] = $url;
            }
        }

        $categories = [];

        foreach ([$payload, $product] as $source) {
            foreach (['categories', 'category'] as $key) {
                $categories = [...$categories, ...self::ids(self::field($source, $key))];
            }
        }

        $categories = array_values(array_unique($categories));
        $listings = $categories;

        foreach ($categories as $id) {
            $listings = [...$listings, ...$this->tree()->ancestors($id)];
        }

        $listingUrls = $this->tree()->urlsOf(array_unique($listings));

        if ($urls === [] && $listingUrls === []) {
            return;
        }

        $urls[] = $this->tree()->siteWide(null)[0];

        // The categories with every facet (/category/color=red/) and page (?page=2) of them; the
        // product's own query variants when the site caches pages per GET parameters.
        if (Config::purgePrefixes()) {
            $this->collector()->prefix([...$listingUrls, ...(Config::purgeQueryVariants() ? $urls : [])], 'scommerce');
        } else {
            $urls = [...$urls, ...$listingUrls];
        }

        // No document id: a product id is not an Evo document.
        $this->collector()->add($urls, 'scommerce');
    }
}
