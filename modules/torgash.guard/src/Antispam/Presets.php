<?php

namespace Torgash\Guard\Antispam;

/**
 * Ready-made sets of rules and actions (`presets/antispam/*.json`), the shop's
 * own saved ones, and the way back.
 *
 * A shipped set replaces what is DONE and the built-in rules; the shop's own
 * rules, the mode and the forms stay. What stood before is kept
 * (`antispam_before`), so trying a set costs nothing.
 */
class Presets
{
    /** @return array<string, array{name: string, about: string, icon: string, actions: array<string, mixed>, rules: array<string, array<string, mixed>>}> */
    public static function shipped(): array
    {
        $sets = [];

        foreach (glob(dirname(__DIR__, 2).'/presets/antispam/*.json') ?: [] as $file) {
            $set = json_decode((string) file_get_contents($file), true);

            if (is_array($set)) {
                $sets[preg_replace('/^\d+-/', '', basename($file, '.json'))] = $set + ['about' => '', 'icon' => 'shield', 'actions' => [], 'rules' => []];
            }
        }

        return $sets;
    }

    /** @return array<string, array{name: string, at: string, state: array<string, mixed>}> */
    public static function saved(): array
    {
        return (array) setting('torgash.guard', 'antispam_saved', []);
    }

    public static function before(): ?array
    {
        $before = setting('torgash.guard', 'antispam_before');

        return is_array($before) && isset($before['state']) ? $before : null;
    }

    /** @return array{actions: array<string, mixed>, rules: array<string, mixed>} */
    public static function state(): array
    {
        $stored = Rules::stored();

        return ['actions' => Config::actions(), 'rules' => [
            'built' => (array) ($stored['built'] ?? []),
            'own' => array_values((array) ($stored['own'] ?? [])),
        ]];
    }

    /** Which shipped set this shop is on, untouched — or null. */
    public static function current(): ?string
    {
        $now = self::state();

        foreach (self::shipped() as $key => $set) {
            if ($now['actions'] == $set['actions'] + Config::ACTIONS && $now['rules']['built'] == $set['rules']) {
                return $key;
            }
        }

        return null;
    }

    public static function apply(string $key): bool
    {
        $set = self::shipped()[$key] ?? null;

        if ($set === null) {
            return false;
        }

        self::put(['actions' => $set['actions'], 'rules' => ['built' => $set['rules'], 'own' => Rules::own()]]);

        return true;
    }

    public static function applySaved(string $key): bool
    {
        $set = self::saved()[$key] ?? null;

        if ($set === null) {
            return false;
        }

        self::put($set['state']);

        return true;
    }

    /** Back to what stood before the last set — and pressed again, forward. */
    public static function undo(): bool
    {
        $before = self::before();

        if ($before === null) {
            return false;
        }

        self::put($before['state']);

        return true;
    }

    public static function remember(string $name): void
    {
        Config::set('antispam_saved', self::saved() + [
            'set-'.bin2hex(random_bytes(4)) => ['name' => $name, 'at' => now()->toIso8601String(), 'state' => self::state()],
        ]);
    }

    public static function forget(string $key): void
    {
        Config::set('antispam_saved', array_diff_key(self::saved(), [$key => 1]));
    }

    /** @param  array{actions?: array<string, mixed>, rules?: array<string, mixed>}  $state */
    protected static function put(array $state): void
    {
        $now = self::state();

        foreach (Config::ACTIONS as $key => $default) {
            Config::set($key, $state['actions'][$key] ?? $default);
        }

        Config::set('antispam_rules', ($state['rules'] ?? []) + ['built' => [], 'own' => []]);
        Config::set('antispam_before', ['at' => now()->toIso8601String(), 'state' => $now]);
    }
}
