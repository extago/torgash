<?php

namespace Torgash\Guard\Http\Admin;

use App\Core\Support\FormGuard;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Torgash\Guard\Antispam\Antispam;
use Torgash\Guard\Antispam\Config;
use Torgash\Guard\Antispam\Judge;
use Torgash\Guard\Antispam\Presets;
use Torgash\Guard\Antispam\Rules;
use Torgash\Guard\Blocking\Blocks;
use Torgash\Guard\Models\SpamMessage;

/**
 * Two screens of one thing: what the antispam caught, and what it goes by.
 */
class AntispamController extends Controller
{
    public const TABS = ['doubtful', 'spam', 'watched', 'cleared', 'all'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'all';
        $q = trim((string) $request->query('q', ''));

        $found = fn () => SpamMessage::query()->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
            ->whereRaw('content::text ilike ?', ['%'.addcslashes(trim((string) json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"'), '%_\\').'%'])
            ->orWhere('ip', 'ilike', '%'.addcslashes($q, '%_\\').'%')));

        $counts = [];
        foreach (self::TABS as $key) {
            $counts[$key] = $this->tab($found(), $key)->count();
        }

        $query = $this->tab($found(), $tab);

        return view('torgash.guard::admin.antispam.index', [
            'messages' => (clone $query)->orderByDesc('id')->paginate(30)->withQueryString(),
            'foundIds' => (clone $query)->orderByDesc('id')->limit(1000)->pluck('id')->all(),
            'tab' => $tab,
            'q' => $q,
            'counts' => $counts,
            'mode' => Config::mode(),
            'forms' => FormGuard::forms(),
        ]);
    }

    protected function tab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'doubtful' => $query->where('watched', false)->whereNull('cleared_at')->where('verdict', SpamMessage::HOLD),
            'spam' => $query->where('watched', false)->whereNull('cleared_at')->where('verdict', SpamMessage::SPAM),
            'watched' => $query->where('watched', true)->whereNull('cleared_at'),
            'cleared' => $query->whereNotNull('cleared_at'),
            default => $query,
        };
    }

    public function clear(SpamMessage $message, Antispam $antispam)
    {
        $antispam->clear($message);

        if ($message->restored_url) {
            return back()->with('status', __('Put back where it was sent.'))->with('status_url', $message->restored_url);
        }

        return back()->with('status', __('Not spam: the same text will not be caught as known any more.'));
    }

