<?php

namespace Torgash\Guard\Antispam;

/**
 * The signs a message is judged by: the built-in ones and the shop's own.
 *
 * Of a built-in rule only what DIFFERS from the factory is stored
 * (`antispam_rules`), so a list of words that grows with an update of the
 * engine reaches a shop that never touched it, and "back to default" is
 * forgetting the difference.
 */
class Rules
{
    public const CHECK = 'check';

    public const HOSTS = 'hosts';

    public const WORDS = 'words';

    public const PATTERNS = 'patterns';

    public const MAX_SCORE = 1000;

    /**
     * @return array<string, array{type: string, label: string, help: string, score: int, on: bool, value: string}>
     */
    public static function factory(): array
    {
        $rule = fn (string $type, int $score, string $label, string $help, array $lines = []) => [
            'type' => $type, 'label' => $label, 'help' => $help, 'score' => $score, 'on' => true, 'value' => implode("\n", $lines),
        ];

        return [
            'field_link' => $rule(self::CHECK, 100, 'A link in a name, phone or city',
                'No person writes a link there.'),
            'foreign_link' => $rule(self::HOSTS, 40, 'A link to another site',
                'Links to this shop never count. Nor do the sites listed here: marketplaces and price comparison sites, where a customer finds a product and asks about it. One per line, their subdomains included.',
                ['market.yandex.ru', 'ozon.ru', 'wildberries.ru', 'megamarket.ru', 'avito.ru', 'aliexpress.ru', 'aliexpress.com', 'hotline.ua', 'ek.ua', 'rozetka.com.ua', 'prom.ua', 'youtube.com', 'youtu.be', 'rutube.ru']),
            'link_only' => $rule(self::CHECK, 60, 'Nothing but a link',
                'A link to another site and not a word about what is wanted. Added to the rule above.'),
            'short_link' => $rule(self::HOSTS, 40, 'A link that hides where it leads',
                'Link shorteners and pages anybody can put up in a minute. Added to "A link to another site". One per line.',
                ['telegra.ph', 'graph.org', 'bit.ly', 'tinyurl.com', 'goo.gl', 'clck.ru', 'vk.cc', 'cutt.ly', 'is.gd', 'rb.gy', 't.co', 'ow.ly', 'shorturl.at', 'tiny.cc', 'rebrand.ly', 'sites.google.com', 'forms.gle']),
            'many_links' => $rule(self::CHECK, 30, 'Three links or more',
                'Links to other sites, counted in the whole message.'),
            'markup' => $rule(self::PATTERNS, 60, 'Markup of a link',
                'HTML or forum code typed into an ordinary field. One regular expression per line.',
                ['<a\s+href', '\[url[=\]]', '\[link[=\]]']),
            'alphabet' => $rule(self::CHECK, 30, 'Not one letter of the shop\'s languages',
                'The whole message is in an alphabet none of the storefront\'s languages uses. In a shop that also speaks English, English text never counts.'),
            'words' => $rule(self::WORDS, 40, 'Stop words: earnings, promotion, adult',
                'One word or phrase per line, all worth the same: however many are found, the points are added once. A word is found by its beginning: "casino" also finds "casinos". If the shop sells such goods, take their words out.',
                ['earn money', 'earnings', 'make money', 'passive income', 'get rich', 'opportunities', 'casino', 'betting', 'jackpot', 'bitcoin', 'crypto', 'forex', 'investment', 'investors',
                    'казино', 'ставки на спорт', 'букмекер', 'заработок', 'заработка', 'зарабатывай', 'зарабатывать', 'пассивный доход', 'легкие деньги', 'лёгкие деньги', 'биткоин', 'крипт', 'форекс', 'инвестиции',
                    'біткоїн', 'інвестиції', 'заробіток', 'заробляй', 'пасивний дохід',
                    'seo services', 'search engine optimization', 'backlink', 'guest post', 'increase traffic', 'first page of google', 'web design services', 'email marketing', 'buy followers',
                    'продвижение сайт', 'продвижению сайт', 'продвинем', 'раскрутка', 'раскрутим', 'сео продвижение', 'seo продвижение', 'seo-продвижение', 'база клиентов', 'базы клиентов', 'массовая рассылка', 'накрутка',
                    'просування сайт', 'розкрутка', 'база клієнтів', 'масова розсилка',
                    'viagra', 'cialis', 'porn', 'xxx', 'escort', 'onlyfans', 'dating site', 'sex dating',
                    'виагра', 'сиалис', 'порно', 'эскорт', 'интим услуги', 'секс знакомства', 'віагра', 'ескорт']),
            'sums' => $rule(self::PATTERNS, 30, 'Millions in foreign money',
                'Sums like $50,000,000. One regular expression per line.',
                ['[$€£]\s?\d{1,3}(?:[ ,.]\d{3}){2,}', '\d{1,3}(?:[ ,.]\d{3}){2,}\s?(?:[$€£]|usd|eur|dollars|долларов|доларів)', '[$€£]\s?\d+(?:[.,]\d+)?\s?(?:million|billion|mln|млн)']),
            'injection' => $rule(self::PATTERNS, 100, 'An attempt to break in',
                'Pieces of SQL, scripts and server paths. They do no harm here, what is typed is stored as text, but only a scanner sends them. One regular expression per line.',
                [
                    '\bunion\s+(?:all\s+)?select\b',
                    '[\'"]\s*\)?\s*(?:or|and)\s+[\'"(]?\d+[\'"]?\s*=\s*[\'"]?\d',
                    '[\'"]\s*(?:or|and)\s+[\'"][^\'"]*[\'"]\s*=\s*[\'"]',
                    ';\s*(?:drop|truncate|alter)\s+table\b',
                    '\b(?:pg_sleep|sleep|benchmark)\s*\(\s*\d',
                    '\bwaitfor\s+delay\b',
                    '\binformation_schema\b',
                    '<\s*(?:script|iframe|svg|img)\b[^>]*(?:>|on\w+\s*=)',
                    '\bjavascript\s*:\s*\w+\s*\(',
                    '(?:\.\./){2,}',
                    '/etc/passwd\b',
                    '\$\{jndi:',
                    '\{\{\s*\d+\s*\*\s*\d+',
                    '<\?php',
                ]),
            'duplicate' => $rule(self::CHECK, 50, 'The same text from another address',
                'Within a week, word for word. Short messages ("call me back") do not count.'),
            'known' => $rule(self::CHECK, 100, 'The same text was already spam',
                'It is in the list of caught messages, or a member of staff marked it. "Not spam" takes it back.'),
            'caps' => $rule(self::CHECK, 15, 'Almost all in capitals',
                'In a message of thirty letters or more.'),
        ];
    }

