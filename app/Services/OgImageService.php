<?php

namespace App\Services;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Share cards (og:image, 1200x630 JPEG) for posts, profiles and plain pages.
 *
 * They used to be drawn by the web site (next/og on Cloudflare Workers), which
 * ran out of the Workers CPU limit and sent empty images. Here they are drawn
 * with GD + FreeType, like TopicCoverService, at twice the size and scaled down
 * at the end so text, circles and rounded corners come out smooth.
 *
 * Data comes from the public API endpoints themselves (an internal guest
 * request), so a card shows exactly what a logged-out visitor may see:
 * private, followers-only, held or missing posts get the plain brand card.
 */
class OgImageService
{
  const W = 1200;
  const H = 630;
  const S = 2; // drawing scale

  const GREEN = '#319527';
  const GREEN_DARK = '#245c1f';
  const GREEN_SOFT = '#e3f8e0';
  const BRAND = 'Chuyên Biên Hòa Online';

  /** @var \GdImage */
  private $img;

  // ---------------------------------------------------------------- cards

  public function post(int $id): string
  {
    $post = $this->apiJson("/v1.0/topics/{$id}")['post'] ?? null;
    if (!$post || empty($post['title'])) {
      return $this->page(['label' => 'Bài viết']);
    }

    $anonymous = !empty($post['anonymous']);
    $author = $post['author'] ?? [];
    $authorName = $anonymous ? 'Người dùng ẩn danh' : ($author['profile_name'] ?? null ?: ($author['username'] ?? ''));
    $handle = $anonymous ? null : '@' . ($author['username'] ?? '');

    $avatar = $anonymous ? null : $this->loadImage('/v1.0/users/' . rawurlencode($author['username'] ?? '') . '/avatar');
    $cover = $this->loadImage($post['image_urls'][0] ?? null);

    $score = 0;
    foreach ($post['votes'] ?? [] as $v) {
      $score += (int) ($v['vote_value'] ?? 0);
    }
    $replies = (int) ($post['reply_count'] ?? 0); // "15+" / "01+"
    $comments = $replies > 0 ? $replies . '+' : '0';

    $this->begin();
    $this->frame(!empty($post['subforum']['name']) ? $this->truncate($post['subforum']['name'], 28) : null);

    $top = 126;
    $bottom = 498;
    $left = 52;
    $right = $cover ? 1148 - 340 - 36 : 1148;
    $width = $right - $left;

    // Title: big on two lines when it fits, else smaller on three.
    $title = $this->clean($post['title']);
    $big = $cover ? 48 : 58;
    $lines = $this->wrap($title, 'extra', $big, $width, 2, $fits);
    $size = $big;
    if (!$fits) {
      $size = 38;
      $lines = $this->wrap($title, 'extra', $size, $width, 3);
    }
    $y = $top;
    foreach ($lines as $line) {
      $this->text($line, $left, $y, $size, 'extra', '#111827', 1.16);
      $y += $size * 1.16;
    }

    // The start of the post, on a white page that fades out.
    $blocks = $this->blocks((string) ($post['description'] ?? $post['content'] ?? ''));
    $boxTop = (int) ($y + 22);
    if ($blocks && $bottom - $boxTop > 70) {
      $this->box($left, $boxTop, $width, $bottom - $boxTop, 24, '#ffffff', '#e1ebe0');
      // Lines stop above the rounded bottom edge; the fade ends there too, so
      // the box's own white shows below it and the corners stay round.
      $this->markdown($blocks, $left + 28, $boxTop + 22, $width - 56, $bottom - 22);
      $this->fade($left + 1, $bottom - 100, $width - 2, 78, '#ffffff');
    }

    if ($cover) {
      $this->image($cover, 1148 - 340, $top, 340, $bottom - $top, 24, '#e1ebe0');
    }

    // Footer: author on the left, counts on the right.
    $fy = 520;
    $this->avatar($avatar, $authorName, $left, $fy + 1, 56, false);
    $nameX = $left + 56 + 14;
    $name = $this->truncate($this->clean($authorName), 32);
    $this->text($name, $nameX, $fy, 26, 'extra', '#111827', 1.2);
    if (!$anonymous && !empty($author['verified'])) {
      $this->tick($nameX + $this->width($name, 'extra', 26) + 8, $fy + 4, 24);
    }
    $sub = implode('  ·  ', array_filter([$handle, $post['created_at'] ?? null]));
    $this->text($sub, $nameX, $fy + 32, 20, 'regular', '#6b7280', 1.2);

    $x = 1148;
    foreach ([['eye', $this->count($post['view_count'] ?? 0)], ['comment', $comments], ['up', $this->count($score)]] as [$icon, $value]) {
      $x -= $this->stat($icon, $value, null, $x, $fy + 6, true) + 12;
    }

    return $this->finish();
  }

