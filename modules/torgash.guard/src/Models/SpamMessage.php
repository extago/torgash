<?php

namespace Torgash\Guard\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One caught message (`m_guard_spam`).
 *
 * @property string $form
 * @property string $verdict
 * @property int $score
 * @property list<array{rule: string, label: string, score: int, found: ?string}> $reasons
 * @property list<array{label: string, value: string}> $content
 * @property array|null $restore
 */
class SpamMessage extends Model
{
    public const HOLD = 'hold';

    public const SPAM = 'spam';

    /** What the audit trail calls one of these (translated through the lang files). */
    public static function auditLabel(): string
    {
        return 'Caught message';
    }

    protected $table = 'm_guard_spam';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reasons' => 'array',
            'content' => 'array',
            'restore' => 'array',
            'watched' => 'boolean',
            'banned' => 'boolean',
            'cleared_at' => 'datetime',
        ];
    }
}
