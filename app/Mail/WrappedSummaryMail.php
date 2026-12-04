<?php

namespace App\Mail;

use App\Models\AuthAccount;
use App\Services\NewsletterSubscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class WrappedSummaryMail extends Mailable implements ShouldQueue
{
  use Queueable, SerializesModels;

  public function __construct(
    public AuthAccount $recipient,
    public int $year,
    public array $personal,
    public array $community,
    public array $examCountdown,
  ) {
  }

  public function envelope(): Envelope
  {
    return new Envelope(
      subject: 'Nhìn lại một năm của bạn trên CBH Online tới rồi đây!',
    );
  }

  public function headers(): Headers
  {
    $unsubscribeUrl = NewsletterSubscriptionService::unsubscribeUrl($this->recipient);

    return new Headers(
      text: [
        'List-Unsubscribe' => "<{$unsubscribeUrl}>",
        'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
      ],
    );
  }

  public function content(): Content
  {
    $siteUrl = rtrim(env('APP_UI_URL', 'https://www.chuyenbienhoa.com'), '/');

    return new Content(
      view: 'emails.wrapped_summary',
      with: [
        'siteUrl' => $siteUrl,
        'wrappedUrl' => 'https://cbh.onl/wrapped',
        'unsubscribeUrl' => NewsletterSubscriptionService::unsubscribeUrl($this->recipient),
      ],
    );
  }

  public function attachments(): array
  {
    return [];
  }
}
