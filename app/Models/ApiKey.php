<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ApiKey extends Model
{
    public const PREFIX = 'wc_';

    protected $fillable = ['name', 'email', 'active', 'expires_at', 'trial_days', 'notes'];

    protected $hidden = ['key_hash', 'invite_hash'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'activated_at' => 'datetime',
            'trial_days' => 'integer',
        ];
    }

    public function usage(): HasMany
    {
        return $this->hasMany(ApiUsage::class);
    }

    /** Кошельки, которые проверял этот клиент (с последним балансом). */
    public function telegramChats(): HasMany
    {
        return $this->hasMany(TelegramChat::class);
    }

    public function checkedWallets(): HasMany
    {
        return $this->hasMany(CheckedWallet::class);
    }

    protected static function booted(): void
    {
        // Удалили ключ — убираем и его «проверенные кошельки» (внешнего ключа нет: 0 = без ключа).
        static::deleted(fn (ApiKey $key) => CheckedWallet::where('api_key_id', $key->id)->delete());
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Создаёт новый секрет и записывает в модель только его хэш.
     * Открытый ключ возвращается один раз — показать клиенту и забыть.
     */
    public function issueSecret(): string
    {
        $plain = self::PREFIX.Str::random(40);
        $this->key_prefix = substr($plain, 0, 10);
        $this->key_hash = self::hash($plain);

        return $plain;
    }

    /**
     * Новая ссылка-приглашение (старая перестаёт работать). Ссылка же — вход в кабинет.
     * В базе только sha256, сама ссылка показывается один раз.
     */
    public function issueInvite(): string
    {
        $token = Str::random(48);
        $this->invite_hash = self::hash($token);

        return route('invite', $token);
    }

    public static function findByInvite(string $token): ?self
    {
        return static::where('invite_hash', self::hash($token))->first();
    }

    /** Первый вход по приглашению: запускаем пробный период. */
    public function activate(): void
    {
        if ($this->activated_at !== null) {
            return;
        }
        $this->activated_at = now();
        if ($this->trial_days && $this->expires_at === null) {
            $this->expires_at = now()->addDays($this->trial_days);
        }
        $this->save();
    }

    /** Пробный: доступ не продлевали дальше пробного срока. */
    public function isTrial(): bool
    {
        return $this->trial_days !== null && $this->activated_at !== null && $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo($this->activated_at->copy()->addDays($this->trial_days));
    }

    public function isUsable(): bool
    {
        return $this->active && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /** Адресов проверено с начала текущего месяца (UTC — как считает Go API). */
    public function usedThisMonth(): int
    {
        return (int) $this->usage()->where('day', '>=', now('UTC')->startOfMonth()->toDateString())->sum('addresses');
    }
}
