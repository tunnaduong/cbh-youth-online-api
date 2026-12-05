<?php

namespace Tests\Unit;

use App\Services\WrappedStatsService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WrappedSeasonTest extends TestCase
{
  public function test_wrapped_season_is_active_only_in_december_vietnam_time(): void
  {
    $novEnd = Carbon::create(2026, 11, 30, 23, 59, 59, 'Asia/Ho_Chi_Minh');
    $decStart = Carbon::create(2026, 12, 1, 0, 0, 0, 'Asia/Ho_Chi_Minh');
    $decEnd = Carbon::create(2026, 12, 31, 23, 59, 59, 'Asia/Ho_Chi_Minh');
    $janStart = Carbon::create(2027, 1, 1, 0, 0, 0, 'Asia/Ho_Chi_Minh');

    $this->assertFalse(WrappedStatsService::isWrappedSeason($novEnd));
    $this->assertTrue(WrappedStatsService::isWrappedSeason($decStart));
    $this->assertTrue(WrappedStatsService::isWrappedSeason($decEnd));
    $this->assertFalse(WrappedStatsService::isWrappedSeason($janStart));

    $this->assertSame(2026, WrappedStatsService::activeWrappedYear($decStart));
    $this->assertSame(2027, WrappedStatsService::activeWrappedYear($janStart));
  }
}
