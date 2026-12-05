<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Manages persisted admin settings for CBH Confession Facebook posts,
 * including footer caption, submission link, extra text, hashtags, and dividers.
 */
class ConfessionSettingsService
{
  public const SETTING_KEY = 'confession_facebook_footer';
  public const CACHE_KEY = 'confession:facebook_footer_settings';

  public function defaults(): array
  {
    return [
      'footer_enabled' => true,
      'footer_divider' => '────────────────────',
      'footer_caption' => '📩 Gửi confession ẩn danh tại:',
      'footer_link' => (string) config('services.facebook_page.site_confession_url', 'https://www.chuyenbienhoa.com/confession'),
      'footer_extra_text' => '',
      'footer_hashtags' => '#ChuyenBienHoa #CBHYouthOnline #CBHConfession',
      'footer_include_category_hashtag' => true,
      'batch_separator' => '━━━━━━━━━━━━━━━━━━━━',
    ];
  }

  public function normalize(array $input, ?array $base = null): array
  {
    $defaults = $base ?? $this->defaults();
    $merged = array_merge($defaults, $input);

    $normalizeLine = static function ($value): string {
      $str = str_replace(["\r\n", "\r"], "\n", (string) ($value ?? ''));
      $str = str_replace("\n", ' ', $str);
      return trim($str);
    };

    $normalizeBlock = static function ($value): string {
      $str = str_replace(["\r\n", "\r"], "\n", (string) ($value ?? ''));
      return trim($str);
    };

    return [
      'footer_enabled' => filter_var($merged['footer_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $defaults['footer_enabled'],
      'footer_divider' => $normalizeLine($merged['footer_divider']),
      'footer_caption' => $normalizeBlock($merged['footer_caption']),
      'footer_link' => $normalizeLine($merged['footer_link']),
      'footer_extra_text' => $normalizeBlock($merged['footer_extra_text']),
      'footer_hashtags' => $normalizeBlock($merged['footer_hashtags']),
      'footer_include_category_hashtag' => filter_var($merged['footer_include_category_hashtag'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $defaults['footer_include_category_hashtag'],
      'batch_separator' => $normalizeLine($merged['batch_separator']),
    ];
  }

  public function getFacebookFooterSettings(): array
  {
    return Cache::remember(self::CACHE_KEY, now()->addHours(6), function () {
      try {
        AppSetting::ensureTable();
        $row = AppSetting::where('key', self::SETTING_KEY)->first();
        $stored = is_array($row?->value) ? $row->value : [];
        return $this->normalize($stored);
      } catch (\Throwable $e) {
        Log::warning('Could not load confession footer settings, falling back to defaults', [
          'error' => $e->getMessage(),
        ]);
        return $this->defaults();
      }
    });
  }

  public function getSettingsWithMeta(): array
  {
    AppSetting::ensureTable();
    $row = AppSetting::with('updatedBy:id,username')
      ->where('key', self::SETTING_KEY)
      ->first();

    $defaults = $this->defaults();
    $stored = is_array($row?->value) ? $row->value : [];

    return [
      'settings' => $this->normalize($stored, $defaults),
      'defaults' => $defaults,
      'updated_at' => $row?->updated_at?->toIso8601String(),
      'updated_by' => $row?->updatedBy
        ? [
          'id' => $row->updatedBy->id,
          'username' => $row->updatedBy->username,
        ]
        : null,
    ];
  }

  public function updateFacebookFooterSettings(array $input, ?int $updatedById = null): array
  {
    AppSetting::ensureTable();
    $previous = $this->getFacebookFooterSettings();
    $current = $this->normalize($input, $previous);

    AppSetting::updateOrCreate(
      ['key' => self::SETTING_KEY],
      [
        'value' => $current,
        'updated_by' => $updatedById,
      ]
    );

    self::forgetCache();

    return [
      'previous' => $previous,
      'current' => $current,
      'meta' => $this->getSettingsWithMeta(),
    ];
  }

  public function resetFacebookFooterSettings(?int $updatedById = null): array
  {
    AppSetting::ensureTable();
    $previous = $this->getFacebookFooterSettings();

    AppSetting::where('key', self::SETTING_KEY)->delete();
    self::forgetCache();

    return [
      'previous' => $previous,
      'current' => $this->defaults(),
      'meta' => $this->getSettingsWithMeta(),
    ];
  }

  public static function forgetCache(): void
  {
    Cache::forget(self::CACHE_KEY);
  }
}