  public function profile(string $username): string
  {
    $data = $this->apiJson('/v1.0/users/' . rawurlencode($username) . '/profile');
    $user = $data['user'] ?? $data;
    if (!$user || empty($user['username'])) {
      return $this->page(['label' => 'Hồ sơ']);
    }

    $profile = $user['profile'] ?? [];
    $stats = $user['stats'] ?? [];
    $name = $this->clean($profile['profile_name'] ?? '') ?: $user['username'];
    $tier = $user['member_tier']['name'] ?? null;
    $bio = $this->clean((string) ($profile['bio'] ?? ''));

    $avatar = $this->loadImage($profile['profile_picture'] ?? null);
    $cover = $this->loadImage($profile['cover_photo_url'] ?? null);

    $this->begin();
    $this->frame('Hồ sơ thành viên');

    $cx = 52;
    $cy = 126;
    $cw = 1096;
    $ch = 578 - $cy;
    $this->box($cx, $cy, $cw, $ch, 28, '#ffffff', '#e1ebe0');

    // Banner: the cover photo, else a green gradient. Only the top corners round.
    $bannerH = 170;
    if ($cover) {
      $this->image($cover, $cx + 1, $cy + 1, $cw - 2, $bannerH, 27, null, true);
    } else {
      $this->hGradient($cx + 1, $cy + 1, $cw - 2, $bannerH, [self::GREEN_DARK, self::GREEN, '#65cd5b'], 27);
    }

    $this->avatar($avatar, $name, $cx + 40, $cy + $bannerH - 64, 152, true);

    // Name block beside the avatar (below the banner), counts along the bottom.
    $x = $cx + 40 + 152 + 24;
    $y = $cy + $bannerH + 12;
    $nameText = $this->truncate($name, 28);
    $this->text($nameText, $x, $y, 50, 'extra', '#111827', 1.2);
    $after = $x + $this->width($nameText, 'extra', 50) + 12;
    if (!empty($profile['verified'])) {
      $this->tick($after, $y + 11, 38);
      $after += 38 + 12;
    }
    if (($profile['role'] ?? null) === 'admin') {
      $this->chip('Quản trị viên', $after, $y + 8, true);
    }
    $y += 62;

    $line = '@' . $user['username'];
    $this->text($line, $x, $y, 26, 'regular', '#6b7280', 1.3);
    if ($tier) {
      $this->text('·  ' . $tier, $x + $this->width($line, 'regular', 26) + 14, $y, 26, 'bold', self::GREEN_DARK, 1.3);
    }
    $y += 40;

    if ($bio !== '') {
      foreach ($this->wrap($bio, 'regular', 28, $cx + $cw - 40 - $x, 1) as $l) {
        $this->text($l, $x, $y, 28, 'regular', '#374151', 1.4);
      }
    }

    $sx = $cx + 40;
    $sy = 578 - 26 - 46;
    foreach ([
      ['file', $this->count($stats['posts'] ?? 0), 'bài viết'],
      ['users', $this->count($stats['followers'] ?? 0), 'người theo dõi'],
      ['star', $this->count($stats['activity_points'] ?? 0), 'điểm'],
    ] as [$icon, $value, $label]) {
      $sx += $this->stat($icon, $value, $label, $sx, $sy) + 12;
    }

    return $this->finish();
  }

