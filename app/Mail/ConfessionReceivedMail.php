<?php

namespace App\Mail;

use App\Models\Confession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Notifies staff/admins whenever a new anonymous confession is submitted
 * so they can review, assign a #CBHCFS number, and post it to Facebook.
 */
class ConfessionReceivedMail extends Mailable implements ShouldQueue
{
  use Queueable, SerializesModels;

  public const CATEGORY_LABELS = [
    'confession' => 'Tâm sự',
    'crush' => 'Crush / Tỏ tình',
    'study' => 'Học tập',
    'question' => 'Hỏi đáp',
    'memory' => 'Kỷ niệm CBH',
    'other' => 'Khác',
  ];

  public const PLATFORM_LABELS = [
    'web' => 'Web',
    'ios' => 'iOS',
    'android' => 'Android',
  ];

  public function __construct(public Confession $confession)
  {
  }

  public function envelope(): Envelope
  {
    $categoryLabel = self::CATEGORY_LABELS[$this->confession->category] ?? $this->confession->category;

    return new Envelope(
      subject: "[CBH Confession] Confession mới #{$this->confession->id} ({$categoryLabel})",
    );
  }

  public function content(): Content
  {
    $c = $this->confession;

    // Uploaded confession images are stored as relative `/storage/...` paths,
    // which need the API host prepended so email clients can open them.
    $resolvedImages = array_map(function ($url) {
      $str = (string) $url;
      if (preg_match('#^https?://#i', $str)) {
        return $str;
      }
      return 'https://api.chuyenbienhoa.com/' . ltrim($str, '/');
    }, $c->image_urls ?? []);

    return new Content(
      markdown: 'emails.confession_received',
      with: [
        'confession' => $c,
        'categoryLabel' => self::CATEGORY_LABELS[$c->category] ?? $c->category,
        'platformLabel' => self::PLATFORM_LABELS[$c->platform] ?? $c->platform,
        'senderLabel' => $c->author_alias ?: 'Ẩn danh',
        'imageUrls' => $resolvedImages,
        'adminUrl' => 'https://www.chuyenbienhoa.com/admin/confessions',
      ],
    );
  }
}
