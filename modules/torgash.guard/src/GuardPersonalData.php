<?php

namespace Torgash\Guard;

use App\Core\Privacy\PersonalData;
use Carbon\CarbonInterface;
use App\Core\Privacy\Subject;
use Illuminate\Database\Eloquent\Builder;
use Torgash\Guard\Models\AuditEntry;
use Torgash\Guard\Models\SpamMessage;

/**
 * The audit trail in core's personal-data registry (PLAN §49). Who changed
 * what stays — that is the trail's whole point — but the IP address it was
 * done from is personal data, and old enough it says nothing an investigation
 * still needs.
 *
 * Messages the antispam caught hold whatever was typed: a name, a phone, the
 * text. They go by themselves after the days the shop keeps them, and an
 * account's own are exported and erased with it.
 */
class GuardPersonalData
{
    public static function register(PersonalData $registry): void
    {
        $registry->register('guard_ip', [
            'label' => 'IP addresses in the audit trail',
            'default_days' => 180,
            'retention' => fn (CarbonInterface $before) => AuditEntry::where('created_at', '<', $before)
                ->whereNotNull('ip')->update(['ip' => null]),
        ]);

        $registry->register('guard_spam', [
            'label' => 'Messages the antispam caught',
            'export' => fn (Subject $s) => self::spam($s)->orderBy('id')->get()->map(fn (SpamMessage $m) => [
                'written_at' => $m->created_at?->toIso8601String(),
                'form' => $m->form,
                'text' => array_column($m->content, 'value', 'label'),
            ])->all(),
            'erase' => fn (Subject $s) => self::spam($s)->delete(),
        ]);
    }

    /** The account's, or one that has the person's email or phone typed in it. */
    protected static function spam(Subject $subject): Builder
    {
        return SpamMessage::query()->where(function (Builder $q) use ($subject) {
            $q->whereRaw('false');

            if ($subject->user) {
                $q->orWhere('user_id', $subject->user->id);
            }

            foreach ($subject->emails as $email) {
                $q->orWhereRaw('position(? in lower(content::text)) > 0', [$email]);
            }

            foreach ($subject->phones as $phone) {
                if (strlen($phone) >= 9) {
                    $q->orWhereRaw("position(? in regexp_replace(content::text, '\\D', '', 'g')) > 0", [substr($phone, -9)]);
                }
            }
        });
    }
}
