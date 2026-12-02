<?php

namespace Tests\Unit;

use App\Models\ConversationUserSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConversationUserSettingTest extends TestCase
{
  protected function setUp(): void
  {
    parent::setUp();

    // Isolated in-memory SQLite DB so tests never touch local MySQL.
    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    DB::reconnect('sqlite');
    Config::set('cache.default', 'array');
    Cache::forget('conversation_user_settings:table_ok');
  }

  public function test_ensure_table_creates_the_table_and_muted_ids_respect_expiry(): void
  {
    ConversationUserSetting::ensureTable();
    $this->assertTrue(Schema::hasTable('cyo_conversation_user_settings'));

    ConversationUserSetting::create(['conversation_id' => 1, 'user_id' => 10, 'muted_until' => now()->addHour()]);
    ConversationUserSetting::create(['conversation_id' => 1, 'user_id' => 11, 'muted_until' => now()->subMinute()]);
    ConversationUserSetting::create(['conversation_id' => 1, 'user_id' => 12, 'muted_until' => ConversationUserSetting::MUTED_FOREVER]);
    ConversationUserSetting::create(['conversation_id' => 2, 'user_id' => 13, 'muted_until' => now()->addHour()]);

    $muted = ConversationUserSetting::mutedUserIds(1, [10, 11, 12, 13]);
    sort($muted);
    $this->assertSame([10, 12], $muted);

    $forever = ConversationUserSetting::where('user_id', 12)->first();
    $this->assertTrue($forever->isMuted());
    $this->assertTrue($forever->isMutedForever());
    $this->assertFalse(ConversationUserSetting::where('user_id', 10)->first()->isMutedForever());
  }

  public function test_archive_ends_when_a_newer_message_arrives(): void
  {
    $setting = new ConversationUserSetting(['archived_at' => Carbon::parse('2026-12-01 10:00:00')]);

    $this->assertTrue($setting->isArchivedFor(null));
    $this->assertTrue($setting->isArchivedFor(Carbon::parse('2026-12-01 09:59:00')));
    $this->assertFalse($setting->isArchivedFor(Carbon::parse('2026-12-01 10:01:00')));

    $this->assertFalse((new ConversationUserSetting())->isArchivedFor(null));
  }
}
