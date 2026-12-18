<?php

namespace Torgash\Guard\Antispam;

use App\Core\Http\ForeignHost;
use App\Models\Storefront;
use Illuminate\Support\Facades\Cache;
use Normalizer;
use Torgash\Guard\Models\SpamMessage;

/**
 * Reads what was typed and says how much it looks like spam.
 *
 * A SCORE and not a verdict per rule, because no single sign is proof: a
 * customer sends a link to the product they found elsewhere, a foreigner
 * writes in English, somebody's caps lock is on. Together the same signs are
 * an advert. It only reads: nothing here writes, bans or answers
 * ({@see Antispam}), which is what lets the settings screen try a message.
 */
class Judge
{
    /** Shorter than this, two people saying the same is not a mailing. */
    protected const DUPLICATE_LENGTH = 40;

    protected const DUPLICATE_SECONDS = 604800;

    /** Longest text a rule reads; forms take 5000 at most. */
    protected const MAX_LENGTH = 10000;

    /** Fields that hold a word or two about the person, by their usual keys. */
    protected const SHORT = ['name', 'customer_name', 'author_name', 'first_name', 'last_name', 'phone', 'city', 'company'];

    /** What a form sends that nobody typed. */
    protected const SERVICE = [
        '_token', '_method', 'reference_note', 'form_stamp', 'kind', 'subject_id', 'subject_type', 'page_url', 'target_type', 'target_id',
        'parent_id', 'product_id', 'qty', 'config', 'rating', 'criteria', 'recommend', 'will_return', 'consent', 'captcha', 'captcha_id', 'code', 'source',
    ];

    /** A bare domain counts only under one of these: "т.д" and "file.txt" are not sites. */
    protected const ZONES = 'com|net|org|info|biz|ru|su|ua|by|kz|uz|eu|de|pl|uk|us|in|cn|io|me|ph|ly|cc|co|gl|gd|gg|tv|to|ws|top|xyz|site|online|shop|store|club|link|click|pro|app|dev|bet|casino|vip|live|fun|icu|space|website|world|life|today|news|loan|win|bid|рф|укр|бел';

