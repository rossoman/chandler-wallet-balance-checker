<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['checker.go_url' => 'http://go.test']);
    }

    public function test_bitcoin_result(): void
    {
        Http::fake(['go.test/api/v1/check/*' => Http::response([
            'address' => '34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo', 'valid' => true, 'network' => 'bitcoin', 'type' => 'p2sh',
            'found' => true, 'balance' => 24859759262947, 'balance_btc' => '248597.59262947', 'as_of' => '2026-11-03T20:58:29+00:00',
        ])]);

        $this->get('/?address=34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo')
            ->assertOk()->assertSee('Адрес валиден')->assertSee('248597.59262947')->assertSee('P2SH');

        Http::assertSent(fn ($r) => $r->hasHeader('X-Checker-Source', 'web')
            && str_ends_with($r->url(), '/api/v1/check/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo'));
    }

    public function test_ethereum_result(): void
    {
        Http::fake(['go.test/api/v1/check/*' => Http::response([
            'address' => '0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8', 'valid' => true, 'network' => 'ethereum',
            'type' => 'address', 'found' => true, 'balance' => '1996008388804809924901602',
            'balance_eth' => '1996008.388804809924901602', 'as_of' => '2026-11-03T19:59:23+00:00',
        ])]);

        $this->get('/?address=0xbe0eb53f46cd790cd13851d5eff43d12404d33e8')
            ->assertOk()->assertSee('Ethereum')->assertSee('1996008.388804809924901602')->assertSee('ETH');
    }

    public function test_invalid_address(): void
    {
        Http::fake(['go.test/*' => Http::response(['address' => 'garbage', 'valid' => false, 'network' => null])]);

        $this->get('/?address=garbage')->assertOk()->assertSee('Невалидный адрес');
    }

    public function test_go_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->get('/?address=34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo')->assertOk()->assertSee('временно недоступен');
    }

    public function test_database_loading(): void
    {
        Http::fake(['go.test/*' => Http::response(['message' => 'Database is loading'], 503)]);
        $this->get('/?address=34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo')->assertOk()->assertSee('База загружается');
    }

    public function test_rate_limited(): void
    {
        Http::fake(['go.test/*' => Http::response(['message' => 'Too Many Attempts.'], 429)]);
        $this->get('/?address=34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo')->assertOk()->assertSee('Слишком много проверок');
    }

    public function test_empty_form_does_not_call_go(): void
    {
        Http::fake();
        $this->get('/')->assertOk()->assertSee('Проверка кошелька');
        Http::assertNothingSent();
    }
}
