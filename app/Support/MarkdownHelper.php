<?php

namespace App\Support;

use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;

class MarkdownHelper
{
  private const ALLOWED_IFRAME_HOSTS = [
    'youtube.com',
    'www.youtube.com',
    'youtube-nocookie.com',
    'www.youtube-nocookie.com',
    'player.vimeo.com',
    'w.soundcloud.com',
  ];

  public static function toSafeHtml(string $markdown, bool $withRichExtensions = true): string
  {
    $config = [
      'html_input' => 'strip',
      'allow_unsafe_links' => false,
      'renderer' => [
        'soft_break' => "<br>\n",
      ],
    ];

    $converter = new CommonMarkConverter($config);
    $converter->getEnvironment()->addExtension(new AutolinkExtension());
    if ($withRichExtensions) {
      $converter->getEnvironment()->addExtension(new StrikethroughExtension());
      $converter->getEnvironment()->addExtension(new TableExtension());
    }

    $html = $converter->convert($markdown)->getContent();

    if ($withRichExtensions) {
      $html = preg_replace_callback(
        '/(<(?:pre|code)\b[^>]*>.*?<\/(?:pre|code)>)|\|\|([^|\n]+?)\|\|/is',
        function ($m) {
          if (!empty($m[1])) {
            return $m[1];
          }
          return '<span class="spoiler">' . e($m[2]) . '</span>';
        },
        $html
      ) ?? $html;

      // Extract allowed iframes from raw Markdown and rebuild clean tags from
      // validated URLs only, dropping any attacker-controlled attributes.
      preg_match_all('#<iframe\b[^>]*\bsrc\s*=\s*(?:"([^"]+)"|\'([^\']+)\')[^>]*>.*?</iframe>#is', $markdown, $matches, PREG_SET_ORDER);
      foreach ($matches as $m) {
        $rawSrc = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
        $safeSrc = self::sanitizeIframeSrc($rawSrc);
        if ($safeSrc !== null) {
          $escapedSrc = htmlspecialchars($safeSrc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
          $html .= "\n<iframe src=\"{$escapedSrc}\" loading=\"lazy\" allowfullscreen frameborder=\"0\" referrerpolicy=\"strict-origin-when-cross-origin\" allow=\"accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share\"></iframe>";
        }
      }
    }

    return $html;
  }

  public static function sanitizeIframeSrc(string $rawSrc): ?string
  {
    $trimmed = trim(html_entity_decode($rawSrc, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($trimmed === '') {
      return null;
    }

    if (str_starts_with($trimmed, '//')) {
      $trimmed = 'https:' . $trimmed;
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts)) {
      return null;
    }

    $scheme = strtolower($parts['scheme'] ?? '');
    $host = strtolower($parts['host'] ?? '');
    if (!in_array($scheme, ['https', 'http'], true) || $host === '') {
      return null;
    }

    if (!in_array($host, self::ALLOWED_IFRAME_HOSTS, true)) {
      return null;
    }

    // Upgrade protocol/http embeds to https and reconstruct strictly from parsed URL.
    $path = $parts['path'] ?? '/';
    $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
    return 'https://' . $host . $path . $query;
  }
}
