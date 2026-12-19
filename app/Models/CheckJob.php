<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Проверка файлом: загрузка частями → обработка в Go → результат на 7 дней (присланный список Go удаляет сразу после проверки). */
class CheckJob extends Model
{
    public const KEEP_DAYS = 7;

    protected $fillable = ['api_key_id', 'filename', 'size'];

    protected function casts(): array
    {
        return [
            'size' => 'integer', 'uploaded' => 'integer', 'groups' => 'integer', 'processed_bytes' => 'integer',
            'lines' => 'integer', 'valid' => 'integer', 'found' => 'integer', 'btc_sat' => 'integer',
            'found_size' => 'integer', 'all_size' => 'integer',
            'started_at' => 'datetime', 'finished_at' => 'datetime',
        ];
    }

    public function groupRows(): HasMany
    {
        return $this->hasMany(CheckJobGroup::class)->orderBy('idx');
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    public static function root(): string
    {
        return storage_path('app/jobs');
    }

    public function dir(): string
    {
        return self::root().'/'.$this->id;
    }

    public function inputPath(): string
    {
        return $this->dir().'/input';
    }

    public function resultPath(string $kind): string
    {
        return $this->dir().'/'.($kind === 'found' ? 'found' : 'all').'.csv.gz';
    }

    public function progress(): float
    {
        return match ($this->status) {
            'uploading' => $this->size ? $this->uploaded / $this->size : 0,
            'processing' => $this->size ? min(1, $this->processed_bytes / $this->size) : 0,
            'done' => 1.0,
            default => 0.0,
        };
    }

    public function toStatus(): array
    {
        return [
            'id' => $this->id, 'status' => $this->status, 'filename' => $this->filename,
            'groups' => $this->groups, // null — без групп
            'size' => $this->size, 'uploaded' => $this->uploaded, 'progress' => round($this->progress(), 4),
            'lines' => $this->lines, 'valid' => $this->valid, 'found' => $this->found,
            'btc' => \App\Support\Btc::short($this->btc_sat), 'eth' => \App\Support\Eth::short((string) $this->eth_wei),
            'btc_sat' => (int) $this->btc_sat, 'eth_wei' => (string) ($this->eth_wei ?: '0'), // точные суммы
            'error' => $this->error,
            'created_at' => $this->created_at?->toIso8601String(), 'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