  /** Brand card with a title: generic pages, and unknown / private content. */
  public function page(array $q): string
  {
    $title = $this->truncate($this->clean((string) ($q['title'] ?? '')), 80) ?: 'Diễn đàn học sinh Chuyên Biên Hòa';
    $description = $this->truncate($this->clean((string) ($q['description'] ?? '')), 180)
      ?: 'Cộng đồng học sinh THPT Chuyên Biên Hòa, Hà Nam: hỏi đáp, chia sẻ, tin tức và tài liệu.';
    $label = $this->truncate($this->clean((string) ($q['label'] ?? '')), 24) ?: null;

    $this->begin();
    $this->frame($label);

    $size = mb_strlen($title) > 40 ? 68 : 84;
    $titleLines = $this->wrap($title, 'extra', $size, 1096, 3);
    $descLines = $this->wrap($description, 'regular', 34, 1096, 2);

    $height = count($titleLines) * $size * 1.1 + 24 + count($descLines) * 34 * 1.4;
    $y = 126 + (int) ((540 - 126 - $height) / 2);
    foreach ($titleLines as $l) {
      $this->text($l, 52, $y, $size, 'extra', '#111827', 1.1);
      $y += $size * 1.1;
    }
    $y += 24;
    foreach ($descLines as $l) {
      $this->text($l, 52, $y, 34, 'regular', '#4b5563', 1.4);
      $y += 34 * 1.4;
    }

    $this->text('chuyenbienhoa.com', 52, 546, 26, 'bold', self::GREEN_DARK, 1.2);

    return $this->finish();
  }

  // ---------------------------------------------------------------- data

  /** JSON of a public API endpoint, as a guest. */
  protected function apiJson(string $path): ?array
  {
    try {
      $res = $this->dispatch($path);
      if ($res->getStatusCode() !== 200) {
        return null;
      }
      $data = json_decode((string) $res->getContent(), true);
      return is_array($data) ? $data : null;
    } catch (\Throwable $e) {
      Log::warning('OgImageService: API call failed', ['path' => $path, 'error' => $e->getMessage()]);
      return null;
    }
  }

  private function dispatch(string $path)
  {
    $request = Request::create($path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    return app(HttpKernel::class)->handle($request);
  }

  /**
   * Picture bytes as a GD image, or null. Our own URLs are read from disk or
   * answered in-process (the server would otherwise call itself through
   * Cloudflare); other hosts are downloaded.
   */
  protected function loadImage(?string $url, int $depth = 0)
  {
    if (!$url || $depth > 2) {
      return null;
    }
    $bytes = null;
    try {
      $parts = parse_url($url);
      $host = $parts['host'] ?? null;
      $path = $parts['path'] ?? '';
      $own = $host === null || in_array($host, $this->ownHosts(), true);

      if ($own && str_starts_with($path, '/storage/')) {
        $file = public_path(rawurldecode($path));
        $bytes = is_file($file) && filesize($file) < 15 * 1024 * 1024 ? file_get_contents($file) : null;
      } elseif ($own) {
        $res = $this->dispatch($path . (isset($parts['query']) ? '?' . $parts['query'] : ''));
        if ($res->isRedirection()) {
          return $this->loadImage($res->headers->get('Location'), $depth + 1);
        }
        if ($res->getStatusCode() === 200) {
          $bytes = $res instanceof BinaryFileResponse
            ? file_get_contents($res->getFile()->getPathname())
            : $res->getContent();
        }
      } elseif (preg_match('#^https?://#i', $url)) {
        $res = Http::timeout(5)->get($url);
        $bytes = $res->successful() ? $res->body() : null;
      }

      if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 15 * 1024 * 1024) {
        return null;
      }
      $img = @imagecreatefromstring($bytes);
      return $img ?: null;
    } catch (\Throwable $e) {
      return null;
    }
  }

  private function ownHosts(): array
  {
    return array_filter([
      parse_url((string) config('app.url'), PHP_URL_HOST),
      'api.chuyenbienhoa.com',
    ]);
  }

  // ---------------------------------------------------------------- layout pieces

  private function begin(): void
  {
    $this->img = imagecreatetruecolor(self::W * self::S, self::H * self::S);
    imagealphablending($this->img, true);
    imagefilledrectangle($this->img, 0, 0, self::W * self::S, self::H * self::S, $this->color('#f6fbf5'));
    // the two soft green glows in the corners
    $this->glow(self::W, 0, 0.45 * 1350, '#c7f0c2');
    $this->glow(0, self::H, 0.50 * 1350, self::GREEN_SOFT);
  }

  private function finish(): string
  {
    $out = imagecreatetruecolor(self::W, self::H);
    imagecopyresampled($out, $this->img, 0, 0, 0, 0, self::W, self::H, self::W * self::S, self::H * self::S);
    imagedestroy($this->img);
    ob_start();
    imagejpeg($out, null, 90);
    imagedestroy($out);
    return (string) ob_get_clean();
  }

