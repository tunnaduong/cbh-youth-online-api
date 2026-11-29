<?php

namespace Tests\Unit;

use App\Http\Controllers\OnlineUserController;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VisitStatsTest extends TestCase
{
  protected function setUp(): void
  {
    parent::setUp();

    // Use an isolated in-memory SQLite DB so tests never touch local MySQL.
    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('cyo_online_users', function (Blueprint $table) {
      $table->bigIncrements('id');
      $table->string('session_id');
      $table->unsignedBigInteger('user_id')->nullable();
      $table->boolean('is_hidden')->nullable()->default(false);
      $table->dateTime('last_activity');
      $table->string('ip_address', 45)->nullable();
      $table->string('user_agent', 255)->nullable();
    });

    Schema::create('cyo_online_record', function (Blueprint $table) {
      $table->integer('id')->primary();
      $table->integer('max_online')->nullable();
      $table->dateTime('recorded_at')->nullable();
    });
  }

  protected function tearDown(): void
  {
    Carbon::setTestNow();
    parent::tearDown();
  }

  private function runVisitStatsMigration(): void
  {
    $migration = require database_path('migrations/2026_11_29_000003_add_visit_stats_to_cyo_online_record_table.php');
    $migration->up();
  }

  private function makeTrackRequest(string $ip, string $ua): Request
  {
    $request = Request::create('/v1.0/online-users/track', 'POST', [], [], [], [
      'REMOTE_ADDR' => $ip,
      'HTTP_USER_AGENT' => $ua,
      'HTTP_X_FROM_FRONTEND' => 'true',
    ]);
    return $request;
  }

  public function test_migration_seeds_total_visits_from_cyo_online_users_id_and_tracks_visits(): void
  {
    Carbon::setTestNow(Carbon::create(2026, 11, 29, 19, 30, 0, 'Asia/Ho_Chi_Minh'));

    DB::table('cyo_online_record')->insert([
      'id' => 1,
      'max_online' => 42,
      'recorded_at' => Carbon::now()->subDays(2),
    ]);

    // Simulate production cyo_online_users currently at id = 106010
    DB::table('cyo_online_users')->insert([
      'id' => 106010,
      'session_id' => 'sess-1',
      'user_id' => null,
      'is_hidden' => false,
      'last_activity' => Carbon::now(),
      'ip_address' => '10.0.0.1',
      'user_agent' => 'Mozilla/5.0',
    ]);

    $this->runVisitStatsMigration();

    $controller = new OnlineUserController();
    $initial = $controller->getVisitStats();
    $this->assertSame(106010, $initial['total_visits']);
    $this->assertSame(1, $initial['today_visits']);

    // Two frontend visits today
    $controller->track($this->makeTrackRequest('10.0.0.2', 'Chrome'));
    $controller->track($this->makeTrackRequest('10.0.0.3', 'Safari'));

    $afterTracks = $controller->getVisitStats();
    $this->assertSame(106012, $afterTracks['total_visits']);
    $this->assertSame(3, $afterTracks['today_visits']);

    // Even if cyo_online_users becomes completely empty after inactivity cleanup,
    // total_visits must remain persisted and not drop to 0.
    DB::table('cyo_online_users')->delete();
    $afterCleanup = $controller->getVisitStats();
    $this->assertSame(106012, $afterCleanup['total_visits']);
    $this->assertSame(3, $afterCleanup['today_visits']);

    // Next day before any new visit: today_visits resets to 0, total_visits stays 106012.
    Carbon::setTestNow(Carbon::create(2026, 11, 30, 0, 5, 0, 'Asia/Ho_Chi_Minh'));
    $nextMorning = $controller->getVisitStats();
    $this->assertSame(106012, $nextMorning['total_visits']);
    $this->assertSame(0, $nextMorning['today_visits']);

    // First visit on the new day sets today_visits = 1 and increments total_visits.
    $controller->track($this->makeTrackRequest('10.0.0.4', 'Firefox'));
    $afterNextDayVisit = $controller->getVisitStats();
    $this->assertSame(106013, $afterNextDayVisit['total_visits']);
    $this->assertSame(1, $afterNextDayVisit['today_visits']);
  }

  public function test_pre_migration_fallback_reads_max_id_without_crashing(): void
  {
    Carbon::setTestNow(Carbon::create(2026, 11, 29, 19, 30, 0, 'Asia/Ho_Chi_Minh'));

    DB::table('cyo_online_record')->insert([
      'id' => 1,
      'max_online' => 15,
      'recorded_at' => Carbon::now()->subDay(),
    ]);

    DB::table('cyo_online_users')->insert([
      'id' => 106010,
      'session_id' => 'sess-pre',
      'user_id' => null,
      'is_hidden' => false,
      'last_activity' => Carbon::now(),
      'ip_address' => '10.0.0.9',
      'user_agent' => 'Chrome',
    ]);

    // Do NOT run migration — verify both getVisitStats() and track() remain safe
    $controller = new OnlineUserController();
    $stats = $controller->getVisitStats();
    $this->assertSame(106010, $stats['total_visits']);
    $this->assertSame(1, $stats['today_visits']);

    $response = $controller->track($this->makeTrackRequest('10.0.0.10', 'Safari'));
    $this->assertSame(200, $response->getStatusCode());

    $statsAfter = $controller->getVisitStats();
    $this->assertSame(106011, $statsAfter['total_visits']);
  }
}
