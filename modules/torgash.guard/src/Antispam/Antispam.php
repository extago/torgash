<?php

namespace Torgash\Guard\Antispam;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;
use Torgash\Guard\Blocking\Blocks;
use Torgash\Guard\Blocking\Signals;
use Torgash\Guard\Models\Block;
use Torgash\Guard\Models\SpamMessage;

/**
 * What is done about a message that reads like spam.
 *
 * An answer to `core.form.check`, so every public form that asks core's
 * `FormGuard` is covered without knowing this exists. Two thresholds: from the
 * lower one a message is DOUBTFUL and is held for a person to read — never
 * refused, never banned; from the upper one it is spam, and the shop chose
 * what that costs.
 *
 * **Nothing doubtful is lost in silence.** Holding needs a form that can be
 * restored (`about.restore`) and a list to hold it in: where either is missing
 * a doubtful message simply goes through.
 */
class Antispam
{
    /** Rows one client may add a day: the list must not grow with the attack. */
    protected const MAX_ROWS = 20;

    protected const DAY = 86400;

    public function __construct(protected Judge $judge) {}

    /**
     * @param  array{fields?: list<array<string, mixed>>, restore?: \Closure}  $about
     * @return array{silent?: bool, message?: string, by: string}|null
     */
    public function check(Request $request, string $form, array $about = []): ?array
    {
        $mode = Config::mode();

        if ($mode === Config::OFF || ! Config::covers($form) || $request->user()?->roles()->exists()) {
            return null;
        }

        try {
            return $this->answer($request, $form, $about, $mode === Config::WATCH);
        } catch (Throwable $e) {
            // A guard that breaks lets the customer through, and says so.
            report($e);

            return null;
        }
    }

    /**
     * @param  array{fields?: list<array<string, mixed>>, restore?: \Closure}  $about
     * @return array{silent?: bool, message?: string, by: string}|null
     */
    protected function answer(Request $request, string $form, array $about, bool $watching): ?array
    {
        $fields = $about['fields'] ?? Judge::fields($request->all());
        $client = app(Blocks::class)->subject((string) $request->ip());
        $judged = $this->judge->judge($fields, $client);

        $this->judge->remember($fields, $client);

        $spam = max(1, (int) Config::get('antispam_spam'));
        $hold = max(1, (int) Config::get('antispam_hold'));

        if ($judged['score'] < min($hold, $spam)) {
            return null;
        }

        $isSpam = $judged['score'] >= $spam;
        $keep = (bool) Config::get('antispam_keep');
        $restore = $about['restore'] ?? null;

        if ($watching) {
            $this->keep($request, $form, $fields, $judged, $isSpam, watched: true);

            return null;
        }

        if (! $isSpam) {
            return $keep && $restore !== null && $this->keep($request, $form, $fields, $judged, false, $restore())
                ? ['silent' => true, 'by' => 'antispam']
                : null;
        }

        $banned = $this->ban($request, $judged['reasons'][0]['label'] ?? null);

        if ($keep) {
            $this->keep($request, $form, $fields, $judged, true, $restore ? $restore() : null, banned: $banned);
        }

        return Config::get('antispam_answer') === Config::NOTICE
            ? ['message' => __('The spam protection stopped this message. Take out the links and advertising, or contact us another way.'), 'by' => 'antispam']
            : ['silent' => true, 'by' => 'antispam'];
    }

    /** False when it was not written: this client has filled its share of the list. */
    protected function keep(Request $request, string $form, array $fields, array $judged, bool $spam, ?array $restore = null, bool $watched = false, bool $banned = false): bool
    {
        $key = 'guard:spam:rows:'.app(Blocks::class)->subject((string) $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ROWS)) {
            return false;
        }

        RateLimiter::hit($key, self::DAY);

        SpamMessage::create([
            'form' => mb_substr($form, 0, 60),
            'verdict' => $spam ? SpamMessage::SPAM : SpamMessage::HOLD,
            'score' => $judged['score'],
            'reasons' => $judged['reasons'],
            'content' => self::content($fields),
            'restore' => $restore === null ? null : $restore + ['created_at' => now()->toDateTimeString()],
            'text_hash' => Judge::hash($fields),
            'ip' => $request->ip(),
            'user_id' => $request->user()?->getKey(),
            'watched' => $watched,
            'banned' => $banned,
        ]);

