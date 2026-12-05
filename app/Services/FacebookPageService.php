<?php

namespace App\Services;

use App\Models\Confession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Publishes approved confessions to the CBH Youth Online Facebook Page via
 * the Meta Graph API (supports text-only, single-photo, and multi-photo posts).
 *
 * Configure `FACEBOOK_PAGE_ID` and `FACEBOOK_PAGE_ACCESS_TOKEN` in `.env`
 * (read via `config('services.facebook_page.*')` so `config:cache` works).
 */
class FacebookPageService
{
  private const CATEGORY_LABELS = [
    'confession' => ['label' => 'Tâm sự', 'hashtag' => '#TamSu'],
    'crush' => ['label' => 'Crush / Tỏ tình', 'hashtag' => '#Crush'],
    'study' => ['label' => 'Học tập', 'hashtag' => '#HocTap'],
    'question' => ['label' => 'Hỏi đáp', 'hashtag' => '#HoiDap'],
    'memory' => ['label' => 'Kỷ niệm CBH', 'hashtag' => '#KyNiemCBH'],
    'other' => ['label' => 'Khác', 'hashtag' => '#Khac'],
  ];

  public function __construct(private ?ConfessionSettingsService $settingsService = null)
  {
  }

  private function footerSettings(?array $override = null): array
  {
    $service = $this->settingsService ?? app(ConfessionSettingsService::class);
    if ($override !== null) {
      return $service->normalize($override);
    }
    return $service->getFacebookFooterSettings();
  }

  public function isConfigured(): bool
  {
    return $this->pageId() !== '' && $this->accessToken() !== '';
  }

  public function autoPublishOnApprove(): bool
  {
    return $this->isConfigured() && (bool) config('services.facebook_page.auto_publish_on_approve', true);
  }

  private function pageId(): string
  {
    return trim((string) config('services.facebook_page.page_id', ''));
  }

  private function accessToken(): string
  {
    return trim((string) config('services.facebook_page.access_token', ''));
  }

  private function graphBaseUrl(): string
  {
    $version = trim((string) config('services.facebook_page.graph_version', 'v21.0'));
    return 'https://graph.facebook.com/' . $version;
  }

  private function mediaBaseUrl(): string
  {
    return rtrim((string) config('services.facebook_page.media_base_url', 'https://api.chuyenbienhoa.com'), '/');
  }

  private function siteConfessionUrl(): string
  {
    return (string) config('services.facebook_page.site_confession_url', 'https://www.chuyenbienhoa.com/confession');
  }

  /**
   * Resolve stored `/storage/confessions/...` paths into public HTTPS URLs
   * that Facebook's servers can fetch.
   */
  public function resolveImageUrls(array $urls): array
  {
    $base = $this->mediaBaseUrl();
    $resolved = [];
    foreach ($urls as $url) {
      $str = trim((string) $url);
      if ($str === '') {
        continue;
      }
      if (preg_match('#^https?://#i', $str)) {
        $resolved[] = $str;
      } else {
        $resolved[] = $base . '/' . ltrim($str, '/');
      }
    }
    return $resolved;
  }

  /**
   * Build the footer lines from configured settings (mirrors JS confessionFormatter).
   *
   * @return array<int, string>
   */
  public function buildFooterLines(?array $footerSettings = null, ?string $categoryHashtag = null): array
  {
    $settings = $this->footerSettings($footerSettings);
    if (!$settings['footer_enabled']) {
      return [];
    }

    $lines = [];
    $divider = $settings['footer_divider'];
    $caption = $settings['footer_caption'];
    $link = $settings['footer_link'];
    $extraText = $settings['footer_extra_text'];
    $hashtags = $settings['footer_hashtags'];

    if ($divider !== '') {
      $lines[] = $divider;
    }

    if ($caption !== '' && $link !== '') {
      if (str_contains($caption, '{{link}}')) {
        $lines[] = str_replace('{{link}}', $link, $caption);
      } elseif (str_contains($caption, "\n")) {
        $lines[] = $caption;
        $lines[] = $link;
      } else {
        $lines[] = $caption . ' ' . $link;
      }
    } elseif ($caption !== '') {
      $cleanedLines = array_map(
        static fn(string $line): string => trim((string) preg_replace('/[ \t]{2,}/', ' ', $line)),
        explode("\n", str_replace('{{link}}', '', $caption))
      );
      $cleaned = trim(implode("\n", $cleanedLines));
      if ($cleaned !== '') {
        $lines[] = $cleaned;
      }
    } elseif ($link !== '') {
      $lines[] = $link;
    }

    if ($extraText !== '') {
      $lines[] = $extraText;
    }

    $catTag = ($settings['footer_include_category_hashtag'] && $categoryHashtag)
      ? trim($categoryHashtag)
      : '';

    if ($hashtags !== '' && $catTag !== '') {
      $tokens = preg_split('/\s+/', $hashtags, -1, PREG_SPLIT_NO_EMPTY) ?: [];
      $lowerCat = mb_strtolower($catTag);
      $alreadyPresent = false;
      foreach ($tokens as $token) {
        if (mb_strtolower($token) === $lowerCat) {
          $alreadyPresent = true;
          break;
        }
      }
      $lines[] = $alreadyPresent ? $hashtags : ($hashtags . ' ' . $catTag);
    } elseif ($hashtags !== '') {
      $lines[] = $hashtags;
    } elseif ($catTag !== '') {
      $lines[] = $catTag;
    }

    return $lines;
  }

