<?php

namespace Tests\Unit;

use App\Models\AppSetting;
use App\Models\Confession;
use App\Services\ConfessionSettingsService;
use App\Services\FacebookPageService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConfessionFooterSettingsTest extends TestCase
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

    AppSetting::resetTableCheck();
    ConfessionSettingsService::forgetCache();
  }

  public function test_default_settings_match_legacy_single_and_batch_format(): void
  {
    $facebook = app(FacebookPageService::class);

    $single = new Confession([
      'cfs_number' => 42,
      'category' => 'crush',
      'content' => 'Chào cậu lớp 11 Tin.',
      'author_alias' => 'Ẩn danh K65',
    ]);

    $expectedSingle = implode("\n", [
      '#CBHCFS42 • Crush / Tỏ tình',
      '',
      'Chào cậu lớp 11 Tin.',
      '',
      '— Ẩn danh K65',
      '',
      '────────────────────',
      '📩 Gửi confession ẩn danh tại: https://www.chuyenbienhoa.com/confession',
      '#ChuyenBienHoa #CBHYouthOnline #CBHConfession #Crush',
    ]);

    $this->assertSame($expectedSingle, $facebook->formatSingleMessage($single, true, true));

    $second = new Confession([
      'cfs_number' => 43,
      'category' => 'study',
      'content' => 'Xin tài liệu ôn thi Toán.',
      'author_alias' => null,
    ]);

    $expectedBatch = implode("\n", [
      '#CBHCFS42 • Crush / Tỏ tình',
      '',
      'Chào cậu lớp 11 Tin.',
      '',
      '— Ẩn danh K65',
      '',
      '━━━━━━━━━━━━━━━━━━━━',
      '',
      '#CBHCFS43 • Học tập',
      '',
      'Xin tài liệu ôn thi Toán.',
      '',
      '────────────────────',
      '📩 Gửi confession ẩn danh tại: https://www.chuyenbienhoa.com/confession',
      '#ChuyenBienHoa #CBHYouthOnline #CBHConfession',
    ]);

    $this->assertSame($expectedBatch, $facebook->formatBatchMessage([$single, $second], true));
  }

  public function test_updating_settings_persists_and_formats_all_footer_variants(): void
  {
    $service = app(ConfessionSettingsService::class);
    $facebook = app(FacebookPageService::class);

    // Prime cache with defaults first to confirm update invalidates it.
    $this->assertTrue($service->getFacebookFooterSettings()['footer_enabled']);

    $service->updateFacebookFooterSettings([
      'footer_divider' => '========',
      'footer_caption' => 'Gửi tâm sự ngay tại {{link}} nhé!',
      'footer_link' => 'https://cbh.onl/cfs',
      'footer_extra_text' => "📱 Tải app: https://cbh.onl/app\n🌐 Diễn đàn: https://www.chuyenbienhoa.com",
      'footer_hashtags' => '#CBH #Crush #Confession',
      'footer_include_category_hashtag' => true,
      'batch_separator' => '***',
    ], null);

    $this->assertTrue(Schema::hasTable('cyo_app_settings'));

    $cfs = new Confession([
      'cfs_number' => 100,
      'category' => 'crush',
      'content' => 'Nội dung test.',
      'author_alias' => null,
    ]);

    // #Crush is already in footer_hashtags (case-insensitive check), so it must not be duplicated.
    $formatted = $facebook->formatSingleMessage($cfs, true, true);
    $expected = implode("\n", [
      '#CBHCFS100 • Crush / Tỏ tình',
      '',
      'Nội dung test.',
      '',
      '========',
      'Gửi tâm sự ngay tại https://cbh.onl/cfs nhé!',
      "📱 Tải app: https://cbh.onl/app\n🌐 Diễn đàn: https://www.chuyenbienhoa.com",
      '#CBH #Crush #Confession',
    ]);
    $this->assertSame($expected, $formatted);

    // Multiline caption places link on the next line when {{link}} is absent.
    $cfsStudy = new Confession([
      'cfs_number' => 101,
      'category' => 'study',
      'content' => 'Học bài thôi.',
    ]);
    $multi = $facebook->formatSingleMessage($cfsStudy, true, false, [
      'footer_caption' => "Dòng 1\nDòng 2:",
      'footer_link' => 'https://cbh.onl/cfs',
      'footer_extra_text' => '',
      'footer_hashtags' => '#CBH',
      'footer_include_category_hashtag' => false,
      'footer_divider' => '---',
    ]);
    $this->assertSame(implode("\n", [
      '#CBHCFS101 • Học tập',
      '',
      'Học bài thôi.',
      '',
      '---',
      "Dòng 1\nDòng 2:",
      'https://cbh.onl/cfs',
      '#CBH',
    ]), $multi);

    // Caption only with {{link}} placeholder removes {{link}} cleanly when link is empty.
    $captionOnly = $facebook->formatSingleMessage($cfsStudy, true, false, [
      'footer_divider' => '',
      'footer_caption' => 'Gửi tại {{link}} ngay',
      'footer_link' => '',
      'footer_extra_text' => '',
      'footer_hashtags' => '',
      'footer_include_category_hashtag' => false,
    ]);
    $this->assertSame(implode("\n", [
      '#CBHCFS101 • Học tập',
      '',
      'Học bài thôi.',
      '',
      'Gửi tại ngay',
    ]), $captionOnly);

    // Batch uses custom separator and omits category hashtag.
    $batch = $facebook->formatBatchMessage([$cfs, $cfsStudy], false);
    $this->assertStringContainsString("\n\n***\n\n", $batch);
    $this->assertStringEndsWith('#CBH #Crush #Confession', $batch);

    // Disabling footer omits it from both single and batch, while keeping batch separator.
    $disabled = $facebook->formatSingleMessage($cfsStudy, true, false, [
      'footer_enabled' => false,
    ]);
    $this->assertSame("#CBHCFS101 • Học tập\n\nHọc bài thôi.", $disabled);

    $disabledBatch = $facebook->formatBatchMessage([$cfs, $cfsStudy], false, [
      'footer_enabled' => false,
      'batch_separator' => '===',
    ]);
    $this->assertSame(
      "#CBHCFS100 • Crush / Tỏ tình\n\nNội dung test.\n\n===\n\n#CBHCFS101 • Học tập\n\nHọc bài thôi.",
      $disabledBatch
    );
  }

  public function test_resetting_settings_deletes_row_and_restores_defaults(): void
  {
    $service = app(ConfessionSettingsService::class);
    $service->updateFacebookFooterSettings([
      'footer_enabled' => false,
      'footer_caption' => 'Custom',
    ]);

    $this->assertDatabaseHas('cyo_app_settings', [
      'key' => ConfessionSettingsService::SETTING_KEY,
    ]);

    $res = $service->resetFacebookFooterSettings();
    $this->assertTrue($res['current']['footer_enabled']);
    $this->assertSame($service->defaults(), $res['current']);
    $this->assertSame($service->defaults(), $service->getFacebookFooterSettings());
    $this->assertDatabaseMissing('cyo_app_settings', [
      'key' => ConfessionSettingsService::SETTING_KEY,
    ]);
  }
}