    public function bulk(Request $request, Antispam $antispam)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['clear', 'delete'])],
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        if ($data['action'] === 'delete') {
            // Without model events: the audit keeps a copy of a deleted row,
            // and the point here is that nobody's message is kept.
            SpamMessage::whereIn('id', $data['ids'])->delete();

            return back()->with('status', __('Deleted.'));
        }

        foreach (SpamMessage::whereIn('id', $data['ids'])->get() as $message) {
            $antispam->clear($message);
        }

        return back()->with('status', __('Marked as not spam. What could be put back is where it was sent.'));
    }

    public function rules()
    {
        return view('torgash.guard::admin.antispam.rules', [
            'mode' => Config::mode(),
            'forms' => Config::forms(),
            'covered' => array_values(array_filter(array_keys(Config::forms()), fn (string $form) => Config::covers($form))),
            'actions' => Config::actions(),
            'keepDays' => (int) Config::get('antispam_keep_days'),
            'built' => Rules::built(),
            'own' => Rules::own(),
            'sets' => Presets::shipped(),
            'saved' => Presets::saved(),
            'current' => Presets::current(),
            'before' => Presets::before(),
            'blockingOff' => app(Blocks::class)->mode() === Blocks::OFF,
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in([Config::OFF, Config::WATCH, Config::ON])],
            'forms' => 'nullable|array',
            'forms.*' => ['string', Rule::in(array_map('strval', array_keys(Config::forms())))],
            'hold' => 'required|integer|min:1|max:'.Rules::MAX_SCORE,
            'spam' => 'required|integer|min:1|max:'.Rules::MAX_SCORE.'|gte:hold',
            'answer' => ['required', Rule::in([Config::SILENT, Config::NOTICE])],
            'ban_after' => 'required|integer|min:0|max:20',
            'ban_hours' => 'required|integer|min:1|max:720',
            'keep_days' => 'required|integer|min:0|max:365',
            'rules' => 'nullable|array',
            'rules.*.score' => 'required|integer|min:0|max:'.Rules::MAX_SCORE,
            'rules.*.value' => 'nullable|string|max:20000',
            'own' => 'nullable|array|max:100',
            'own.*.name' => 'nullable|string|max:120',
            'own.*.type' => ['required', Rule::in([Rules::WORDS, Rules::PATTERNS])],
            'own.*.value' => 'nullable|string|max:20000',
            'own.*.score' => 'required|integer|min:0|max:'.Rules::MAX_SCORE,
        ], [], [
            'hold' => __('Doubtful from'),
            'spam' => __('Spam from'),
            'ban_hours' => __('Ban for, hours'),
        ]);

        $built = [];
        foreach (Rules::factory() as $key => $rule) {
            $typed = $data['rules'][$key] ?? null;

            if ($typed === null) {
                continue;
            }

            $built[$key] = ['on' => $request->boolean("rules.$key.on"), 'score' => (int) $typed['score']];

            if ($rule['type'] !== Rules::CHECK) {
                // As the browser sends it, against how the factory writes it.
                $built[$key]['value'] = implode("\n", Rules::lines((string) ($typed['value'] ?? '')));
                $this->refuseBroken($rule['type'], $built[$key]['value'], __($rule['label']));
            }
        }

        $own = [];
        foreach ($data['own'] ?? [] as $index => $typed) {
            $value = implode("\n", Rules::lines((string) ($typed['value'] ?? '')));

            // A row added and left empty is not a rule.
            if ($value === '') {
                continue;
            }

            $name = trim((string) ($typed['name'] ?? '')) ?: mb_substr(Rules::lines($value)[0], 0, 60);
            $this->refuseBroken($typed['type'], $value, $name);
            $own[] = ['name' => $name, 'type' => $typed['type'], 'value' => $value, 'score' => (int) $typed['score'], 'on' => $request->boolean("own.$index.on")];
        }

        Rules::save($built, $own);

        Config::set('antispam_mode', $data['mode']);
        // All of them ticked is "every form", so one added later is guarded too.
        $chosen = array_values($data['forms'] ?? []);
        Config::set('antispam_forms', count($chosen) === count(Config::forms()) ? null : $chosen);
        Config::set('antispam_hold', (int) $data['hold']);
        Config::set('antispam_spam', (int) $data['spam']);
        Config::set('antispam_answer', $data['answer']);
        Config::set('antispam_ban_after', (int) $data['ban_after']);
        Config::set('antispam_ban_hours', (int) $data['ban_hours']);
        Config::set('antispam_keep', $request->boolean('keep'));
        Config::set('antispam_keep_days', (int) $data['keep_days']);

        return redirect()->route('admin.guard.antispam.rules')->with('status', __('Saved.'));
    }

    protected function refuseBroken(string $type, string $value, string $name): void
    {
        if ($type === Rules::PATTERNS && ($line = Rules::broken($value)) !== null) {
            throw ValidationException::withMessages(['rules' => __('":name": this line is not a regular expression, or it matches any text at all: :line', ['name' => $name, 'line' => $line])]);
        }
    }

    public function reset(string $rule)
    {
        abort_unless(isset(Rules::factory()[$rule]), 404);
        Rules::reset($rule);

        return redirect()->to(route('admin.guard.antispam.rules').'#rule-'.$rule)->with('status', __('The rule is back to default.'));
    }

    public function apply(string $set)
    {
        abort_unless(Presets::apply($set) || Presets::applySaved($set), 404);

        return redirect()->route('admin.guard.antispam.rules')->with('status', __('The set is applied. What stood before can be brought back.'));
    }

    public function undo()
    {
        Presets::undo();

        return redirect()->route('admin.guard.antispam.rules')->with('status', __('Brought back.'));
    }

    public function remember(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:80']);
        Presets::remember(trim($data['name']));

        return redirect()->route('admin.guard.antispam.rules')->with('status', __('The set is saved.'));
    }

    public function forget(string $set)
    {
        Presets::forget($set);

        return redirect()->route('admin.guard.antispam.rules')->with('status', __('Deleted.'));
    }

    /** A message tried against the rules as SAVED: nothing is written, nobody is told. */
    public function try(Request $request, Judge $judge)
    {
        $data = $request->validate(['name' => 'nullable|string|max:190', 'text' => 'nullable|string|max:5000']);

        return view('torgash.guard::admin.antispam._tried', [
            'judged' => $judge->judge([
                ['key' => 'name', 'label' => '', 'type' => 'text', 'value' => (string) ($data['name'] ?? '')],
                ['key' => 'message', 'label' => '', 'type' => 'textarea', 'value' => (string) ($data['text'] ?? '')],
            ]),
            'hold' => (int) Config::get('antispam_hold'),
            'spam' => (int) Config::get('antispam_spam'),
        ]);
    }
}
