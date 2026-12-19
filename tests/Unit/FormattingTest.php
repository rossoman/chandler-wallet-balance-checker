<?php

namespace Tests\Unit;

use App\Support\Btc;
use App\Support\Eth;
use PHPUnit\Framework\TestCase;

class FormattingTest extends TestCase
{
    public function test_satoshi_to_btc_is_exact(): void
    {
        $this->assertSame('248597.59262947', Btc::fromSatoshi(24859759262947));
        $this->assertSame('0.00000001', Btc::fromSatoshi(1));
        $this->assertSame('0.00000000', Btc::fromSatoshi(0));
        $this->assertSame('92233720368.54775807', Btc::fromSatoshi(PHP_INT_MAX));
    }

    public function test_wei_to_eth_is_exact(): void
    {
        $this->assertSame('1996008.388804809924901602', Eth::fromWei('1996008388804809924901602'));
        $this->assertSame('0.000000000000000007', Eth::fromWei('7'));
        $this->assertSame('0.000000000000000000', Eth::fromWei('0'));
        $this->assertSame('1.000000000000000000', Eth::fromWei('1000000000000000000'));
    }

    public function test_short_trims_trailing_zeros_exactly(): void
    {
        $this->assertSame('1.5', Btc::short(150000000));
        $this->assertSame('0', Btc::short(0));
        $this->assertSame('0.00000001', Btc::short(1));
        $this->assertSame('1996008.388804809924901602', Eth::short('1996008388804809924901602'));
        $this->assertSame('1', Eth::short('1000000000000000000'));
        $this->assertSame('0', Eth::short('0'));
    }
}
