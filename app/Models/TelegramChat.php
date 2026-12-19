<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Чат Telegram, подписанный на уведомления клиента. */
class TelegramChat extends Model
{
    /** Notification modes: key => English label (translated via lang/*.json — see modes()). */
    public const MODES = [
        'found' => 'Only when addresses with a balance are found',
        'all' => 'After every finished check',
    ];

    public const LOCALES = ['en', 'ru'];

    protected $fillable = ['api_key_id', 'chat_id', 'title', 'notify', 'locale'];

    /** @return array<string, string> mode => label in the current (or given) language */
    public static function modes(?string $locale = null): array
    {
        return array_map(fn (string $label) => __($label, [], $locale), self::MODES);
    }

    protected function casts(): array
    {
        return ['chat_id' => 'integer'];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