  /** Logo + site name on top, an optional chip on the right. */
  private function frame(?string $right): void
  {
    $logo = @imagecreatefrompng(public_path('images/logo.png'));
    if ($logo) {
      $this->placeImage($logo, 52, 53, 46, 46);
      imagedestroy($logo);
    }
    $this->text(self::BRAND, 52 + 46 + 14, 52, 28, 'extra', self::GREEN_DARK, 1.71);
    if ($right) {
      $w = $this->chipWidth($right, 24);
      $this->chip($right, 1148 - $w, 52 + 1, false);
    }
  }

  private function chipWidth(string $text, int $size): int
  {
    return $this->width($text, 'bold', $size) + 40;
  }

  private function chip(string $text, float $x, float $y, bool $strong): void
  {
    $w = $this->chipWidth($text, 24);
    $h = 46;
    $this->box($x, $y, $w, $h, $h / 2, $strong ? self::GREEN : self::GREEN_SOFT);
    $this->text($text, $x + 20, $y, 24, 'bold', $strong ? '#ffffff' : self::GREEN_DARK, $h / 24);
  }

  /** A rounded white pill with an icon, a value and an optional label; returns its width. */
  private function stat(string $icon, string $value, ?string $label, float $x, float $y, bool $alignRight = false): int
  {
    $w = 18 + 22 + 8 + $this->width($value, 'bold', 24) + ($label ? 8 + $this->width($label, 'regular', 24) : 0) + 18;
    if ($alignRight) {
      $x -= $w;
    }
    $h = 46;
    $this->box($x, $y, $w, $h, $h / 2, '#ffffff', '#e5e7eb');
    $this->icon($icon, $x + 18, $y + 12, 22, '#6b7280');
    $tx = $x + 18 + 22 + 8;
    $this->text($value, $tx, $y, 24, 'bold', '#374151', $h / 24);
    if ($label) {
      $this->text($label, $tx + $this->width($value, 'bold', 24) + 8, $y, 24, 'regular', '#6b7280', $h / 24);
    }
    return (int) $w;
  }

  private function avatar($img, string $name, float $x, float $y, int $size, bool $ring): void
  {
    $border = $ring ? 6 : 2;
    $this->circle($x + $size / 2, $y + $size / 2, $size / 2, $ring ? '#ffffff' : '#e5e7eb');
    $inner = $size - 2 * $border;
    if ($img) {
      $this->image($img, $x + $border, $y + $border, $inner, $inner, $inner / 2);
      return;
    }
    $this->circle($x + $size / 2, $y + $size / 2, $inner / 2, self::GREEN);
    $letter = mb_strtoupper(mb_substr(trim($name) ?: '?', 0, 1));
    $fs = (int) round($size * 0.46);
    $lw = $this->width($letter, 'extra', $fs);
    $this->text($letter, $x + ($size - $lw) / 2, $y + ($size - $fs * 1.2) / 2, $fs, 'extra', '#ffffff', 1.2);
  }

  private function tick(float $x, float $y, int $size): void
  {
    $r = $size * 11 / 24;
    $this->circle($x + $size / 2, $y + $size / 2, $r, self::GREEN);
    $k = $size / 24;
    $this->polyline([[7, 12.5], [10.2, 15.7], [17, 8.8]], $x, $y, $k, 2.6 * $k, '#ffffff');
  }