        return true;
    }

    /**
     * The shop said "ban", so this one is applied even while blocking only
     * watches — a decision, like a block by hand. Not with blocking switched
     * off, never a signed-in customer, and never a private address (a shop
     * behind an untrusted proxy would ban everybody).
     */
    protected function ban(Request $request, ?string $why): bool
    {
        $after = (int) Config::get('antispam_ban_after');
        $blocks = app(Blocks::class);

        if ($after < 1 || $blocks->mode() === Blocks::OFF || $blocks->exempt($request) || ! $request->ip()) {
            return false;
        }

        $key = self::key($blocks->subject((string) $request->ip()));
        RateLimiter::hit($key, self::DAY);

        return RateLimiter::attempts($key) >= $after
            && $this->block((string) $request->ip(), (int) RateLimiter::attempts($key), $why);
    }

    protected function block(string $ip, int $times, ?string $why = null): bool
    {
        return (bool) app(Blocks::class)->block($ip, Signals::SPAM, array_filter([
            'decided' => true,
            'minutes' => max(1, (int) Config::get('antispam_ban_hours')) * 60,
            'signals' => [Signals::SPAM => $times],
            // English, translated where it is printed, like every automatic note.
            'note' => $why,
        ]))?->isEnforced();
    }

    /**
     * "Not spam": the message goes where it was sent, its author is let back
     * in and the text stops being known. Once — a second press changes nothing.
     */
    public function clear(SpamMessage $row): bool
    {
        // Claimed first, in one statement: two managers pressing at once would
        // otherwise create the enquiry twice.
        if (! SpamMessage::whereKey($row->getKey())->whereNull('cleared_at')->update(['cleared_at' => now()])) {
            return false;
        }

        if ($row->restore !== null) {
            try {
                $url = hook_filter('core.form.restore', null, ['form' => $row->form, 'data' => $row->restore]);
            } catch (Throwable $e) {
                SpamMessage::whereKey($row->getKey())->update(['cleared_at' => null]);

                throw $e;
            }

            SpamMessage::whereKey($row->getKey())->update(['restored_url' => is_string($url) ? mb_substr($url, 0, 255) : null]);
        }

        if ($row->ip) {
            $blocks = app(Blocks::class);

            // Only a ban of ours: somebody's password guessing is not forgiven here.
            if (Block::where('ip', $blocks->subject($row->ip))->active()->value('reason') === Signals::SPAM) {
                $blocks->release($row->ip);
            }

            RateLimiter::clear(self::key($blocks->subject($row->ip)));
        }

        $row->refresh();

        return true;
    }

    /**
     * A member of staff says a message that got through is spam: the same text
     * is caught from now on, and its sender banned if the shop bans at all.
     *
     * @param  list<array{key: string, label: string, type: string, value: string}>  $fields
     */
    public function mark(string $form, array $fields, ?string $ip, ?string $by): void
    {
        $banned = $ip && (int) Config::get('antispam_ban_after') > 0
            && app(Blocks::class)->mode() !== Blocks::OFF && $this->block($ip, 1);

        SpamMessage::create([
            'form' => mb_substr($form, 0, 60),
            'verdict' => SpamMessage::SPAM,
            'score' => 0,
            'reasons' => [],
            'content' => self::content($fields),
            'text_hash' => Judge::hash($fields),
            'ip' => $ip,
            'banned' => $banned,
            'marked_by' => $by ?: '—',
        ]);
    }

    public static function key(string $subject): string
    {
        return 'guard:spam:'.$subject;
    }

    /** @return list<array{label: string, value: string}> */
    protected static function content(array $fields): array
    {
        return array_values(array_map(
            fn (array $field) => ['label' => (string) $field['label'], 'value' => mb_substr(mb_scrub((string) $field['value'], 'UTF-8'), 0, 5000)],
            array_filter($fields, fn (array $field) => trim((string) $field['value']) !== ''),
        ));
    }
}
