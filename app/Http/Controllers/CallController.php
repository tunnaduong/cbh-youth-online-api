<?php

namespace App\Http\Controllers;

use App\Events\CallAnswered;
use App\Events\CallEnded;
use App\Events\CallInitiated;
use App\Events\CallRejected;
use App\Events\CallSignaled;
use App\Events\MessageSent;
use App\Models\AuthAccount;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ProfileThemeService;
use App\Services\PushNotificationService;
use App\Support\UserBlocks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CallController extends Controller
{
  /**
   * Return default and environment-configured WebRTC STUN/TURN servers.
   */
  public function iceServers()
  {
    return response()->json([
      'ice_servers' => $this->getIceServersList(),
    ]);
  }

  /**
   * Get the current active or ringing call for the authenticated user, if any.
   */
  public function activeCall(Request $request)
  {
    $user = Auth::user();
    $requestedCallId = $request->query('call_id');

    $query = Call::where(function ($q) use ($user) {
      $q->where('caller_id', $user->id)
        ->orWhere('receiver_id', $user->id)
        ->orWhereHas('conversation.participants', function ($pq) use ($user) {
          $pq->where('cyo_auth_accounts.id', $user->id);
        });
    });

    if ($requestedCallId) {
      $call = (clone $query)->where('id', (int) $requestedCallId)->first();
    } else {
      $call = (clone $query)
        ->whereIn('status', ['ringing', 'accepted'])
        ->where(function ($q) {
          // Ringing calls expire after 60 seconds; accepted ongoing calls allowed up to 60 minutes
          $q->where(function ($rq) {
            $rq->where('status', 'ringing')
              ->where('created_at', '>=', now()->subSeconds(60));
          })->orWhere(function ($aq) {
            $aq->where('status', 'accepted')
              ->where('created_at', '>=', now()->subMinutes(60));
          });
        })
        ->latest()
        ->first();
    }

    if (!$call) {
      return response()->json(['call' => null, 'signals' => []]);
    }

    $caller = AuthAccount::with('profile')->find($call->caller_id);
    $receiver = $call->receiver_id ? AuthAccount::with('profile')->find($call->receiver_id) : null;

    return response()->json([
      'call' => $this->formatCallPayload($call, $caller, $receiver),
      'signals' => $this->getMergedCallSignals($call->id, (int) $request->query('since_seq', 0)),
      'audio_chunks' => Cache::get("call_audio:{$call->id}", []),
      'ice_servers' => $this->getIceServersList(),
    ]);
  }

  /**
   * Initiate a new voice or video call in a conversation.
   */
  public function initiate(Request $request, $conversationId)
  {
    $user = Auth::user();

    $conversation = Conversation::with(['participants.profile'])
      ->find($conversationId);

    if (!$conversation || !$conversation->hasParticipant($user->id)) {
      return response()->json([
        'message' => 'Bạn không có quyền tham gia cuộc trò chuyện này.',
      ], 403);
    }

    // Disallow group calls
    if ($conversation->type === 'group' || !empty($conversation->is_group)) {
      return response()->json([
        'message' => 'Tính năng cuộc gọi chỉ hỗ trợ cuộc trò chuyện 1-1, không hỗ trợ nhóm.',
      ], 422);
    }

    // Direct (1-on-1) call checks
    $receiver = $conversation->participants->firstWhere('id', '!=', $user->id);

    if (!$receiver) {
      return response()->json([
        'message' => 'Không tìm thấy người nhận cuộc gọi.',
      ], 404);
    }

    // Disallow calls to AI bots
    if (!empty($receiver->is_ai) || ($receiver->role ?? '') === 'ai') {
      return response()->json([
        'message' => 'Không thể thực hiện cuộc gọi với trợ lý AI.',
      ], 422);
    }

    // Check block status both ways
    if (UserBlocks::isBlockedEitherWay((int) $user->id, (int) $receiver->id)) {
      return response()->json([
        'message' => 'Không thể thực hiện cuộc gọi với người dùng này.',
      ], 403);
    }

    // Check if an ongoing or ringing call is already active
    $activeCall = Call::where('conversation_id', $conversation->id)
      ->whereIn('status', ['ringing', 'accepted'])
      ->where('created_at', '>=', now()->subMinutes(3))
      ->first();

    if ($activeCall) {
      if ($activeCall->status === 'ringing' && ((int) $activeCall->caller_id === (int) $user->id || $activeCall->created_at < now()->subSeconds(45))) {
        $activeCall->status = 'cancelled';
        $activeCall->end_reason = 'cancelled';
        $activeCall->ended_at = now();
        $activeCall->save();
      } else {
        return response()->json([
          'message' => 'Đang có một cuộc gọi khác diễn ra trong cuộc trò chuyện này.',
          'call' => $this->formatCallPayload($activeCall, $user, $receiver),
        ], 409);
      }
    }

    $request->validate([
      'type' => 'sometimes|nullable|in:audio,video',
    ]);
    $type = $request->input('type') === 'video' ? 'video' : 'audio';

    $call = Call::create([
      'conversation_id' => $conversation->id,
      'caller_id' => $user->id,
      'receiver_id' => $receiver?->id,
      'type' => $type,
      'status' => 'ringing',
      'started_at' => now(),
    ]);

    $callPayload = $this->formatCallPayload($call, $user, $receiver);

    // Initialize empty signals cache for this call
    Cache::put("call_signals:{$call->id}", [], now()->addMinutes(15));
    Cache::forget("call_offer:{$call->id}");
    Cache::forget("call_answer:{$call->id}");
    Cache::forget("call_audio:{$call->id}");

    // Broadcast CallInitiated immediately to conversation and recipient's user channel
    try {
      broadcast(new CallInitiated($conversation->id, $callPayload, $receiver?->id));
    } catch (\Throwable $e) {
      Log::warning('Failed broadcasting CallInitiated: ' . $e->getMessage());
    }

    // Dispatch high-priority push notifications to offline / background participants
    try {
      if ($conversation->type === 'group') {
        foreach ($conversation->participants as $participant) {
          if ((int) $participant->id !== (int) $user->id) {
            PushNotificationService::sendExpoCallPushNotification($participant->id, $callPayload, $conversation);
          }
        }
      } elseif ($receiver) {
        PushNotificationService::sendExpoCallPushNotification($receiver->id, $callPayload, $conversation);
      }
    } catch (\Throwable $e) {
      \Illuminate\Support\Facades\Log::warning('Failed sending call push notification: ' . $e->getMessage());
    }

    return response()->json([
      'call' => $callPayload,
      'ice_servers' => $this->getIceServersList(),
    ], 201);
  }

  /**
   * Answer an incoming call.
   */
  public function answer(Request $request, $id)
  {
    $user = Auth::user();

    $call = Call::with(['conversation.participants.profile', 'caller.profile'])
      ->find($id);

    if (!$call) {
      return response()->json(['message' => 'Không tìm thấy cuộc gọi.'], 404);
    }

    if (!$call->conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Bạn không thuộc cuộc trò chuyện này.'], 403);
    }

    if ($call->status !== 'ringing') {
      return response()->json([
        'message' => 'Cuộc gọi không còn ở trạng thái chờ kết nối.',
        'status' => $call->status,
      ], 400);
    }

    if ((int) $call->caller_id === (int) $user->id) {
      return response()->json(['message' => 'Người gọi không thể tự trả lời cuộc gọi của mình.'], 400);
    }

    $call->status = 'accepted';
    $call->accepted_at = now();
    $call->save();

    $callPayload = $this->formatCallPayload($call, $call->caller, $user);

    $participantIds = array_values(array_unique(array_filter(array_merge(
      $call->conversation->participants->pluck('id')->all(),
      [$call->caller_id, $call->receiver_id]
    ))));

    try {
      broadcast(new CallAnswered($call->conversation_id, $callPayload, $participantIds));
    } catch (\Throwable $e) {
      Log::warning('Failed broadcasting CallAnswered: ' . $e->getMessage());
    }

    return response()->json([
      'call' => $callPayload,
      'signals' => $this->getMergedCallSignals($call->id, (int) $request->query('since_seq', 0)),
      'audio_chunks' => Cache::get("call_audio:{$call->id}", []),
      'ice_servers' => $this->getIceServersList(),
    ]);
  }

  /**
   * Reject or decline an incoming call.
   */
  public function reject(Request $request, $id)
  {
    $user = Auth::user();

    $call = Call::with(['conversation.participants.profile', 'caller.profile'])
      ->find($id);

    if (!$call) {
      return response()->json(['message' => 'Không tìm thấy cuộc gọi.'], 404);
    }

    if (!$call->conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Bạn không thuộc cuộc trò chuyện này.'], 403);
    }

    if ($call->status !== 'ringing') {
      return response()->json([
        'message' => 'Cuộc gọi đã kết thúc hoặc được phản hồi.',
        'status' => $call->status,
      ], 400);
    }

    $reason = $request->input('reason', 'rejected'); // 'rejected' or 'busy'
    $call->status = $reason === 'busy' ? 'busy' : ($reason === 'missed' ? 'missed' : 'rejected');
    $call->end_reason = $reason;
    $call->ended_at = now();
    $call->save();

    $participantIds = array_values(array_unique(array_filter(array_merge(
      $call->conversation->participants->pluck('id')->all(),
      [$call->caller_id, $call->receiver_id]
    ))));

    // Broadcast rejection event
    try {
      broadcast(new CallRejected($call->conversation_id, $call->id, $reason, $participantIds));
    } catch (\Throwable $e) {
      Log::warning('Failed broadcasting CallRejected: ' . $e->getMessage());
    }

    // Record rejected/missed call message in conversation
    $this->recordCallMessage($call, $reason);

    return response()->json([
      'call' => $this->formatCallPayload($call, $call->caller, $user),
    ]);
  }

  /**
   * End an ongoing call or cancel a ringing call.
   */
  public function end(Request $request, $id)
  {
    $user = Auth::user();

    $call = Call::with(['conversation.participants.profile', 'caller.profile', 'receiver.profile'])
      ->find($id);

    if (!$call) {
      return response()->json(['message' => 'Không tìm thấy cuộc gọi.'], 404);
    }

    if (!$call->conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Bạn không thuộc cuộc trò chuyện này.'], 403);
    }

    if (in_array($call->status, ['ended', 'cancelled', 'rejected', 'busy', 'missed'], true)) {
      return response()->json([
        'call' => $this->formatCallPayload($call, $call->caller, $call->receiver),
      ]);
    }

    $endedAt = now();
    $duration = 0;
    $reason = 'completed';

    if ($call->status === 'ringing') {
      // Caller hung up before answer or timeout
      $isCaller = (int) $user->id === (int) $call->caller_id;
      $call->status = $isCaller ? 'cancelled' : 'missed';
      $reason = $isCaller ? 'cancelled' : 'missed';
    } elseif ($call->status === 'accepted') {
      $call->status = 'ended';
      $reason = 'completed';
      if ($call->accepted_at) {
        $duration = max(0, $endedAt->diffInSeconds($call->accepted_at));
      }
    }

    $call->ended_at = $endedAt;
    $call->duration = $duration;
    $call->end_reason = $reason;
    $call->save();

    $callPayload = $this->formatCallPayload($call, $call->caller, $call->receiver);

    $participantIds = array_values(array_unique(array_filter(array_merge(
      $call->conversation->participants->pluck('id')->all(),
      [$call->caller_id, $call->receiver_id]
    ))));

    try {
      broadcast(new CallEnded($call->conversation_id, $callPayload, $participantIds));
    } catch (\Throwable $e) {
      Log::warning('Failed broadcasting CallEnded: ' . $e->getMessage());
    }

    // The caller gave up before anyone answered: stop the ringing call screen
    // on the callees' phones (Android full-screen call notification) and leave
    // a missed-call notification there.
    if ($reason === 'cancelled') {
      try {
        foreach ($participantIds as $participantId) {
          if ((int) $participantId !== (int) $call->caller_id) {
            PushNotificationService::sendCallCancelledPush((int) $participantId, $callPayload, $call->conversation);
          }
        }
      } catch (\Throwable $e) {
        Log::warning('Failed sending call cancelled push: ' . $e->getMessage());
      }
    }

    // Create call summary message in conversation
    $this->recordCallMessage($call, $reason);

    return response()->json([
      'call' => $callPayload,
    ]);
  }

  /**
   * Relay WebRTC signaling (Offer, Answer, ICE Candidate, Audio Chunk) to peer(s).
   */
  public function signal(Request $request, $id)
  {
    $user = Auth::user();

    $request->validate([
      'type' => 'required|in:offer,answer,candidate,ringing,audio_chunk,video_state,call_type',
      'payload' => 'nullable',
    ]);

    // Signals can be large (video SDP), but never unbounded: they are cached and broadcast.
    if (strlen(json_encode($request->input('payload')) ?: '') > 65536) {
      return response()->json(['message' => 'Dữ liệu tín hiệu quá lớn.'], 422);
    }
    if (
      $request->input('type') === 'video_state'
      && filter_var(data_get($request->input('payload'), 'enabled'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null
    ) {
      return response()->json(['message' => 'Trạng thái camera không hợp lệ.'], 422);
    }
    // Mid-call voice -> video upgrade. Only "video" is meaningful (a call never goes back).
    if ($request->input('type') === 'call_type' && data_get($request->input('payload'), 'type') !== 'video') {
      return response()->json(['message' => 'Loại cuộc gọi không hợp lệ.'], 422);
    }

    $call = Call::with('conversation.participants')->find($id);
    if (!$call) {
      return response()->json(['message' => 'Không tìm thấy cuộc gọi.'], 404);
    }

    // Only people in the call may inject signals (offer/answer/candidate) into it.
    $isCallMember = (int) $call->caller_id === (int) $user->id
      || (int) $call->receiver_id === (int) $user->id
      || ($call->conversation && $call->conversation->hasParticipant($user->id));
    if (!$isCallMember) {
      return response()->json(['message' => 'Bạn không thuộc cuộc gọi này.'], 403);
    }

    if (!in_array($call->status, ['ringing', 'accepted'], true)) {
      return response()->json(['message' => 'Cuộc gọi không còn hoạt động.'], 400);
    }

    $type = $request->input('type');
    $payload = $request->input('payload');

    // Record the upgrade on the call, so polls (call.type) and the call message say "video".
    if ($type === 'call_type' && $call->type !== 'video') {
      $call->type = 'video';
      $call->save();
    }

    $allParticipants = array_unique(array_filter(array_merge(
      $call->conversation ? $call->conversation->participants->pluck('id')->all() : [],
      [$call->caller_id, $call->receiver_id]
    )));

    $recipientIds = array_values(array_filter(
      $allParticipants,
      fn($pid) => (int) $pid !== (int) $user->id
    ));

    // Fast path for real-time fallback audio chunks (do not pollute SDP/ICE signal cache)
    if ($type === 'audio_chunk') {
      $audioKey = "call_audio:{$call->id}";
      $aseq = (int) Cache::increment("call_audio_seq:{$call->id}");
      if ($aseq <= 1) {
        Cache::put("call_audio_seq:{$call->id}", 1, now()->addMinutes(15));
        $aseq = 1;
      }
      // The sequence number also travels inside the payload, so a client that gets
      // the same chunk from two socket channels and the HTTP poll plays it once.
      if (is_array($payload)) {
        $payload['aseq'] = $aseq;
      }
      $chunkEntry = [
        'aseq' => $aseq,
        'call_id' => (int) $call->id,
        'conversation_id' => (int) $call->conversation_id,
        'sender_id' => (int) $user->id,
        'type' => 'audio_chunk',
        'payload' => $payload,
      ];
      $chunks = Cache::get($audioKey, []);
      if (!is_array($chunks)) {
        $chunks = [];
      }
      $chunks[] = $chunkEntry;
      if (count($chunks) > 12) {
        $chunks = array_slice($chunks, -12);
      }
      Cache::put($audioKey, $chunks, now()->addMinutes(5));

      try {
        broadcast(new CallSignaled(
          $call->conversation_id,
          $call->id,
          $user->id,
          'audio_chunk',
          $payload,
          $recipientIds
        ))->toOthers();
      } catch (\Throwable $e) {
        // HTTP polling fallback on call_audio:{id} will still deliver the chunk
      }

      return response()->json([
        'success' => true,
        'aseq' => $aseq,
      ]);
    }

    // Persist signal in cache with atomic lock so concurrent trickle ICE requests
    // never race and overwrite SDP offer/answer signals.
    $cacheKey = "call_signals:{$call->id}";
    $seq = 1;

    $appendSignal = function () use ($cacheKey, $call, $user, $type, $payload, &$seq) {
      $signals = Cache::get($cacheKey, []);
      if (!is_array($signals)) {
        $signals = [];
      }
      $lastSeq = !empty($signals) ? (int) ($signals[count($signals) - 1]['seq'] ?? count($signals)) : 0;
      $seq = $lastSeq + 1;
      $entry = [
        'seq' => $seq,
        'call_id' => (int) $call->id,
        'conversation_id' => (int) $call->conversation_id,
        'sender_id' => (int) $user->id,
        'type' => $type,
        'payload' => $payload,
      ];
      $signals[] = $entry;
      if (count($signals) > 200) {
        $signals = array_slice($signals, -200);
      }
      Cache::put($cacheKey, $signals, now()->addMinutes(15));

      // Pin offer and answer in dedicated keys so they can never be lost or evicted
      if ($type === 'offer') {
        Cache::put("call_offer:{$call->id}", $entry, now()->addMinutes(15));
      } elseif ($type === 'answer') {
        Cache::put("call_answer:{$call->id}", $entry, now()->addMinutes(15));
      } elseif ($type === 'video_state') {
        // Latest camera state per sender survives the 200-signal cap.
        Cache::put("call_video_state:{$call->id}:{$user->id}", $entry, now()->addMinutes(15));
      }
    };

    $appended = false;
    try {
      Cache::lock("lock:call_signals:{$call->id}", 5)->block(3, function () use ($appendSignal, &$appended) {
        $appendSignal();
        $appended = true;
      });
    } catch (\Throwable $e) {
      // Lock busy or store without locks: append unlocked, but never twice.
      if (!$appended) {
        $appendSignal();
      }
    }

    $encodedPayload = json_encode($payload) ?: '';

    // Reverb's default max_request_size is 10,000 bytes. Double-JSON encoding in Pusher protocol
    // inflates a 5KB SDP to ~8.5KB. If encoded payload is > 3800 bytes, broadcast in 2800-byte chunks
    // AND broadcast a sync_needed wakeup so both WebSocket chunking and HTTP cache polling succeed immediately.
    if (($type === 'offer' || $type === 'answer') && strlen($encodedPayload) > 3800) {
      $chunks = str_split($encodedPayload, 2800);
      $totalChunks = count($chunks);
      $chunkGroupId = $call->id . '_' . $type . '_' . $seq;

      foreach ($chunks as $idx => $chunkStr) {
        try {
          broadcast(new CallSignaled(
            $call->conversation_id,
            $call->id,
            $user->id,
            'sdp_chunk',
            [
              'chunk_group_id' => $chunkGroupId,
              'chunk_index' => $idx,
              'total_chunks' => $totalChunks,
              'original_type' => $type,
              'chunk' => $chunkStr,
              'seq' => $seq,
            ],
            $recipientIds
          ))->toOthers();
        } catch (\Throwable $e) {
          Log::warning('Failed broadcasting SDP chunk: ' . $e->getMessage());
        }
      }

      try {
        broadcast(new CallSignaled(
          $call->conversation_id,
          $call->id,
          $user->id,
          'sync_needed',
          ['seq' => $seq],
          $recipientIds
        ))->toOthers();
      } catch (\Throwable $e) {}
    } else {
      try {
        broadcast(new CallSignaled(
          $call->conversation_id,
          $call->id,
          $user->id,
          $type,
          $payload,
          $recipientIds,
          $seq
        ))->toOthers();
      } catch (\Throwable $e) {
        Log::warning('Failed broadcasting CallSignaled (' . $type . '): ' . $e->getMessage());
        try {
          broadcast(new CallSignaled(
            $call->conversation_id,
            $call->id,
            $user->id,
            'sync_needed',
            ['seq' => $seq],
            $recipientIds
          ))->toOthers();
        } catch (\Throwable $inner) {}
      }
    }

    return response()->json([
      'success' => true,
      'seq' => $seq,
    ]);
  }

  /**
   * Helper to insert a call message into the conversation timeline.
   */
  protected function recordCallMessage(Call $call, string $reason)
  {
    $isVideo = $call->type === 'video';
    $content = '';

    switch ($reason) {
      case 'completed':
        $durationStr = $this->formatDuration((int) $call->duration);
        $content = $isVideo
          ? "Cuộc gọi video đã kết thúc ({$durationStr})"
          : "Cuộc gọi thoại đã kết thúc ({$durationStr})";
        break;
      case 'rejected':
      case 'declined':
        $content = $isVideo
          ? "Cuộc gọi video bị từ chối"
          : "Cuộc gọi thoại bị từ chối";
        break;
      case 'busy':
        $content = $isVideo
          ? "Máy bận (Cuộc gọi video)"
          : "Máy bận (Cuộc gọi thoại)";
        break;
      case 'cancelled':
        $content = $isVideo
          ? "Cuộc gọi video bị hủy"
          : "Cuộc gọi thoại bị hủy";
        break;
      case 'missed':
      default:
        $content = $isVideo
          ? "Cuộc gọi video nhỡ"
          : "Cuộc gọi thoại nhỡ";
        break;
    }

    $metadata = [
      'call_id' => $call->id,
      'call_type' => $call->type,
      'status' => $call->status,
      'duration' => $call->duration ?? 0,
      'end_reason' => $reason,
      'started_at' => $call->started_at?->toIso8601String(),
      'ended_at' => $call->ended_at?->toIso8601String(),
    ];

    $message = Message::create([
      'conversation_id' => $call->conversation_id,
      'user_id' => $call->caller_id,
      'content' => $content,
      'type' => 'call',
      'metadata' => $metadata,
    ]);

    $call->conversation->touch();

    $caller = $call->caller;
    $messageData = [
      'id' => $message->id,
      'content' => $message->content,
      'type' => 'call',
      'file_url' => null,
      'is_edited' => false,
      'is_forwarded' => false,
      'is_myself' => false,
      'sender' => [
        'id' => $caller?->id,
        'username' => $caller?->username ?? 'system',
        'profile_name' => $caller?->profile?->profile_name ?? $caller?->username ?? 'Người dùng',
        'avatar_url' => $caller?->avatarUrl(),
        'is_ai' => false,
        'profile_theme' => $caller ? ProfileThemeService::forAuthor($caller) : null,
      ],
      'created_at' => $message->created_at?->toIso8601String(),
      'created_at_human' => $message->created_at?->diffForHumans(),
      'read_at' => null,
      'metadata' => $metadata,
      'reply_to' => null,
      'reactions' => ['summary' => [], 'total' => 0, 'my_reactions' => []],
    ];

    broadcast(new MessageSent($call->conversation_id, $messageData));
  }

  /**
   * Helper to format duration in MM:SS or HH:MM:SS.
   */
  protected function formatDuration(int $seconds): string
  {
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    $secs = $seconds % 60;

    if ($hours > 0) {
      return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }
    return sprintf('%02d:%02d', $minutes, $secs);
  }

  /**
   * Helper to build clean, consistent call payload.
   */
  protected function formatCallPayload(Call $call, ?AuthAccount $caller = null, ?AuthAccount $receiver = null): array
  {
    $caller = $caller ?: $call->caller;
    $receiver = $receiver ?: $call->receiver;

    return [
      'id' => $call->id,
      'conversation_id' => (int) $call->conversation_id,
      'type' => $call->type,
      'status' => $call->status,
      'started_at' => $call->started_at?->toIso8601String(),
      'accepted_at' => $call->accepted_at?->toIso8601String(),
      'ended_at' => $call->ended_at?->toIso8601String(),
      'duration' => $call->duration,
      'end_reason' => $call->end_reason,
      'caller' => $caller ? [
        'id' => $caller->id,
        'username' => $caller->username,
        'profile_name' => $caller->profile?->profile_name ?? $caller->username,
        'avatar_url' => $caller->avatarUrl(),
        'profile_theme' => ProfileThemeService::forAuthor($caller),
      ] : null,
      'receiver' => $receiver ? [
        'id' => $receiver->id,
        'username' => $receiver->username,
        'profile_name' => $receiver->profile?->profile_name ?? $receiver->username,
        'avatar_url' => $receiver->avatarUrl(),
        'profile_theme' => ProfileThemeService::forAuthor($receiver),
      ] : null,
    ];
  }

  /**
   * Returns merged call signals ensuring pinned offer/answer are always present.
   */
  protected function getMergedCallSignals(int $callId, int $sinceSeq = 0): array
  {
    $signals = Cache::get("call_signals:{$callId}", []);
    if (!is_array($signals)) {
      $signals = [];
    }

    $hasOffer = false;
    $hasAnswer = false;
    foreach ($signals as $sig) {
      if (($sig['type'] ?? '') === 'offer') {
        $hasOffer = true;
      } elseif (($sig['type'] ?? '') === 'answer') {
        $hasAnswer = true;
      }
    }

    if (!$hasOffer) {
      $pinnedOffer = Cache::get("call_offer:{$callId}");
      if (is_array($pinnedOffer)) {
        array_unshift($signals, $pinnedOffer);
      }
    }

    if (!$hasAnswer) {
      $pinnedAnswer = Cache::get("call_answer:{$callId}");
      if (is_array($pinnedAnswer)) {
        $signals[] = $pinnedAnswer;
      }
    }

    // Latest camera state of each side, even if the capped list dropped it.
    $callRow = Call::select('id', 'caller_id', 'receiver_id')->find($callId);
    foreach (array_filter([$callRow?->caller_id, $callRow?->receiver_id]) as $uid) {
      $pinned = Cache::get("call_video_state:{$callId}:{$uid}");
      if (!is_array($pinned)) {
        continue;
      }
      $present = false;
      foreach ($signals as $sig) {
        if (($sig['seq'] ?? null) === ($pinned['seq'] ?? -1) && ($sig['type'] ?? '') === 'video_state') {
          $present = true;
          break;
        }
      }
      if (!$present) {
        $signals[] = $pinned;
      }
    }

    if ($sinceSeq > 0) {
      $signals = array_values(array_filter(
        $signals,
        fn($sig) => (int) ($sig['seq'] ?? 0) > $sinceSeq
      ));
    }

    return $signals;
  }

  /**
   * Returns list of configured STUN/TURN servers.
   */
  public function getIceServersList(): array
  {
    $servers = [
      ['urls' => 'stun:stun.cloudflare.com:3478'],
      ['urls' => 'stun:stun.l.google.com:19302'],
      ['urls' => 'stun:stun1.l.google.com:19302'],
      ['urls' => 'stun:stun2.l.google.com:19302'],
      ['urls' => 'stun:stun3.l.google.com:19302'],
      ['urls' => 'stun:stun4.l.google.com:19302'],
    ];

    $customStun = config('services.webrtc.stun_servers');
    if ($customStun) {
      $urls = array_filter(array_map('trim', explode(',', $customStun)));
      if (!empty($urls)) {
        $servers[] = ['urls' => array_values($urls)];
      }
    }

    $turnUrl = config('services.webrtc.turn_server');
    if ($turnUrl) {
      // Several addresses separated by commas (e.g. the UDP, TCP and TLS forms of one server)
      $turnUrls = array_values(array_filter(array_map('trim', explode(',', $turnUrl))));
      $turnConfig = ['urls' => count($turnUrls) === 1 ? $turnUrls[0] : $turnUrls];

      $turnSecret = config('services.webrtc.turn_secret');
      if ($turnSecret) {
        // coturn "use-auth-secret": the username is "<expiry timestamp>:<user id>" and the
        // password is its HMAC-SHA1 under the shared secret, so a login leaked from a
        // client stops working when it expires.
        $ttl = max(600, (int) config('services.webrtc.turn_ttl', 86400));
        $username = (time() + $ttl) . ':' . (Auth::id() ?? 'guest');
        $turnConfig['username'] = $username;
        $turnConfig['credential'] = base64_encode(hash_hmac('sha1', $username, $turnSecret, true));
      } else {
        $turnUser = config('services.webrtc.turn_username');
        $turnPass = config('services.webrtc.turn_password');
        if ($turnUser) $turnConfig['username'] = $turnUser;
        if ($turnPass) $turnConfig['credential'] = $turnPass;
      }
      $servers[] = $turnConfig;
    }

    foreach ($this->cloudflareTurnServers() as $server) {
      $servers[] = $server;
    }

    return $servers;
  }

  /**
   * TURN servers from Cloudflare Realtime, with a login valid for a day.
   * Cached for an hour: this list is built on every call poll. A failed request
   * is remembered for a minute so a Cloudflare outage cannot slow the polls down.
   */
  protected function cloudflareTurnServers(): array
  {
    $keyId = config('services.webrtc.cloudflare_turn_key_id');
    $token = config('services.webrtc.cloudflare_turn_api_token');
    if (!$keyId || !$token) {
      return [];
    }

    $cacheKey = 'webrtc:cloudflare_turn:' . md5($keyId);
    $cached = Cache::get($cacheKey);
    if (is_array($cached)) {
      return $cached;
    }

    $servers = [];
    try {
      $response = Http::withToken($token)
        ->timeout(4)
        ->post("https://rtc.live.cloudflare.com/v1/turn/keys/{$keyId}/credentials/generate-ice-servers", [
          'ttl' => 86400,
        ]);

      if ($response->successful()) {
        foreach ((array) $response->json('iceServers', []) as $server) {
          // Browsers block port 53, and trying it only delays the connection.
          $urls = array_values(array_filter(
            (array) ($server['urls'] ?? []),
            fn($url) => is_string($url) && !preg_match('/:53(\?|$)/', $url)
          ));
          // Only the entries with a login are TURN; STUN is already in the list.
          if (empty($urls) || empty($server['username']) || empty($server['credential'])) {
            continue;
          }
          $servers[] = [
            'urls' => $urls,
            'username' => $server['username'],
            'credential' => $server['credential'],
          ];
        }
      } else {
        Log::warning('Cloudflare TURN credentials request failed: HTTP ' . $response->status());
      }
    } catch (\Throwable $e) {
      Log::warning('Cloudflare TURN credentials request failed: ' . $e->getMessage());
    }

    Cache::put($cacheKey, $servers, empty($servers) ? now()->addMinute() : now()->addHour());

    return $servers;
  }
}