    /** @return array<string, array<string, mixed>> the built-in rules as this shop has them */
    public static function built(): array
    {
        $own = (array) (self::stored()['built'] ?? []);
        $rules = self::factory();

        foreach ($rules as $key => $rule) {
            $diff = array_intersect_key((array) ($own[$key] ?? []), ['on' => 1, 'score' => 1, 'value' => 1]);
            $rules[$key] = $diff + $rule;
            $rules[$key]['changed'] = $diff !== [];
        }

        return $rules;
    }

    /** @return list<array{name: string, type: string, value: string, score: int, on: bool}> */
    public static function own(): array
    {
        return array_values((array) (self::stored()['own'] ?? []));
    }

    /** @return array{built?: array<string, array<string, mixed>>, own?: list<array<string, mixed>>} */
    public static function stored(): array
    {
        return (array) setting('torgash.guard', 'antispam_rules', []);
    }

    /**
     * @param  array<string, array<string, mixed>>  $built  as they stand on the form
     * @param  list<array<string, mixed>>  $own
     */
    public static function save(array $built, array $own): void
    {
        $diffs = [];

        foreach (self::factory() as $key => $rule) {
            foreach (['on', 'score', 'value'] as $part) {
                if (array_key_exists($part, $built[$key] ?? []) && $built[$key][$part] !== $rule[$part]) {
                    $diffs[$key][$part] = $built[$key][$part];
                }
            }
        }

        Config::set('antispam_rules', ['built' => $diffs, 'own' => array_values($own)]);
    }

    /** One built-in rule as the engine ships it. */
    public static function reset(string $key): void
    {
        $stored = self::stored();
        unset($stored['built'][$key]);

        Config::set('antispam_rules', $stored + ['built' => [], 'own' => []]);
    }

    /** @return list<string> */
    public static function lines(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $value) ?: []), fn (string $line) => $line !== ''));
    }

    /** A line of a `patterns` rule as PCRE wants it. */
    public static function pattern(string $line): string
    {
        return '~'.str_replace('~', '\~', $line).'~iu';
    }

    /** The first line that is not a regular expression, or that matches anything at all. */
    public static function broken(string $value): ?string
    {
        foreach (self::lines($value) as $line) {
            if (@preg_match(self::pattern($line), '') !== 0) {
                return $line;
            }
        }

        return null;
    }
}
