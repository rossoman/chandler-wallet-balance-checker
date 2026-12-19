<?php

namespace Tests\Feature;

use App\Filament\Resources\ApiKeys\Pages\ManageApiKeys;
use App\Http\Controllers\Cabinet\CabinetController;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class CabinetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['checker.go_url' => 'http://go.test']);
    }

    /** @return array{0: ApiKey, 1: string} */
    private function invited(int $trialDays = 30): array
    {
        $key = new ApiKey(['name' => 'ООО Ромашка', 'active' => true, 'trial_days' => $trialDays]);
        $key->issueSecret();
        $link = $key->issueInvite();
        $key->save();

        return [$key, basename(parse_url($link, PHP_URL_PATH))];
    }

    private function login(): ApiKey
    {
        [$key, $token] = $this->invited();
        $this->post("/invite/{$token}");

        return $key->fresh();
    }

    private static function fakeGo(): void
    {
        Http::fake(['go.test/api/v1/check/batch' => function ($request) {
            return Http::response(['data' => array_map(fn ($a) => str_starts_with($a, '0x')
                ? ['address' => $a, 'valid' => true, 'network' => 'ethereum', 'type' => 'address', 'found' => true,
                    'balance' => '1500000000000000000', 'balance_eth' => '1.500000000000000000', 'as_of' => '2026-11-03T19:59:23+00:00']
                : ($a === 'bad'
                    ? ['address' => $a, 'valid' => false, 'network' => null, 'type' => null, 'found' => false, 'balance' => null, 'balance_btc' => null, 'as_of' => null]
                    : ['address' => $a, 'valid' => true, 'network' => 'bitcoin', 'type' => 'p2pkh', 'found' => true,
                        'balance' => 100000000, 'balance_btc' => '1.00000000', 'as_of' => '2026-11-03T20:58:29+00:00']),
                $request['addresses'])]);
        }]);
    }

    public function test_admin_creates_invite_with_trial(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageApiKeys::class)
            ->callAction('invite', ['name' => 'Клиент', 'trial_days' => 30])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $key = ApiKey::sole();
        $this->assertNotNull($key->invite_hash);
        $this->assertSame(30, $key->trial_days);
        $this->assertNull($key->activated_at);
        $this->assertNull($key->expires_at);
    }

    public function test_preview_shows_open_graph_and_does_not_start_trial(): void
    {
        [$key, $token] = $this->invited();

        // Так ссылку открывает робот превью (Telegram, WhatsApp…): GET без JS.
        $this->get("/invite/{$token}")->assertOk()
            ->assertSee('property="og:title" content="Приглашение в Wallet Checker"', false)
            ->assertSee('og-invite', false) // og-invite.png или og-invite-ru.png, если есть картинка на русском
            ->assertSee('30 дней бесплатно', false)
            ->assertSee('noindex', false);

        $this->assertNull($key->fresh()->activated_at);
        $this->assertNull(session('client_key_id'));
    }

    public function test_entering_starts_trial_and_opens_cabinet(): void
    {
        $this->travelTo(now()->startOfDay());
        [$key, $token] = $this->invited(30);

        $this->post("/invite/{$token}")->assertRedirect('/cabinet');
        $key->refresh();
        $this->assertTrue($key->activated_at->equalTo(now()));
        $this->assertTrue($key->expires_at->equalTo(now()->addDays(30)));
        $this->assertTrue($key->isTrial());

        $this->get('/cabinet')->assertOk()->assertSee('ООО Ромашка')->assertSee('Пробный период до')->assertSee('30 дней');

        // Повторный вход по той же ссылке не продлевает пробный период.
        $this->travel(5)->days();
        $this->post("/invite/{$token}")->assertRedirect('/cabinet');
        $this->assertTrue($key->fresh()->expires_at->equalTo($key->expires_at));
    }

    public function test_invalid_link_and_cabinet_without_login(): void
    {
        $this->get('/invite/'.str_repeat('a', 48))->assertNotFound()->assertSee('Ссылка недействительна');
        $this->post('/invite/'.str_repeat('a', 48))->assertNotFound();
        $this->get('/cabinet')->assertRedirect('/');
    }

    public function test_new_link_invalidates_old(): void
    {
        [$key, $old] = $this->invited();
        $new = basename(parse_url($key->issueInvite(), PHP_URL_PATH));
        $key->save();
        $this->get("/invite/{$old}")->assertNotFound();
        $this->get("/invite/{$new}")->assertOk();
    }

    public function test_batch_check_with_summary_chunks_and_headers(): void
    {
        $key = $this->login();
        self::fakeGo();

        $addresses = array_merge(
            array_map(fn ($i) => '1Addr'.$i, range(1, 1500)),
            ['0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8', 'bad', '1Addr1'], // повтор 1Addr1 уберётся
        );
        $this->post('/cabinet/check', ['addresses' => implode("\n", $addresses)])
            ->assertOk()
            ->assertSee('<b>1500</b>', false)          // сумма BTC: 1500 адресов по 1 BTC
            ->assertSee('<b>1.5</b>', false)           // сумма ETH
            ->assertSee('невалидный');

        Http::assertSentCount(2); // 1502 уникальных адреса → два пакета по ≤1000
        Http::assertSent(fn ($r) => $r->hasHeader('X-Checker-Key-Id', (string) $key->id)
            && $r->hasHeader('X-Checker-Source', 'cabinet') && count($r['addresses']) <= 1000);
    }

    public function test_csv_export(): void
    {
        $this->login();
        self::fakeGo();

        $csv = $this->post('/cabinet/check', ['addresses' => "1A\n0xAB", 'format' => 'csv'])
            ->assertOk()->assertDownload()->streamedContent();
        $this->assertStringContainsString("address,valid,network,type,found,balance,balance_formatted,as_of\n", $csv);
        $this->assertStringContainsString('0xAB,1,ethereum,address,1,1500000000000000000,1.500000000000000000', $csv);
        $this->assertStringContainsString('1A,1,bitcoin,p2pkh,1,100000000,1.00000000', $csv);
    }

    public function test_expired_trial_blocks_checks(): void
    {
        $key = $this->login();
        Http::fake();
        $key->update(['expires_at' => now()->subMinute()]);

        $this->get('/cabinet')->assertOk()->assertSee('Пробный период закончился', false);
        $this->post('/cabinet/check', ['addresses' => '1A'])->assertOk()->assertSee('Доступ закончился');
        Http::assertNothingSent();
    }

    public function test_client_issues_api_key_once(): void
    {
        $key = $this->login();
        $oldHash = $key->key_hash;

        $this->post('/cabinet/api-key')->assertRedirect('/cabinet');
        $page = $this->get('/cabinet')->assertOk()->assertSee('скопируйте сейчас', false);
        $this->assertNotSame($oldHash, $key->fresh()->key_hash);
        preg_match('/wc_[A-Za-z0-9]{40}/', $page->getContent(), $m);
        $this->assertSame(hash('sha256', $m[0]), $key->fresh()->key_hash);

        $this->get('/cabinet')->assertDontSee($m[0]); // второй раз не показывается
    }

    public function test_days_plural(): void
    {
        $this->assertSame(['1 день', '2 дня', '5 дней', '11 дней', '21 день', '22 дня', '30 дней', '112 дней'],
            array_map([CabinetController::class, 'days'], [1, 2, 5, 11, 21, 22, 30, 112]));
    }

    public function test_parse_addresses(): void
    {
        $this->assertSame(['a', 'b', 'c'], CabinetController::parseAddresses(" a\nb,c ; a\r\n\n"));
    }

    public function test_logout(): void
    {
        $this->login();
        $this->post('/cabinet/logout')->assertRedirect('/');
        $this->get('/cabinet')->assertRedirect('/');
    }
}
