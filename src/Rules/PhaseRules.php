<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;

/**
 * Keeps the package's own rules of one ruleset phase (cache rules, WAF custom rules, rate
 * limiting) in line with a desired list, without ever sending a rule someone else made.
 *
 * Own rules are recognised by `ref` only. No entrypoint yet (404): one PUT with the desired rules
 * (nothing to overwrite). Otherwise per-rule POST / PATCH / DELETE. A new rule goes right after
 * the nearest earlier desired rule that exists, or first (`position.before = ""`), so the
 * desired order holds and a person's rules further down still run after ours.
 */
final class PhaseRules
{
    /** The fields that define a rule; the rest (id, version, last_updated) is Cloudflare's. */
    public const FIELDS = ['ref', 'description', 'expression', 'action', 'action_parameters', 'ratelimit', 'enabled'];

    public function __construct(private Client $client)
    {
    }

    /**
     * The zone's entrypoint ruleset of a phase, or null when there is none yet (a quiet 404).
     *
     * @throws ApiException
     */
    public function entrypoint(string $zone, string $phase): ?array
    {
        try {
            $result = $this->client->get('zones/' . $zone . '/rulesets/phases/' . $phase . '/entrypoint', [], false)->result;
        } catch (ApiException $e) {
            if ($e->httpStatus === 404) {
                return null;
            }

            Client::log($e);

            throw $e;
        }

        return is_array($result) ? $result : [];
    }

    /**
     * @param list<array<string, mixed>> $desired in order, each with a `ref` from `$refs`
     * @param list<string>|string $refs every ref this package owns in the phase (absent ones are
     *        deleted), or a ref prefix when the refs are made per item (one rule per redirect)
     * @return array{changes: array<string, string>, ruleset: array<string, mixed>, foreign: int}
     * @throws ApiException
     */
    public function sync(string $zone, string $phase, array $desired, array|string $refs): array
    {
        $base = 'zones/' . $zone . '/rulesets';
        $changes = [];
        $ruleset = $this->entrypoint($zone, $phase);

        if ($ruleset === null) {
            if ($desired !== []) {
                $answer = $this->client->put($base . '/phases/' . $phase . '/entrypoint', ['rules' => $desired])->result;
                $ruleset = is_array($answer) ? $answer : [];

                foreach ($desired as $rule) {
                    $changes[$rule['ref']] = 'created';
                }
            }

            return ['changes' => $changes, 'ruleset' => $ruleset ?? [], 'foreign' => 0];
        }

        $rulesetId = (string) ($ruleset['id'] ?? '');
        $mine = [];
        $foreign = 0;

        foreach (is_array($ruleset['rules'] ?? null) ? $ruleset['rules'] : [] as $rule) {
            if (self::owned($rule, $refs)) {
                $mine[] = $rule;
            } else {
                $foreign++;
            }
        }

        $wanted = [];

        foreach ($desired as $rule) {
            $wanted[$rule['ref']] = $rule;
        }

        $ids = [];
        $last = $ruleset;

        foreach ($mine as $rule) {
            $ref = (string) $rule['ref'];
            $id = (string) ($rule['id'] ?? '');

            // A rule no longer wanted, or a duplicate of one already kept.
            if (!isset($wanted[$ref]) || isset($ids[$ref])) {
                $last = $this->client->delete($base . '/' . $rulesetId . '/rules/' . $id)->result;
                $changes[$ref] = 'deleted';
                continue;
            }

            $ids[$ref] = $id;

            if (self::comparable($rule) !== self::comparable($wanted[$ref])) {
                $last = $this->client->patch($base . '/' . $rulesetId . '/rules/' . $id, $wanted[$ref])->result;
                $changes[$ref] = 'updated';
            }
        }

        $previous = null;

        foreach ($wanted as $ref => $rule) {
            if (!isset($ids[$ref])) {
                $position = $previous !== null && $ids[$previous] !== '' ? ['after' => $ids[$previous]] : ['before' => ''];
                $last = $this->client->post($base . '/' . $rulesetId . '/rules', $rule + ['position' => $position])->result;
                $ids[$ref] = self::idOf(is_array($last) ? $last : [], $ref);
                $changes[$ref] = 'created';
            }

            $previous = $ref;
        }

        return ['changes' => $changes, 'ruleset' => is_array($last) ? $last : $ruleset, 'foreign' => $foreign];
    }

    /** Whether a rule from Cloudflare carries one of the package's refs (or the ref prefix). */
    public static function owned(mixed $rule, array|string $refs): bool
    {
        if (!is_array($rule)) {
            return false;
        }

        $ref = (string) ($rule['ref'] ?? '');

        return is_string($refs) ? $refs !== '' && str_starts_with($ref, $refs) : in_array($ref, $refs, true);
    }

    /** The id of the rule with that ref in a ruleset answer ('' when absent). */
    public static function idOf(array $ruleset, string $ref): string
    {
        foreach (is_array($ruleset['rules'] ?? null) ? $ruleset['rules'] : [] as $rule) {
            if (is_array($rule) && ($rule['ref'] ?? '') === $ref) {
                return (string) ($rule['id'] ?? '');
            }
        }

        return '';
    }

    /**
     * The defining fields, key-sorted, so a rule read back compares equal to the one built
     * when nothing changed.
     *
     * @return array<string, mixed>
     */
    public static function comparable(array $rule): array
    {
        $keep = array_intersect_key($rule, array_flip(self::FIELDS));
        $keep['enabled'] = (bool) ($keep['enabled'] ?? true);

        return self::sortKeys($keep);
    }

    private static function sortKeys(array $value): array
    {
        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        return $value;
    }
}