  /**
   * Format a single confession identically to the web admin preview.
   */
  public function formatSingleMessage(
    Confession $confession,
    bool $includeFooter = true,
    bool $includeAlias = true,
    ?array $footerSettings = null
  ): string {
    $cat = self::CATEGORY_LABELS[$confession->category] ?? null;
    $tag = $confession->cfs_number ? '#CBHCFS' . $confession->cfs_number : '#CBHCFS';
    $header = $tag . ($cat ? ' • ' . $cat['label'] : '');

    $lines = [$header, '', trim((string) $confession->content)];

    if ($includeAlias && !empty($confession->author_alias)) {
      $lines[] = '';
      $lines[] = '— ' . trim((string) $confession->author_alias);
    }

    if ($includeFooter) {
      $footerLines = $this->buildFooterLines($footerSettings, $cat['hashtag'] ?? null);
      if (count($footerLines) > 0) {
        $lines[] = '';
        array_push($lines, ...$footerLines);
      }
    }

    return implode("\n", $lines);
  }

  /**
   * Format multiple confessions into one combined batch post.
   *
   * @param Collection<int, Confession>|array<int, Confession> $confessions
   */
  public function formatBatchMessage($confessions, bool $includeAlias = true, ?array $footerSettings = null): string
  {
    $list = $confessions instanceof Collection ? $confessions->values()->all() : array_values($confessions);
    if (count($list) === 0) {
      return '';
    }
    if (count($list) === 1) {
      return $this->formatSingleMessage($list[0], true, $includeAlias, $footerSettings);
    }

    $settings = $this->footerSettings($footerSettings);

    $blocks = [];
    foreach ($list as $cfs) {
      $blocks[] = $this->formatSingleMessage($cfs, false, $includeAlias, $settings);
    }

    $batchSep = $settings['batch_separator'];
    $glue = $batchSep !== '' ? "\n\n{$batchSep}\n\n" : "\n\n";
    $body = implode($glue, $blocks);

    $footerLines = $this->buildFooterLines($settings, null);
    if (count($footerLines) > 0) {
      return $body . "\n\n" . implode("\n", $footerLines);
    }

    return $body;
  }

  /**
   * Publish a single confession to the configured Facebook Page.
   *
   * @return array{post_id: string, post_url: string}
   */
  public function publishConfession(Confession $confession, bool $includeAlias = true): array
  {
    $message = $this->formatSingleMessage($confession, true, $includeAlias);
    $images = $this->resolveImageUrls($confession->image_urls ?? []);

    return $this->publishToPage($message, $images);
  }

  /**
   * Publish multiple confessions as a single combined Facebook Page post.
   *
   * @param Collection<int, Confession>|array<int, Confession> $confessions
   * @return array{post_id: string, post_url: string}
   */
  public function publishBatch($confessions, bool $includeAlias = true): array
  {
    $list = $confessions instanceof Collection ? $confessions->values()->all() : array_values($confessions);
    if (count($list) === 0) {
      throw new RuntimeException('Không có confession nào để đăng.');
    }

    $message = $this->formatBatchMessage($list, $includeAlias);
    $images = [];
    foreach ($list as $cfs) {
      foreach ($this->resolveImageUrls($cfs->image_urls ?? []) as $url) {
        $images[] = $url;
        if (count($images) >= 10) {
          break 2;
        }
      }
    }

    return $this->publishToPage($message, $images);
  }