  private function icon(string $name, float $x, float $y, int $size, string $color): void
  {
    $k = $size / 24;
    $t = 2 * $k;
    switch ($name) {
      case 'up':
        $this->polyline([[12, 19], [12, 5]], $x, $y, $k, $t, $color);
        $this->polyline([[5, 12], [12, 5], [19, 12]], $x, $y, $k, $t, $color);
        break;
      case 'comment':
        $this->ring($x + 12 * $k, $y + 11.5 * $k, 9 * $k, 8.4 * $k, $t, $color);
        $this->polyline([[6, 17.5], [3.5, 21], [9, 19.3]], $x, $y, $k, $t, $color);
        break;
      case 'eye':
        $this->ring($x + 12 * $k, $y + 12 * $k, 10 * $k, 6.5 * $k, $t, $color);
        $this->ring($x + 12 * $k, $y + 12 * $k, 3 * $k, 3 * $k, $t, $color);
        break;
      case 'users':
        $this->ring($x + 9 * $k, $y + 7 * $k, 4 * $k, 4 * $k, $t, $color);
        $this->polyline([[1, 21], [1, 19], [3, 16], [5, 15], [13, 15], [15, 16], [17, 19], [17, 21]], $x, $y, $k, $t, $color);
        $this->polyline([[16, 3.1], [19, 5], [19.5, 7], [19, 9], [16, 10.9]], $x, $y, $k, $t, $color);
        $this->polyline([[20, 15.1], [22, 17], [23, 19], [23, 21]], $x, $y, $k, $t, $color);
        break;
      case 'file':
        $this->polyline([[14, 2], [6, 2], [4, 4], [4, 20], [6, 22], [18, 22], [20, 20], [20, 8], [14, 2], [14, 8], [20, 8]], $x, $y, $k, $t, $color);
        $this->polyline([[8, 13], [16, 13]], $x, $y, $k, $t, $color);
        $this->polyline([[8, 17], [14, 17]], $x, $y, $k, $t, $color);
        break;
      case 'star':
        $this->polyline([[12, 2], [15.1, 8.3], [22, 9.3], [17, 14.2], [18.2, 21], [12, 17.8], [5.8, 21], [7, 14.2], [2, 9.3], [8.9, 8.3], [12, 2]], $x, $y, $k, $t, $color);
        break;
    }
  }

  // ---------------------------------------------------------------- markdown

  /** Markdown to [type, text] blocks: h | p | li | quote | code. */
  private function blocks(string $markdown): array
  {
    // tags first, entities after: an escaped "&lt;" in the text is not a tag
    $markdown = preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $markdown) ?? $markdown;
    $markdown = preg_replace('/<[a-zA-Z\/!][^>\n]*>/', '', $markdown) ?? $markdown;
    $markdown = html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $blocks = [];
    $inCode = false;
    $code = [];

