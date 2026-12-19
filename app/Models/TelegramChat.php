<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Чат Telegram, подписанный на уведомления клиента. */
class TelegramChat extends Model
{
    public const MODES = [
        'found' => 'Только когда нашлись адреса с балансом',
        'all' => 'О каждой законченной проверке',
    ];

    protected $fillable = ['api_key_id', 'chat_id', 'title', 'notify'];

    protected function casts(): array
    {
        return ['chat_id' => 'integer'];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
