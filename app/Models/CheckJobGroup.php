<?php

namespace App\Models;

use App\Support\Btc;
use App\Support\Eth;
use Illuminate\Database\Eloquent\Model;

/** Группа адресов из POST /api/v1/batches {"groups": [...]} и её итог (заполняет Go). */
class CheckJobGroup extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['idx' => 'integer', 'addresses' => 'integer', 'found' => 'integer', 'btc_sat' => 'integer'];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->ext_id, 'comment' => $this->comment,
            'addresses' => $this->addresses, 'found' => $this->found,
            'btc' => Btc::short($this->btc_sat), 'eth' => Eth::short((string) $this->eth_wei),
            'btc_sat' => $this->btc_sat, 'eth_wei' => (string) ($this->eth_wei ?: '0'),
        ];
    }
}
