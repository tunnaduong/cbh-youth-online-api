<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A token delta from Yoyo AI, broadcast immediately to chat clients. */
class AiStream implements ShouldBroadcastNow
{
  use Dispatchable, InteractsWithSockets, SerializesModels;

  public function __construct(
    public int $conversationId,
    public string $streamId,
    public int $userId,
    public ?string $avatarUrl,
    public string $delta = '',
    public bool $done = false,
    public ?array $message = null,
  ) {}

  public function broadcastOn()
  {
    return new PresenceChannel('chat.' . $this->conversationId);
  }

  public function broadcastAs()
  {
    return 'ai.stream';
  }

  public function broadcastWith()
  {
    return [
      'conversation_id' => $this->conversationId,
      'stream_id' => $this->streamId,
      'user_id' => $this->userId,
      'avatar_url' => $this->avatarUrl,
      'delta' => $this->delta,
      'done' => $this->done,
      'message' => $this->message,
    ];
  }
}
