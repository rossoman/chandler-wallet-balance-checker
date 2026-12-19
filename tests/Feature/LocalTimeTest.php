<?php

namespace Tests\Feature;

use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LocalTimeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['checker.display_tz' => 'Europe/Moscow']); // по умолчанию — UTC
    }

    public function test_shows_moscow_time_from_utc(): void
    {
        $this->assertSame('04.11.2026 13:32', LocalTime::format('2026-11-04 10:32:00'));               // из БД (UTC)
        $this->assertSame('03.11.2026 23:58', LocalTime::format('2026-11-03T20:58:29+00:00'));         // as_of из Go
        $this->assertSame('04.12.2026', LocalTime::format(Carbon::parse('2026-12-03 22:00', 'UTC'), 'd.m.Y')); // переход через полночь
        $this->assertSame('', LocalTime::format(null));
    }

    public function test_default_time_zone_is_utc_and_labels_follow_config(): void
    {
        $this->assertSame('MSK', LocalTime::zone());
        $this->assertSame('04.11.2026 13:32 MSK', LocalTime::dateTime('2026-11-04 10:32:00'));
        $this->assertSame('04.11.2026', LocalTime::date('2026-11-04 10:32:00'));

        config(['checker.display_tz' => (require config_path('checker.php'))['display_tz']]);
        $this->assertSame('UTC', config('checker.display_tz'));
        app()->setLocale('en');
        $this->assertSame('2026-11-04 10:32 UTC', LocalTime::dateTime('2026-11-04 10:32:00'));
        $this->assertSame('2026-11-04', LocalTime::date('2026-11-04 10:32:00'));
        $this->assertSame('', LocalTime::dateTime(null));
    }

    public function test_moscow_day_start_in_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-11-04 22:30', 'UTC')); // в Москве уже 5 ноября 01:30
        $this->assertSame('2026-11-04 21:00:00', LocalTime::startOfToday()->format('Y-m-d H:i:s'));
    }
}
