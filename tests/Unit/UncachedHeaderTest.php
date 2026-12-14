<?php

use Elcreator\aCloudflare\Edge\UncachedHeader;

beforeEach(function () {
    $this->app = acfReset();
});

/** The header lines one page render sends, for a document and the stored flags by id. */
function acfUncachedSent(array $document, array $flags): array
{
    $sent = [];
    (new UncachedHeader(static fn () => $document, static fn (int $id) => $flags[$id] ?? null, static function (string $line) use (&$sent): void {
        $sent[] = $line;
    }))->handle();

    return $sent;
}

it('marks the page of a document Evo does not cache', function () {
    expect(acfUncachedSent(['id' => 8, 'type' => 'document', 'cacheable' => 0], [8 => '0']))->toBe(['X-Acf-Cache: bypass']);
});

it('reads the stored flag: a view-file template sets documentObject cacheable to 0 while it renders', function () {
    expect(acfUncachedSent(['id' => 4, 'type' => 'document', 'cacheable' => 0], [4 => 1]))->toBe([]);
});

it('leaves a product page alone, even when it is rendered over a start page Evo does not cache', function () {
    // sCommerce forwards to site_start and swaps documentObject for the product
    expect(acfUncachedSent(['id' => 501, 'type' => 'product', 'cacheable' => 1], [1 => 0, 501 => 0]))->toBe([]);
});

it('sends nothing when the document is unknown or the header is off', function () {
    expect(acfUncachedSent([], []))->toBe([])
        ->and(acfUncachedSent(['id' => 9, 'type' => 'document'], []))->toBe([]);

    config(['cms.settings.aCloudflare.rules.uncached_header' => false]);

    expect(acfUncachedSent(['id' => 8, 'type' => 'document'], [8 => 0]))->toBe([]);
});

it('listens on the page render event', function () {
    $sent = [];
    $events = $this->app->make('events');
    (new UncachedHeader(static fn () => ['id' => 8, 'type' => 'document'], static fn () => 0, static function (string $line) use (&$sent): void {
        $sent[] = $line;
    }))->register($events);

    $events->dispatch(UncachedHeader::EVENT, [['documentOutput' => '']]);

    expect($sent)->toBe(['X-Acf-Cache: bypass']);
});
