<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lookup extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['address', 'valid', 'network', 'type', 'found', 'balance', 'source', 'api_key_id', 'ip'];

    protected function casts(): array
    {
        return [
            'valid' => 'boolean',
            'found' => 'boolean',
        ];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
