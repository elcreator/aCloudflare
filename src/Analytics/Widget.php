<?php

namespace Elcreator\aCloudflare\Analytics;

use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * The edge traffic widget on the manager home page (`OnManagerWelcomeHome`).
 *
 * The core replaces its own widget set with whatever listeners return (each answer is
 * unserialized and merged), so the answer is `serialize($p['widgets'] + $ours)`, never only ours,
 * and `null` (no answer) when the widget is hidden. The body is parsed again by the manager
 * (`parseText`, `makeTemplate`): every value goes through `escape_html_and_tags()`, and the markup
 * carries no brackets, braces, `<style>` or `<script>`.
 *
 * Figures come from the store only; a stale store is refreshed after the response.
 */
final class Widget
{
    public const EVENT = 'evolution.OnManagerWelcomeHome';

    public const KEY = 'acloudflare_edge';

    public function __construct(
        private ?GraphQl $graphql = null,
        private ?ZoneMap $zones = null,
        private ?TokenStore $tokens = null,
    ) {
    }

    public function register(object $events): void
    {
        $events->listen(self::EVENT, fn ($params = []) => $this->handle($params));
    }

    /** The serialized widget set, or null to leave the core's set alone. Never false, never throws. */
    public function handle(mixed $params): ?string
    {
        try {
            $ours = $this->widgets();

            if ($ours === []) {
                return null;
            }

            $widgets = is_array($params) && is_array($params['widgets'] ?? null) ? $params['widgets'] : [];

            return serialize($widgets + $ours);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, array<string, string>> empty when hidden */
    public function widgets(): array
    {
        if (!$this->visible()) {
            return [];
        }

        $graphql = $this->graphql ??= new GraphQl(null, $this->zones(), $this->tokens);
        $graphql->refreshLater();

        return [self::KEY => [
            'menuindex' => '25',
            'id' => self::KEY,
            'cols' => 'col-sm-12 col-lg-6',
            'icon' => self::icon(),
            'title' => self::esc(Lang::get('widget_title')),
            'body' => $this->body(GraphQl::stored()),
            'hide' => '0',
        ]];
    }

    /**
     * The dashboard wraps the value in `<i class="evo-icon …">` on 3.6 (Tabler classes from
     * manager-icons.css, no Font Awesome) and `<i class="fa …">` on 3.5.
     */
    public static function icon(?bool $evoIcons = null): string
    {
        if ($evoIcons === null) {
            $base = defined('EVO_BASE_PATH') ? rtrim((string) EVO_BASE_PATH, '/\\') : '';
            $manager = defined('MGR_DIR') ? trim((string) MGR_DIR, '/') : 'manager';
            $evoIcons = $base !== '' && is_file($base . '/' . $manager . '/media/style/common/icons/manager-icons.css');
        }

        return $evoIcons ? 'evo-icon-cloud' : 'fa fa-cloud';
    }

    /**
     * Shown to users with the `acloudflare` permission, with a zone mapped, unless the token is
     * known to lack Analytics (cached token check, or the last totals query refused).
     */
    public function visible(): bool
    {
        if (!Config::isEnabled() || !Config::analyticsWidget() || !Actions::may(Actions::VIEW)) {
            return false;
        }

        if ($this->zones()->zoneIds() === [] || GraphQl::denied()) {
            return false;
        }

        $check = (new TokenCheck($this->tokens ?? new TokenStore(), $this->zones()))->cached();

        return ($check['permissions']['analytics'] ?? null) !== false;
    }

    /** @param array<string, array<string, mixed>> $stored */
    private function body(array $stored): string
    {
        $zones = array_intersect_key($stored, array_flip($this->zones()->zoneIds()));
        $withData = array_filter($zones, static fn ($entry) => ($entry['periods'] ?? []) !== []);

        $errors = array_filter(array_map(static fn ($entry) => $entry['error'] ?? null, $zones));
        $error = $errors !== [] ? '<div class="text-danger small">' . self::esc((string) reset($errors)) . '</div>' : '';

        if ($withData === []) {
            return '<div style="padding: 1rem">' . self::esc(Lang::get($errors !== [] ? 'widget_failed' : 'widget_loading')) . $error . '</div>';
        }

        $rows = '';

        foreach (array_keys(GraphQl::PERIODS) as $period) {
            $sum = GraphQl::sum(array_map(static fn ($entry) => $entry['periods'][$period] ?? [], array_values($withData)));
            $label = 'analytics_period_' . $period;
            $rows .= '<tr><th>' . self::esc(Lang::get($label)) . '</th>'
                . '<td>' . self::esc(Format::count($sum['requests'])) . '</td>'
                . '<td>' . self::esc(Format::percent($sum['cache_ratio'])) . '</td>'
                . '<td>' . self::esc(Format::bytes($sum['cached_bytes'])) . '</td>'
                . '<td>' . self::esc(Format::count($sum['threats'])) . '</td></tr>';
        }

        $fetched = min(array_map(static fn ($entry) => (int) ($entry['fetched_at'] ?? 0), $withData));
        return '<div style="padding: .5rem 1rem">'
            . '<table class="table table-sm"><thead><tr><th></th>'
            . '<th>' . self::esc(Lang::get('analytics_requests')) . '</th>'
            . '<th>' . self::esc(Lang::get('analytics_cached_share')) . '</th>'
            . '<th>' . self::esc(Lang::get('analytics_bandwidth_saved')) . '</th>'
            . '<th>' . self::esc(Lang::get('analytics_threats')) . '</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<div class="text-muted small">' . self::esc(Lang::get('analytics_updated', ['at' => date('Y-m-d H:i', $fetched)])) . '</div>'
            . $error
            . '</div>';
    }

    /** `escape_html_and_tags()` (core 3.5.8+), else the same escaping done here. */
    public static function esc(mixed $value): string
    {
        if (function_exists('escape_html_and_tags')) {
            return escape_html_and_tags($value);
        }

        if (!is_scalar($value)) {
            return '';
        }

        return str_replace(['[', ']', '{', '}', '`'], ['&#91;', '&#93;', '&#123;', '&#125;', '&#96;'], htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }
}
