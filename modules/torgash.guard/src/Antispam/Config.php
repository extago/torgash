<?php

namespace Torgash\Guard\Antispam;

use App\Core\Settings\SettingsManager;
use App\Core\Support\FormGuard;

/**
 * What the antispam does, as plain settings of this module with a screen of
 * their own (Security → Antispam): a score per rule and a list of words do not
 * fit a settings page. Being settings, every change of them is in the audit.
 */
class Config
{
    public const OFF = 'off';

    public const WATCH = 'watch';

    public const ON = 'on';

    public const SILENT = 'silent';

    public const NOTICE = 'notice';

    /** What a set carries. The mode and the forms are the shop's own and stay. */
    public const ACTIONS = [
        'antispam_hold' => 50,
        'antispam_spam' => 100,
        'antispam_answer' => self::SILENT,
        // 0 = never, 1 = at once, N = after N caught messages in a day.
        'antispam_ban_after' => 0,
        'antispam_ban_hours' => 24,
        'antispam_keep' => true,
    ];

    public const DEFAULTS = self::ACTIONS + [
        'antispam_mode' => self::WATCH,
        'antispam_forms' => null,
        'antispam_keep_days' => 30,
    ];

    public static function get(string $key): mixed
    {
        return setting('torgash.guard', $key, self::DEFAULTS[$key] ?? null) ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function set(string $key, mixed $value): void
    {
        app(SettingsManager::class)->set('torgash.guard', $key, $value);
    }

    public static function mode(): string
    {
        $mode = (string) self::get('antispam_mode');

        return in_array($mode, [self::OFF, self::WATCH, self::ON], true) ? $mode : self::WATCH;
    }

    /**
     * The forms it can read. Not the checkout: an order is never refused over
     * the words in it, and "thank you, accepted" would be a lie about money.
     * Nor the two where nobody writes anything: the newsletter's one address
     * and the request for a sign-in code.
     *
     * @return array<string, string>
     */
    public static function forms(): array
    {
        return array_diff_key(FormGuard::forms(), ['checkout' => 1, 'newsletter' => 1, 'account.code' => 1]);
    }

    /** Every form until the shop has chosen: a form added later is guarded too. */
    public static function covers(string $form): bool
    {
        $chosen = self::get('antispam_forms');

        return array_key_exists($form, self::forms()) && (! is_array($chosen) || in_array($form, $chosen, true));
    }

    /** @return array<string, mixed> the values a set is made of, as they stand */
    public static function actions(): array
    {
        $now = [];

        foreach (self::ACTIONS as $key => $default) {
            $value = self::get($key);
            $now[$key] = is_bool($default) ? (bool) $value : (is_int($default) ? (int) $value : (string) $value);
        }

        return $now;
    }
}