    /**
     * @param  list<array{key: string, label: string, type: string, value: string}>  $fields
     * @return array{score: int, reasons: list<array{rule: string, label: string, score: int, found: ?string}>}
     */
    public function judge(array $fields, ?string $client = null): array
    {
        $built = array_filter(Rules::built(), fn (array $rule) => $rule['on']);
        $hits = [];
        $hit = function (string $key, ?string $found = null) use (&$hits, $built) {
            if (isset($built[$key]) && ! isset($hits[$key])) {
                $hits[$key] = ['rule' => $key, 'label' => $built[$key]['label'], 'score' => (int) $built[$key]['score'], 'found' => $found];
            }
        };

        $allowed = Rules::lines((string) ($built['foreign_link']['value'] ?? ''));
        $hidden = Rules::lines((string) ($built['short_link']['value'] ?? ''));
        $message = '';
        $bare = '';
        $everything = '';
        $foreign = [];

        foreach ($fields as $field) {
            $text = $this->clean($field['value']);
            $everything .= "\n".$text;

            if ($text === '' || $field['type'] === 'email') {
                continue;
            }

            $short = $field['type'] === 'tel' || in_array($field['key'], self::SHORT, true);
            // "A link to the product" — asked for by the form itself.
            $asked = ! $short && $field['type'] !== 'textarea'
                && preg_match('/link|url|\bsite|ссылк|\bсайт|посилан/iu', $field['key'].' '.$field['label']) === 1;

            if (! $short) {
                $message .= "\n".$text;
                // In the field that asks for a link, the link IS what is said.
                $bare .= "\n".($asked ? $text : $this->withoutLinks($text));
            }

            foreach ($this->links($text) as $link) {
                if ($this->ours($link['host']) || $this->listed($link['host'], $allowed)) {
                    continue;
                }

                if ($this->listed($link['host'], $hidden)) {
                    $hit('short_link', $link['host']);
                    $hit('foreign_link', $link['host']);
                } elseif (! $asked) {
                    $hit('foreign_link', $link['host']);
                }

                // A company may well be called "Lamp.ru"; nobody is called https://….
                if ($short && $link['full']) {
                    $hit('field_link', $link['host']);
                }

                if (! $asked) {
                    $foreign[] = $link['host'];
                }
            }
        }

        if ($foreign !== [] && trim($message) !== '' && $this->letters($bare) < 3) {
            $hit('link_only', $foreign[0]);
        }

        if (count($foreign) >= 3) {
            $hit('many_links', (string) count($foreign));
        }

        if ($this->foreignAlphabet($bare)) {
            $hit('alphabet');
        }

        $upper = (int) preg_match_all('/\p{Lu}/u', $bare);
        $lower = (int) preg_match_all('/\p{Ll}/u', $bare);

        if ($upper + $lower >= 30 && $upper / ($upper + $lower) > 0.7) {
            $hit('caps');
        }

        foreach ($built as $key => $rule) {
            if (in_array($rule['type'], [Rules::WORDS, Rules::PATTERNS], true) && ($found = $this->find($rule['type'], (string) $rule['value'], $everything)) !== null) {
                $hit($key, $found);
            }
        }

        $hash = self::hash($fields);

        if ($client !== null && $this->cameFromAnother($fields, $client)) {
            $hit('duplicate');
        }

        if ($hash !== null && isset($built['known']) && SpamMessage::where('text_hash', $hash)
            ->where('verdict', SpamMessage::SPAM)->where('watched', false)->whereNull('cleared_at')->exists()) {
            $hit('known');
        }

        foreach (Rules::own() as $index => $rule) {
            if (($rule['on'] ?? true) && ($found = $this->find((string) $rule['type'], (string) $rule['value'], $everything)) !== null) {
                $hits['own.'.$index] = ['rule' => 'own', 'label' => (string) $rule['name'], 'score' => (int) $rule['score'], 'found' => $found];
            }
        }

        // The heaviest first: that is the one printed where there is room for one.
        usort($hits, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return ['score' => (int) array_sum(array_column($hits, 'score')), 'reasons' => $hits];
    }

    /**
     * What to read of a form that did not say it itself: every text in the
     * request but the engine's own.
     *
     * @param  array<string, mixed>  $input
     * @return list<array{key: string, label: string, type: string, value: string}>
     */
    public static function fields(array $input): array
    {
        $fields = [];

        foreach ($input as $key => $value) {
            if (is_string($value) && trim($value) !== '' && ! in_array($key, self::SERVICE, true)) {
                $fields[] = [
                    'key' => (string) $key,
                    'label' => match ($key) {
                        'name', 'customer_name', 'author_name' => __('Your name'),
                        'phone' => __('Phone'),
                        'email' => __('Email'),
                        'body', 'message' => __('Message'),
                        'pros' => __('What was good'),
                        'cons' => __('What was not'),
                        'city' => __('City'),
                        default => (string) $key,
                    },
                    'type' => match (true) {
                        $key === 'phone' => 'tel',
                        str_contains((string) $key, 'email') => 'email',
                        default => 'textarea',
                    },
                    'value' => $value,
                ];
            }
        }

        return $fields;
    }

    /** One text, however it is spaced, cased and punctuated. Null when it is too short to mean anything. */
    public static function hash(array $fields): ?string
    {
        $text = self::essence($fields);

        return mb_strlen($text) >= 15 ? sha1($text) : null;
    }

    /** Remember who sent this text, for the next one who does. */
    public function remember(array $fields, string $client): void
    {
        if (mb_strlen(self::essence($fields)) < self::DUPLICATE_LENGTH) {
            return;
        }

        $key = 'guard:text:'.self::hash($fields);
        $clients = (array) Cache::get($key, []);

        if (! in_array($client, $clients, true)) {
            Cache::put($key, array_slice([...$clients, $client], -5), self::DUPLICATE_SECONDS);
        }
    }

    protected function cameFromAnother(array $fields, string $client): bool
    {
        return mb_strlen(self::essence($fields)) >= self::DUPLICATE_LENGTH
            && array_diff((array) Cache::get('guard:text:'.self::hash($fields), []), [$client]) !== [];
    }

    protected static function essence(array $fields): string
    {
        $text = '';

        foreach ($fields as $field) {
            if (! in_array($field['type'], ['tel', 'email'], true) && ! in_array($field['key'], self::SHORT, true)) {
                $text .= mb_scrub((string) $field['value'], 'UTF-8');
            }
        }

        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
    }

    /** What the eye reads: invisible characters out, look-alike forms folded, "site[.]com" put back. */
    protected function clean(string $text): string
    {
        $text = mb_substr(mb_scrub($text, 'UTF-8'), 0, self::MAX_LENGTH);

        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        }

        $text = (string) preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{2060}\x{FEFF}]+/u', '', $text);

