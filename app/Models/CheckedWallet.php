<?php

namespace App\Models;

use App\Support\Btc;
use App\Support\Eth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Кошелёк, который проверял клиент: последний известный баланс. Пишет Go API. */
class CheckedWallet extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'found' => 'boolean',
            'checks' => 'integer',
            'first_checked_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    public static function formatBalance(?string $network, mixed $raw): string
    {
        return $network === 'ethereum'
            ? Eth::fromWei((string) $raw).' ETH'
            : Btc::fromSatoshi((int) $raw).' BTC';
    }

    /**
     * Сумма по сети: каждый адрес один раз, даже если его проверяли несколько клиентов.
     *
     * @return array<string, array{addresses: int, total: string}>
     */
    public static function totals(?int $apiKeyId = null): array
    {
        $out = [];
        foreach (['bitcoin', 'ethereum'] as $network) {
            $q = static::query()->where('network', $network)
                ->when($apiKeyId !== null, fn (Builder $q) => $q->where('api_key_id', $apiKeyId));
            $sub = $q->selectRaw('address, MAX(balance) AS balance')->groupBy('address');
            $row = \DB::query()->fromSub($sub, 't')->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(balance), 0) AS total')->first();
            $out[$network] = ['addresses' => (int) $row->cnt, 'total' => (string) $row->total];
        }

        return $out;
    }
}
