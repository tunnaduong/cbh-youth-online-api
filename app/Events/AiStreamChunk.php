<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AiStreamChunk implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $conversationId;
    public $userId;
    public $avatarUrl;
    public $streamId;
    public $content;
    public $done;

    public function __construct($conversationId, $userId, $avatarUrl, string $streamId, string $content, bool $done = false)
    {
        $this->conversationId = $conversationId;
        $this->userId = $userId;
        $this->avatarUrl = $avatarUrl;
        $this->streamId = $streamId;
        $this->content = $content;
        $this->done = $done;
    }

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
            'user_id' => $this->userId,
            'avatar_url' => $this->avatarUrl,
            'stream_id' => $this->streamId,
            'content' => $this->content,
            'done' => $this->done,
        ];
    }
}
