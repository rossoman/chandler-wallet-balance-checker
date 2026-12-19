<?php

namespace Tests\Feature;

use App\Filament\Resources\ApiKeys\Pages\ManageApiKeys;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ApiKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_hash_is_stored(): void
    {
        $key = new ApiKey(['name' => 'Клиент']);
        $plain = $key->issueSecret();
        $key->save();

        $this->assertStringStartsWith('wc_', $plain);
        $this->assertSame(43, strlen($plain));
        $this->assertSame(hash('sha256', $plain), $key->fresh()->key_hash);
        $this->assertSame(substr($plain, 0, 10), $key->key_prefix);
        $this->assertDatabaseMissing('api_keys', ['key_hash' => $plain]);
        $this->assertArrayNotHasKey('key_hash', $key->toArray());
    }

    public function test_usable_respects_active_and_expiry(): void
    {
        $key = new ApiKey(['name' => 'x', 'active' => true]);
        $this->assertTrue($key->isUsable());
        $key->expires_at = now()->addDay();
        $this->assertTrue($key->isUsable());
        $key->expires_at = now()->subMinute();
        $this->assertFalse($key->isUsable());
        $key->expires_at = null;
        $key->active = false;
        $this->assertFalse($key->isUsable());
    }

    public function test_admin_issues_and_reissues_key(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageApiKeys::class)
            ->callAction('create', ['name' => 'ООО Ромашка', 'email' => 'a@example.com', 'active' => true])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $key = ApiKey::sole();
        $this->assertSame('ООО Ромашка', $key->name);
        $oldHash = $key->key_hash;

        Livewire::test(ManageApiKeys::class)
            ->callTableAction('reissue', $key)
            ->assertNotified();

        $this->assertNotSame($oldHash, $key->fresh()->key_hash);
    }

    public function test_usage_this_month(): void
    {
        $key = new ApiKey(['name' => 'x']);
        $key->issueSecret();
        $key->save();

        $key->usage()->insert([
            ['api_key_id' => $key->id, 'day' => now('UTC')->toDateString(), 'requests' => 5, 'addresses' => 50, 'found' => 3],
            ['api_key_id' => $key->id, 'day' => now('UTC')->subMonthNoOverflow()->startOfMonth()->toDateString(), 'requests' => 1, 'addresses' => 999, 'found' => 0],
        ]);

        $this->assertSame(50, $key->usedThisMonth());
    }
}
