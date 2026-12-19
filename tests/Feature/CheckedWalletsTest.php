<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\CheckedWallet;
use App\Support\Eth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CheckedWalletsTest extends TestCase
{
    use RefreshDatabase;

    private function key(string $name): ApiKey
    {
        $k = new ApiKey(['name' => $name]);
        $k->issueSecret();
        $k->save();

        return $k;
    }

    public function test_totals_count_each_address_once(): void
    {
        $a = $this->key('A');
        $b = $this->key('B');
        DB::table('checked_wallets')->insert([
            ['api_key_id' => $a->id, 'network' => 'bitcoin', 'address' => '34xp', 'balance' => 100, 'found' => true, 'checks' => 3],
            ['api_key_id' => $b->id, 'network' => 'bitcoin', 'address' => '34xp', 'balance' => 100, 'found' => true, 'checks' => 1], // тот же адрес у другого клиента
            ['api_key_id' => $a->id, 'network' => 'bitcoin', 'address' => 'bc1q', 'balance' => 5, 'found' => true, 'checks' => 1],
            ['api_key_id' => 0, 'network' => 'ethereum', 'address' => '0xBE0e', 'balance' => '1996008388804809924901602', 'found' => true, 'checks' => 1],
        ]);

        $all = CheckedWallet::totals();
        $this->assertSame(['addresses' => 2, 'total' => '105'], $all['bitcoin']);
        $this->assertSame('1996008.388804809924901602', Eth::fromWei($all['ethereum']['total']));

        $this->assertSame(['addresses' => 1, 'total' => '100'], CheckedWallet::totals($b->id)['bitcoin']);
        $this->assertSame(105, (int) $a->checkedWallets()->sum('balance'));
    }

    public function test_deleting_key_removes_its_checked_wallets(): void
    {
        $a = $this->key('A');
        DB::table('checked_wallets')->insert([
            ['api_key_id' => $a->id, 'network' => 'bitcoin', 'address' => '34xp', 'balance' => 1, 'found' => true, 'checks' => 1],
            ['api_key_id' => 0, 'network' => 'bitcoin', 'address' => '34xp', 'balance' => 1, 'found' => true, 'checks' => 1],
        ]);
        $a->delete();
        $this->assertSame(1, CheckedWallet::count());
    }

    public function test_wallet_base_tables_are_gone(): void
    {
        $this->assertFalse(\Schema::hasTable('wallets'));
        $this->assertFalse(\Schema::hasTable('eth_wallets'));
    }

    public function test_admin_pages_render(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());
        $k = $this->key('Клиент');
        DB::table('checked_wallets')->insert([
            ['api_key_id' => $k->id, 'network' => 'bitcoin', 'address' => '34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo', 'balance' => 24859759262947, 'found' => true, 'checks' => 2],
            ['api_key_id' => $k->id, 'network' => 'ethereum', 'address' => '0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8', 'balance' => '1996008388804809924901602', 'found' => true, 'checks' => 1],
        ]);

        $this->get('/admin')->assertOk();
        $this->get('/admin/checked-wallets')->assertOk()->assertSee('248597.59262947 BTC')->assertSee('1996008.388804809924901602 ETH');
        $this->get('/admin/api-keys')->assertOk()->assertSee('248597.59262947');
        $this->get('/admin/lookups')->assertOk();
        \App\Models\CheckJob::create(['api_key_id' => $k->id, 'filename' => 'list.txt', 'size' => 100]);
        $this->get('/admin/check-jobs')->assertOk()->assertSee('list.txt');
    }
}