  /**
   * Core Graph API publisher supporting text-only, 1 photo, and multi-photo posts.
   *
   * @return array{post_id: string, post_url: string}
   */
  private function publishToPage(string $message, array $imageUrls = []): array
  {
    if (!$this->isConfigured()) {
      throw new RuntimeException('Chưa cấu hình FACEBOOK_PAGE_ID hoặc FACEBOOK_PAGE_ACCESS_TOKEN trên máy chủ.');
    }

    $pageId = $this->pageId();
    $token = $this->accessToken();
    $base = $this->graphBaseUrl();

    // Case 1: Text-only post via /{page-id}/feed
    if (count($imageUrls) === 0) {
      $data = $this->graphPost("{$base}/{$pageId}/feed", [
        'message' => $message,
        'access_token' => $token,
      ]);

      $postId = (string) ($data['id'] ?? '');
      if ($postId === '') {
        throw new RuntimeException('Facebook không trả về ID bài đăng.');
      }

      return [
        'post_id' => $postId,
        'post_url' => $this->resolvePermalink($postId),
      ];
    }

    // Case 2: Single photo post via /{page-id}/photos
    if (count($imageUrls) === 1) {
      $data = $this->graphPost("{$base}/{$pageId}/photos", [
        'url' => $imageUrls[0],
        'caption' => $message,
        'published' => true,
        'access_token' => $token,
      ]);

      $postId = (string) ($data['post_id'] ?? $data['id'] ?? '');
      if ($postId === '') {
        throw new RuntimeException('Facebook không trả về ID bài đăng ảnh.');
      }

      return [
        'post_id' => $postId,
        'post_url' => $this->resolvePermalink($postId),
      ];
    }

    // Case 3: Multi-photo post: upload each photo unpublished, then attach all to /{page-id}/feed
    $attachedMedia = [];
    foreach ($imageUrls as $imgUrl) {
      $photo = $this->graphPost("{$base}/{$pageId}/photos", [
        'url' => $imgUrl,
        'published' => false,
        'access_token' => $token,
      ]);
      $mediaId = (string) ($photo['id'] ?? '');
      if ($mediaId === '') {
        throw new RuntimeException('Không thể tải ảnh đính kèm lên Facebook.');
      }
      $attachedMedia[] = ['media_fbid' => $mediaId];
    }

    $data = $this->graphPost("{$base}/{$pageId}/feed", [
      'message' => $message,
      'attached_media' => $attachedMedia,
      'access_token' => $token,
    ]);

    $postId = (string) ($data['id'] ?? '');
    if ($postId === '') {
      throw new RuntimeException('Facebook không trả về ID bài đăng nhiều ảnh.');
    }

    return [
      'post_id' => $postId,
      'post_url' => $this->resolvePermalink($postId),
    ];
  }

  private function graphPost(string $url, array $payload): array
  {
    $response = Http::timeout(30)->acceptJson()->post($url, $payload);

    if (!$response->successful()) {
      $fbError = $response->json('error.message')
        ?? $response->body()
        ?? ('HTTP ' . $response->status());
      $fbCode = $response->json('error.code');
      $msg = $fbCode ? "Facebook API ({$fbCode}): {$fbError}" : "Facebook API: {$fbError}";

      Log::error('Facebook Graph API request failed', [
        'url' => $url,
        'status' => $response->status(),
        'error' => $response->json('error') ?? $response->body(),
      ]);

      throw new RuntimeException($msg);
    }

    return $response->json() ?? [];
  }

  /**
   * Fetch permalink_url when possible, falling back to `https://www.facebook.com/{postId}`.
   */
  private function resolvePermalink(string $postId): string
  {
    $fallback = 'https://www.facebook.com/' . $postId;

    try {
      $res = Http::timeout(10)->acceptJson()->get(
        $this->graphBaseUrl() . '/' . $postId,
        [
          'fields' => 'permalink_url',
          'access_token' => $this->accessToken(),
        ]
      );
      $permalink = $res->successful() ? trim((string) $res->json('permalink_url', '')) : '';
      if ($permalink !== '' && preg_match('#^https?://#i', $permalink)) {
        return $permalink;
      }
    } catch (\Throwable $e) {
      Log::warning('Could not fetch Facebook post permalink_url', [
        'post_id' => $postId,
        'error' => $e->getMessage(),
      ]);
    }

    return $fallback;
  }
}