        return trim((string) preg_replace('/\s*[\[(]\s*(?:\.|dot|точка)\s*[\])]\s*/iu', '.', $text));
    }

    /** @return list<array{host: string, full: bool}> `full` when written as an address, not as a bare name */
    protected function links(string $text): array
    {
        preg_match_all($this->linkPattern(), $text, $matches, PREG_SET_ORDER);
        $links = [];

        foreach ($matches as $match) {
            $scheme = preg_match('~^[a-z]{3,6}://~i', $match[0]) === 1;
            $host = parse_url($scheme ? $match[0] : 'http://'.$match[0], PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $links[] = [
                    'host' => (string) preg_replace('/^www\./', '', mb_strtolower(rtrim($host, '.'))),
                    'full' => $scheme || stripos($match[0], 'www.') === 0 || str_contains($match[0], '/'),
                ];
            }
        }

        return $links;
    }

    protected function withoutLinks(string $text): string
    {
        return (string) preg_replace($this->linkPattern(), ' ', $text);
    }

    protected function linkPattern(): string
    {
        return '~(?:https?|ftp)://[^\s<>"\'\])]+'
            // Not the tail of an email address, and not cut short of its zone.
            .'|(?<![@\p{L}\d._/-])(?:[\p{L}\d](?:[\p{L}\d-]{0,61}[\p{L}\d])?\.){1,5}(?:'.self::ZONES.')(?![\p{L}\d@-]|\.[\p{L}\d])(?:/[^\s<>"\'\])]*)?~iu';
    }

    /** The shop itself, whichever of its addresses. */
    protected function ours(string $host): bool
    {
        return app(ForeignHost::class)->known($host);
    }

    /** @param  list<string>  $hosts */
    protected function listed(string $host, array $hosts): bool
    {
        foreach ($hosts as $known) {
            // Pasted as an address is fine too.
            $known = mb_strtolower((string) preg_replace('~^(?:https?://)?(?:www\.)?([^/\s]+).*$~iu', '$1', $known));

            if ($known !== '' && ($host === $known || str_ends_with($host, '.'.$known))) {
                return true;
            }
        }

        return false;
    }

    protected function letters(string $text): int
    {
        return (int) preg_match_all('/\p{L}/u', $text);
    }

    /** Enough letters to judge by, and none of them from the shop's alphabets. */
    protected function foreignAlphabet(string $text): bool
    {
        if ($this->letters($text) < 15) {
            return false;
        }

        $storefront = current_storefront();
        $locales = array_unique(array_filter([
            content_base_locale(),
            ...(array) ($storefront instanceof Storefront ? $storefront->locales : [app()->getLocale()]),
        ]));

        foreach ($locales as $locale) {
            $script = match (strtolower(substr((string) $locale, 0, 2))) {
                'ru', 'uk', 'be', 'bg', 'kk', 'ky', 'mk', 'mn', 'sr', 'tg' => '\p{Cyrillic}',
                'el' => '\p{Greek}',
                'he' => '\p{Hebrew}',
                'ar', 'fa', 'ur' => '\p{Arabic}',
                'hy' => '\p{Armenian}',
                'ka' => '\p{Georgian}',
                'th' => '\p{Thai}',
                'hi' => '\p{Devanagari}',
                'zh' => '\p{Han}',
                'ja' => '\p{Han}\p{Hiragana}\p{Katakana}',
                'ko' => '\p{Hangul}',
                default => '\p{Latin}',
            };

            if (preg_match('/['.$script.']/u', $text) === 1) {
                return false;
            }
        }

        return true;
    }

    /** The first line that is in the text, as it stands there; null when none is. */
    protected function find(string $type, string $value, string $text): ?string
    {
        foreach (Rules::lines($value) as $line) {
            $pattern = $type === Rules::PATTERNS
                ? Rules::pattern($line)
                : '~(?<![\p{L}\p{N}])'.preg_replace('/\s+/u', '\s+', preg_quote($line, '~')).'~iu';

            // False is a pattern that gave up (PCRE's own limit): not a hit.
            if (@preg_match($pattern, $text, $match) === 1) {
                return mb_substr(trim($match[0]), 0, 80);
            }
        }

        return null;
    }
}