    foreach (preg_split('/\R/u', $markdown) as $raw) {
      if (preg_match('/^\s*```/', $raw)) {
        if ($inCode && $code) {
          $blocks[] = ['code', implode(' ', array_slice($code, 0, 3))];
        }
        $inCode = !$inCode;
        $code = [];
        continue;
      }
      if ($inCode) {
        if (trim($raw) !== '') {
          $code[] = trim($raw);
        }
        continue;
      }

      $line = trim(rtrim(trim($raw), '\\'));
      if ($line === '' || preg_match('/^([-*_]\s*){3,}$/', $line) || str_starts_with($line, '|')) {
        continue;
      }

      $type = 'p';
      if (preg_match('/^#{1,6}\s+(.*)$/u', $line, $m)) {
        [$type, $line] = ['h', $m[1]];
      } elseif (preg_match('/^(?:[-*+]|\d{1,2}[.)])\s+(.*)$/u', $line, $m)) {
        [$type, $line] = ['li', $m[1]];
      } elseif (preg_match('/^>\s?(.*)$/u', $line, $m)) {
        [$type, $line] = ['quote', $m[1]];
      }

      $line = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $line) ?? $line;
      $line = preg_replace('/(\*\*|__|~~|`|\|\|)/u', '', $line) ?? $line;
      $line = preg_replace('/(?<![\p{L}\p{N}])[*_](?=\S)|(?<=\S)[*_](?![\p{L}\p{N}])/u', '', $line) ?? $line;
      $line = $this->clean($line);
      if ($line === '') {
        continue;
      }
      // merge consecutive paragraph lines (single newlines inside a paragraph)
      $blocks[] = [$type, $line];
      if (count($blocks) >= 12) {
        break;
      }
    }

    return $blocks;
  }

  private function markdown(array $blocks, float $x, float $y, float $width, float $bottom): void
  {
    $styles = [
      'h' => [28, 'extra', '#111827', 1.3],
      'p' => [26, 'regular', '#374151', 1.45],
      'li' => [26, 'regular', '#374151', 1.4],
      'quote' => [26, 'regular', '#4b5563', 1.4],
      'code' => [22, 'regular', '#d1fae5', 1.45],
    ];

    foreach ($blocks as [$type, $text]) {
      [$size, $weight, $color, $lh] = $styles[$type];
      if ($y + $size * $lh > $bottom) {
        break;
      }
      $indent = match ($type) {
        'li' => 24,
        'quote' => 22,
        'code' => 18,
        default => 0,
      };
      $lines = $this->wrap($text, $weight, $size, $width - $indent - ($type === 'code' ? 18 : 0), 4);
      $room = (int) floor(($bottom - $y - ($type === 'code' ? 24 : 0)) / ($size * $lh));
      if ($room < 1) {
        break;
      }
      $lines = array_slice($lines, 0, $room);
      $height = count($lines) * $size * $lh;

      if ($type === 'li') {
        $this->circle($x + 5, $y + $size * $lh / 2, 5, self::GREEN);
      } elseif ($type === 'quote') {
        $this->box($x, $y, 6, $height, 0, self::GREEN);
      } elseif ($type === 'code') {
        $this->box($x, $y, $width, $height + 24, 14, '#1f2937');
        $y += 12;
      }

      foreach ($lines as $line) {
        $this->text($line, $x + $indent, $y, $size, $weight, $color, $lh);
        $y += $size * $lh;
      }
      $y += 12 + ($type === 'code' ? 12 : 0);
    }
  }

  // ---------------------------------------------------------------- text

  private function font(string $weight): string
  {
    $dir = resource_path('fonts/Inter/');
    return $dir . match ($weight) {
      'extra' => 'Inter-ExtraBold.ttf',
      'bold' => 'Inter-Bold.otf',
      default => 'Inter-Regular.otf',
    };
  }

  /**
   * Draw one line whose CSS line box (font size × line height) starts at $top.
   * GD sizes are points at 96 dpi, so px × 0.75.
   */
  private function text(string $text, float $x, float $top, float $px, string $weight, string $color, float $lineHeight): void
  {
    if ($text === '') {
      return;
    }
    // Inter: ascender 0.96875, descender 0.2421875 of the em
    $baseline = $top + ($lineHeight - 1.2109) / 2 * $px + 0.96875 * $px;
    imagettftext(
      $this->img,
      $px * 0.75 * self::S,
      0,
      (int) round($x * self::S),
      (int) round($baseline * self::S),
      $this->color($color),
      $this->font($weight),
      $text
    );
  }

  private function width(string $text, string $weight, float $px): int
  {
    if ($text === '') {
      return 0;
    }
    $box = imagettfbbox($px * 0.75 * self::S, 0, $this->font($weight), $text);
    return $box ? (int) ceil(abs($box[2] - $box[0]) / self::S) : 0;
  }

  /** Word-wrap to a pixel width; the last allowed line gets an ellipsis. */
  private function wrap(string $text, string $weight, float $px, float $width, int $maxLines, ?bool &$fits = null): array
  {
    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $lines = [];
    $current = '';
    foreach ($words as $word) {
      $try = $current === '' ? $word : $current . ' ' . $word;
      if ($this->width($try, $weight, $px) <= $width) {
        $current = $try;
        continue;
      }
      if ($current !== '') {
        $lines[] = $current;
      }
      $current = $word;
      while ($this->width($current, $weight, $px) > $width && mb_strlen($current) > 1) {
        $cut = mb_strlen($current) - 1;
        while ($cut > 1 && $this->width(mb_substr($current, 0, $cut), $weight, $px) > $width) {
          $cut--;
        }
        $lines[] = mb_substr($current, 0, $cut);
        $current = mb_substr($current, $cut);
      }
    }
    if ($current !== '') {
      $lines[] = $current;
    }

    $fits = count($lines) <= $maxLines;
    if (!$fits) {
      $lines = array_slice($lines, 0, $maxLines);
      $last = rtrim($lines[$maxLines - 1], ' ,.;:-');
      while ($last !== '' && $this->width($last . '…', $weight, $px) > $width) {
        $last = rtrim(mb_substr($last, 0, -1));
      }
      $lines[$maxLines - 1] = $last . '…';
    }
    return $lines;
  }

  /** Drop what Inter cannot draw (emoji, flags, private-use) and tidy spaces. */
  private function clean(string $text): string
  {
    $text = preg_replace('/[\x{1F000}-\x{1FFFF}\x{2190}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200B}-\x{200F}\x{E000}-\x{F8FF}\x{E0000}-\x{E007F}]/u', '', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
  }

  private function truncate(string $text, int $max): string
  {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)) . '…';
  }

  private function count($n): string
  {
    $v = (float) $n;
    if ($v >= 1_000_000) {
      return rtrim(rtrim(number_format($v / 1_000_000, 1, '.', ''), '0'), '.') . 'M';
    }
    if ($v >= 1_000) {
      return rtrim(rtrim(number_format($v / 1_000, 1, '.', ''), '0'), '.') . 'K';
    }
    return (string) (int) $v;
  }

  // ---------------------------------------------------------------- drawing (1x coordinates)

  private function color(string $hex, int $alpha = 0): int
  {
    $hex = ltrim($hex, '#');
    return imagecolorallocatealpha($this->img, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $alpha);
  }

  private function circle(float $cx, float $cy, float $r, string $color): void
  {
    $d = (int) round(2 * $r * self::S);
    imagefilledellipse($this->img, (int) round($cx * self::S), (int) round($cy * self::S), $d, $d, $this->color($color));
  }

  /** Ellipse outline of a given stroke width. */
  private function ring(float $cx, float $cy, float $rx, float $ry, float $stroke, string $color): void
  {
    imagesetthickness($this->img, max(1, (int) round($stroke * self::S)));
    imagearc($this->img, (int) round($cx * self::S), (int) round($cy * self::S), (int) round(2 * $rx * self::S), (int) round(2 * $ry * self::S), 0, 360, $this->color($color));
    imagesetthickness($this->img, 1);
  }

  /** Lines through points given in a 24-unit icon box, scaled by $k. Round joins. */
  private function polyline(array $points, float $x, float $y, float $k, float $stroke, string $color): void
  {
    $c = $this->color($color);
    $t = max(1, (int) round($stroke * self::S));
    imagesetthickness($this->img, $t);
    $prev = null;
    foreach ($points as [$px, $py]) {
      $p = [(int) round(($x + $px * $k) * self::S), (int) round(($y + $py * $k) * self::S)];
      if ($prev) {
        imageline($this->img, $prev[0], $prev[1], $p[0], $p[1], $c);
      }
      imagefilledellipse($this->img, $p[0], $p[1], $t, $t, $c);
      $prev = $p;
    }
    imagesetthickness($this->img, 1);
  }

  /** Filled rounded rectangle, with an optional 1px border. */
  private function box(float $x, float $y, float $w, float $h, float $r, ?string $fill, ?string $border = null): void
  {
    if ($fill === null) {
      return;
    }
    if ($border) {
      $this->roundRect($x, $y, $w, $h, $r, $border);
      $this->roundRect($x + 1, $y + 1, $w - 2, $h - 2, max(0, $r - 1), $fill);
    } else {
      $this->roundRect($x, $y, $w, $h, $r, $fill);
    }
  }

  private function roundRect(float $x, float $y, float $w, float $h, float $r, string $color): void
  {
    $c = $this->color($color);
    $x1 = (int) round($x * self::S);
    $y1 = (int) round($y * self::S);
    $x2 = (int) round(($x + $w) * self::S) - 1;
    $y2 = (int) round(($y + $h) * self::S) - 1;
    $r = (int) round(min($r, $w / 2, $h / 2) * self::S);
    if ($r <= 0) {
      imagefilledrectangle($this->img, $x1, $y1, $x2, $y2, $c);
      return;
    }
    imagefilledrectangle($this->img, $x1 + $r, $y1, $x2 - $r, $y2, $c);
    imagefilledrectangle($this->img, $x1, $y1 + $r, $x2, $y2 - $r, $c);
    foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
      imagefilledellipse($this->img, $cx, $cy, 2 * $r, 2 * $r, $c);
    }
  }

  /** Transparent-to-solid vertical fade over an area. */
  private function fade(float $x, float $y, float $w, float $h, string $color): void
  {
    $x1 = (int) round($x * self::S);
    $x2 = (int) round(($x + $w) * self::S);
    $y1 = (int) round($y * self::S);
    $span = max(1, (int) round($h * self::S));
    for ($i = 0; $i < $span; $i++) {
      $alpha = (int) round(127 - 127 * ($i / $span));
      imageline($this->img, $x1, $y1 + $i, $x2, $y1 + $i, $this->color($color, max(0, min(127, $alpha))));
    }
  }

  /** Soft radial glow: stacked translucent discs, strongest at the centre. */
  private function glow(float $cx, float $cy, float $radius, string $color): void
  {
    $steps = 36;
    for ($i = 0; $i < $steps; $i++) {
      $r = $radius * (1 - $i / $steps);
      $d = (int) round(2 * $r * self::S);
      imagefilledellipse($this->img, (int) round($cx * self::S), (int) round($cy * self::S), $d, $d, $this->color($color, 120));
    }
  }

  /** Left-to-right gradient through the given colours, top corners rounded. */
  private function hGradient(float $x, float $y, float $w, float $h, array $stops, float $r): void
  {
    $layer = imagecreatetruecolor((int) round($w * self::S), (int) round($h * self::S));
    $lw = imagesx($layer);
    $lh = imagesy($layer);
    $rgb = array_map(fn ($hex) => sscanf(ltrim($hex, '#'), '%02x%02x%02x'), $stops);
    $segments = count($rgb) - 1;
    for ($i = 0; $i < $lw; $i++) {
      $t = $i / max(1, $lw - 1) * $segments;
      $s = min($segments - 1, (int) floor($t));
      $f = $t - $s;
      $c = imagecolorallocate(
        $layer,
        (int) round($rgb[$s][0] + ($rgb[$s + 1][0] - $rgb[$s][0]) * $f),
        (int) round($rgb[$s][1] + ($rgb[$s + 1][1] - $rgb[$s][1]) * $f),
        (int) round($rgb[$s][2] + ($rgb[$s + 1][2] - $rgb[$s][2]) * $f),
      );
      imageline($layer, $i, 0, $i, $lh, $c);
    }
    $this->roundCorners($layer, (int) round($r * self::S), true);
    imagecopy($this->img, $layer, (int) round($x * self::S), (int) round($y * self::S), 0, 0, $lw, $lh);
    imagedestroy($layer);
  }

  /** Cover-fit a picture into a box, with rounded corners and an optional border. */
  private function image($src, float $x, float $y, float $w, float $h, float $r = 0, ?string $border = null, bool $topOnly = false): void
  {
    if ($border) {
      $this->roundRect($x, $y, $w, $h, $r, $border);
      [$x, $y, $w, $h, $r] = [$x + 1, $y + 1, $w - 2, $h - 2, max(0, $r - 1)];
    }
    $dw = (int) round($w * self::S);
    $dh = (int) round($h * self::S);
    $layer = imagecreatetruecolor($dw, $dh);
    imagealphablending($layer, false);
    imagesavealpha($layer, true);

    $sw = imagesx($src);
    $sh = imagesy($src);
    $scale = max($dw / $sw, $dh / $sh);
    $cw = (int) round($dw / $scale);
    $ch = (int) round($dh / $scale);
    imagecopyresampled($layer, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $dw, $dh, $cw, $ch);

    $this->roundCorners($layer, (int) round($r * self::S), $topOnly);
    imagealphablending($this->img, true);
    imagecopy($this->img, $layer, (int) round($x * self::S), (int) round($y * self::S), 0, 0, $dw, $dh);
    imagedestroy($layer);
  }

  private function placeImage($src, float $x, float $y, float $w, float $h): void
  {
    imagealphablending($this->img, true);
    imagecopyresampled($this->img, $src, (int) round($x * self::S), (int) round($y * self::S), 0, 0, (int) round($w * self::S), (int) round($h * self::S), imagesx($src), imagesy($src));
  }

  /** Make the pixels outside rounded corners transparent (only the corner squares are scanned). */
  private function roundCorners($layer, int $r, bool $topOnly = false): void
  {
    if ($r <= 0) {
      return;
    }
    imagealphablending($layer, false);
    imagesavealpha($layer, true);
    $w = imagesx($layer);
    $h = imagesy($layer);
    $r = min($r, intdiv($w, 2), intdiv($h, 2));
    $clear = imagecolorallocatealpha($layer, 0, 0, 0, 127);
    $corners = [[0, 0, $r, $r], [$w - $r, 0, $w - $r - 1, $r]];
    if (!$topOnly) {
      $corners[] = [0, $h - $r, $r, $h - $r - 1];
      $corners[] = [$w - $r, $h - $r, $w - $r - 1, $h - $r - 1];
    }
    foreach ($corners as [$ox, $oy, $cx, $cy]) {
      for ($py = $oy; $py < $oy + $r; $py++) {
        for ($px = $ox; $px < $ox + $r; $px++) {
          $dx = $px + 0.5 - ($cx + 0.5);
          $dy = $py + 0.5 - ($cy + 0.5);
          if ($dx * $dx + $dy * $dy > $r * $r) {
            imagesetpixel($layer, $px, $py, $clear);
          }
        }
      }
    }
  }
}
