<?php

namespace App\Services;

use App\Models\AuthAccount;
use App\Models\Confession;
use App\Models\Conversation;
use App\Models\DailyCheckin;
use App\Models\Follower;
use App\Models\ForumSubforum;
use App\Models\GameSession;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\OnlineRecord;
use App\Models\PointsTransaction;
use App\Models\Story;
use App\Models\Topic;
use App\Models\TopicComment;
use App\Models\TopicView;
use App\Models\TopicVote;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared aggregator for CBH Wrapped annual statistics (used by both the
 * /v1.0/wrapped API endpoint and the wrapped:send-email campaign).
 */
class WrappedStatsService
{
  public const TIMEZONE = 'Asia/Ho_Chi_Minh';

  /**
   * CBH Wrapped is automatically active throughout December in Vietnam time.
   */
  public static function isWrappedSeason(?Carbon $now = null): bool
  {
    $vnNow = ($now ? $now->copy() : now())->timezone(self::TIMEZONE);

    return (int) $vnNow->month === 12;
  }

  /**
   * Returns the active Wrapped year (current year in Vietnam time).
   */
  public static function activeWrappedYear(?Carbon $now = null): int
  {
    $vnNow = ($now ? $now->copy() : now())->timezone(self::TIMEZONE);

    return (int) $vnNow->year;
  }

  /**
   * Build the full Wrapped payload for the given user (or guest) and year.
   */
  public function buildPayload(?AuthAccount $user, ?int $year = null, bool $skipCache = false): array
  {
    $year = $year ?? self::activeWrappedYear();
    $community = $this->communityStats($year, $skipCache);
    $personal = $user ? $this->personalStats($user, $year, $skipCache) : null;

    return [
      'year' => $year,
      'season' => [
        'active' => self::isWrappedSeason(),
        'year' => self::activeWrappedYear(),
        'month' => 12,
      ],
      'generated_at' => now()->toIso8601String(),
      'authenticated' => (bool) $user,
      'exam_countdown' => $this->examCountdown($year),
      'community' => $community,
      'personal' => $personal,
    ];
  }

  /**
   * Countdown to the upcoming THPTQG exam in June of (year + 1).
   */
  public function examCountdown(int $year): array
  {
    $examDate = Carbon::create($year + 1, 6, 11)->startOfDay();
    $daysRemaining = max(0, (int) now()->startOfDay()->diffInDays($examDate, false));

    return [
      'days_remaining' => $daysRemaining,
      'target_date' => $examDate->toDateString(),
      'label' => 'Đến kì thi THPTQG ' . ($year + 1),
    ];
  }

  /**
   * Aggregate community-wide Wrapped statistics for the given year.
   */
  public function communityStats(int $year, bool $skipCache = false): array
  {
    if ($skipCache || app()->environment('testing')) {
      return $this->computeCommunityStats($year);
    }

    return Cache::remember(
      "wrapped:community:{$year}",
      900,
      fn() => $this->computeCommunityStats($year)
    );
  }

  /**
   * Aggregate personal Wrapped statistics for the given account.
   */
  public function personalStats(AuthAccount $user, int $year, bool $skipCache = false): array
  {
    if ($skipCache || app()->environment('testing')) {
      return $this->computePersonalStats($user, $year);
    }

    return Cache::remember(
      "wrapped:user:{$user->id}:{$year}",
      300,
      fn() => $this->computePersonalStats($user, $year)
    );
  }

  private function computeCommunityStats(int $year): array
  {
    [$start, $end] = $this->yearRange($year);

    $totalMessages = Message::whereBetween('created_at', [$start, $end])->count();

    $publicTopicsQuery = Topic::where('hidden', 0)
      ->where('privacy', 'public')
      ->whereBetween('created_at', [$start, $end]);

    if ($this->hasColumn('cyo_topics', 'moderation_status')) {
      $publicTopicsQuery->whereNotIn('moderation_status', ['pending', 'rejected']);
    }

    $totalPosts = (clone $publicTopicsQuery)->count();

    $commentsQuery = TopicComment::whereBetween('created_at', [$start, $end]);
    if ($this->hasColumn('cyo_topic_comments', 'moderation_status')) {
      $commentsQuery->where('moderation_status', 'approved');
    }
    $totalComments = $commentsQuery->count();

    $totalVotes = TopicVote::whereBetween('created_at', [$start, $end])->count();
    $totalViews = TopicView::whereBetween('created_at', [$start, $end])->count();
    $totalReactions = Schema::hasTable('cyo_message_reactions')
      ? MessageReaction::whereBetween('created_at', [$start, $end])->count()
      : 0;

    $totalStories = Schema::hasTable('cyo_stories')
      ? Story::whereBetween('created_at', [$start, $end])->count()
      : 0;

    $totalConfessions = Schema::hasTable('cyo_confessions')
      ? Confession::whereBetween('created_at', [$start, $end])->count()
      : 0;

    $totalCheckins = Schema::hasTable('cyo_daily_checkins')
      ? DailyCheckin::whereBetween('created_at', [$start, $end])->count()
      : 0;

    $newMembers = AuthAccount::where('is_ai', false)
      ->whereBetween('created_at', [$start, $end])
      ->count();

    $totalMembers = AuthAccount::where('is_ai', false)->count();

    $maxOnline = 0;
    $totalVisits = 0;
    if (Schema::hasTable('cyo_online_record')) {
      $record = OnlineRecord::first();
      if ($record) {
        $maxOnline = (int) ($record->max_online ?? 0);
        $totalVisits = (int) ($record->total_visits ?? 0);
      }
    }

    $busiestMonth = $this->findBusiestCommunityMonth($start, $end);
    $topSubforum = $this->findTopSubforum($start, $end);

    $topPost = $this->findCommunitySpotlightPost($start, $end, 'views');
    $topEngagedPost = $this->findCommunitySpotlightPost($start, $end, 'engagement');

    return [
      'total_messages' => $totalMessages,
      'total_posts' => $totalPosts,
      'total_comments' => $totalComments,
      'total_votes' => $totalVotes,
      'total_views' => $totalViews,
      'total_interactions' => $totalComments + $totalVotes + $totalReactions,
      'total_stories' => $totalStories,
      'total_confessions' => $totalConfessions,
      'total_checkins' => $totalCheckins,
      'new_members' => $newMembers,
      'total_members' => $totalMembers,
      'max_online' => $maxOnline,
      'total_visits' => $totalVisits,
      'busiest_month' => $busiestMonth,
      'top_subforum' => $topSubforum,
      'top_post' => $topPost,
      'top_engaged_post' => $topEngagedPost,
    ];
  }

  private function computePersonalStats(AuthAccount $user, int $year): array
  {
    [$start, $end] = $this->yearRange($year);
    $user->loadMissing('profile');

    $messagesSent = Message::where('user_id', $user->id)
      ->whereBetween('created_at', [$start, $end])
      ->count();

    $messageReactionsGiven = Schema::hasTable('cyo_message_reactions')
      ? MessageReaction::where('user_id', $user->id)
        ->whereBetween('created_at', [$start, $end])
        ->count()
      : 0;

    $userTopicsQuery = Topic::where('user_id', $user->id)
      ->where('hidden', 0)
      ->whereBetween('created_at', [$start, $end]);

    if ($this->hasColumn('cyo_topics', 'moderation_status')) {
      $userTopicsQuery->whereNotIn('moderation_status', ['pending', 'rejected']);
    }

    $postsCount = (clone $userTopicsQuery)->count();

    $commentsCount = TopicComment::where('user_id', $user->id)
      ->whereBetween('created_at', [$start, $end])
      ->count();

    $votesGiven = TopicVote::where('user_id', $user->id)
      ->whereBetween('created_at', [$start, $end])
      ->count();

    $upvotesReceived = TopicVote::where('vote_value', 1)
      ->whereBetween('cyo_topic_votes.created_at', [$start, $end])
      ->whereHas('topic', fn($q) => $q->where('user_id', $user->id))
      ->count();

    $commentsReceived = TopicComment::where('user_id', '!=', $user->id)
      ->whereBetween('cyo_topic_comments.created_at', [$start, $end])
      ->whereHas('topic', fn($q) => $q->where('user_id', $user->id))
      ->count();

    $totalPostViews = TopicView::whereBetween('cyo_topic_views.created_at', [$start, $end])
      ->whereHas('topic', fn($q) => $q->where('user_id', $user->id))
      ->count();

    $storiesCount = Schema::hasTable('cyo_stories')
      ? Story::where('user_id', $user->id)
        ->whereBetween('created_at', [$start, $end])
        ->count()
      : 0;

    $newFollowers = Follower::where('followed_id', $user->id)
      ->whereBetween('created_at', [$start, $end])
      ->count();

    $checkinDays = 0;
    $longestStreak = 0;
    if (Schema::hasTable('cyo_daily_checkins')) {
      $checkinDays = DailyCheckin::where('user_id', $user->id)
        ->whereBetween('checkin_date', [$start->toDateString(), $end->toDateString()])
        ->count();
      $longestStreak = (int) (DailyCheckin::where('user_id', $user->id)
        ->whereBetween('checkin_date', [$start->toDateString(), $end->toDateString()])
        ->max('streak_day') ?? 0);
    }

    $pointsEarned = 0;
    if (Schema::hasTable('cyo_points_transactions')) {
      $pointsEarned = (int) PointsTransaction::where('user_id', $user->id)
        ->where('status', 'completed')
        ->where('amount', '>', 0)
        ->whereBetween('created_at', [$start, $end])
        ->sum('amount');
    }

    $gameMinutes = 0;
    if (Schema::hasTable('cyo_game_sessions')) {
      $gameSeconds = (int) GameSession::where('user_id', $user->id)
        ->whereBetween('started_at', [$start, $end])
        ->sum('duration_seconds');
      $gameMinutes = (int) round($gameSeconds / 60);
    }

    $topPost = $this->findPersonalTopPost($user, $start, $end);
    $topChatPartner = $this->findTopChatPartner($user, $start, $end);
    [$mostActiveMonth, $mostActiveHour] = $this->findPersonalPeakActivity($user->id, $start, $end);

    $totalInteractions = $commentsCount + $votesGiven + $upvotesReceived + $commentsReceived + $messageReactionsGiven;
    $hasActivity = ($messagesSent + $postsCount + $commentsCount + $votesGiven + $storiesCount + $checkinDays + $gameMinutes) > 0;

    $totalUsers = max(1, AuthAccount::where('is_ai', false)->count());
    $higherPointUsers = AuthAccount::where('is_ai', false)
      ->where('points', '>', $user->getPoints())
      ->count();
    $topPercent = max(1, min(99, (int) ceil((($higherPointUsers + 1) / $totalUsers) * 100)));

    $tier = $user->getMemberTier();
    $joinedAt = $user->created_at;
    $daysAsMember = $joinedAt ? max(1, (int) $joinedAt->diffInDays(now()) + 1) : 1;

    $persona = $this->derivePersona([
      'year' => $year,
      'has_activity' => $hasActivity,
      'most_active_hour' => $mostActiveHour,
      'posts_count' => $postsCount,
      'total_post_views' => $totalPostViews,
      'messages_sent' => $messagesSent,
      'comments_count' => $commentsCount,
      'votes_given' => $votesGiven,
      'checkin_days' => $checkinDays,
    ]);

    return [
      'has_activity' => $hasActivity,
      'user' => [
        'id' => $user->id,
        'username' => $user->username,
        'profile_name' => $user->profile?->profile_name ?: $user->username,
        'avatar_url' => $user->avatarUrl(),
        'verified' => (bool) ($user->profile?->verified ?? false),
        'class_name' => $user->profile?->class_name,
        'points' => $user->getPoints(),
        'tier' => $tier ? [
          'id' => $tier['id'],
          'name' => $tier['name'],
        ] : null,
        'joined_at' => $joinedAt?->toIso8601String(),
        'days_as_member' => $daysAsMember,
      ],
      'messages_sent' => $messagesSent,
      'message_reactions_given' => $messageReactionsGiven,
      'posts_count' => $postsCount,
      'comments_count' => $commentsCount,
      'votes_given' => $votesGiven,
      'upvotes_received' => $upvotesReceived,
      'comments_received' => $commentsReceived,
      'total_post_views' => $totalPostViews,
      'total_interactions' => $totalInteractions,
      'stories_count' => $storiesCount,
      'new_followers' => $newFollowers,
      'checkin_days' => $checkinDays,
      'longest_streak' => $longestStreak,
      'points_earned' => $pointsEarned,
      'game_minutes' => $gameMinutes,
      'top_post' => $topPost,
      'top_chat_partner' => $topChatPartner,
      'most_active_month' => $mostActiveMonth,
      'most_active_hour' => $mostActiveHour,
      'top_percent' => $topPercent,
      'persona' => $persona,
    ];
  }

  private function yearRange(int $year): array
  {
    return [
      Carbon::create($year, 1, 1, 0, 0, 0),
      Carbon::create($year, 12, 31, 23, 59, 59),
    ];
  }

  private function hasColumn(string $table, string $column): bool
  {
    try {
      return Schema::hasColumn($table, $column);
    } catch (\Throwable $e) {
      return false;
    }
  }

  private function monthExpr(string $column = 'created_at'): string
  {
    if (DB::connection()->getDriverName() === 'sqlite') {
      return "CAST(strftime('%m', {$column}) AS INTEGER)";
    }

    return "MONTH({$column})";
  }

  private function hourExpr(string $column = 'created_at'): string
  {
    if (DB::connection()->getDriverName() === 'sqlite') {
      return "CAST(strftime('%H', {$column}) AS INTEGER)";
    }

    return "HOUR({$column})";
  }

  private function findBusiestCommunityMonth(Carbon $start, Carbon $end): ?array
  {
    $expr = $this->monthExpr('created_at');
    $counts = [];

    $sources = [
      Topic::where('hidden', 0)->where('privacy', 'public')->whereBetween('created_at', [$start, $end]),
      TopicComment::whereBetween('created_at', [$start, $end]),
      Message::whereBetween('created_at', [$start, $end]),
    ];

    foreach ($sources as $query) {
      $rows = $query
        ->selectRaw("{$expr} as m, COUNT(*) as c")
        ->groupBy('m')
        ->get();

      foreach ($rows as $row) {
        $m = (int) $row->m;
        if ($m >= 1 && $m <= 12) {
          $counts[$m] = ($counts[$m] ?? 0) + (int) $row->c;
        }
      }
    }

    if (empty($counts)) {
      return null;
    }

    arsort($counts);
    $topMonth = array_key_first($counts);

    return [
      'month' => (int) $topMonth,
      'count' => (int) $counts[$topMonth],
    ];
  }

  private function findTopSubforum(Carbon $start, Carbon $end): ?array
  {
    $row = Topic::where('hidden', 0)
      ->where('privacy', 'public')
      ->whereNotNull('subforum_id')
      ->whereBetween('created_at', [$start, $end])
      ->selectRaw('subforum_id, COUNT(*) as posts_count')
      ->groupBy('subforum_id')
      ->orderByDesc('posts_count')
      ->first();

    if (!$row) {
      return null;
    }

    $subforum = ForumSubforum::select('id', 'name')->find($row->subforum_id);
    if (!$subforum) {
      return null;
    }

    return [
      'id' => (int) $subforum->id,
      'name' => $subforum->name,
      'posts_count' => (int) $row->posts_count,
    ];
  }

  private function findCommunitySpotlightPost(Carbon $start, Carbon $end, string $sortBy): ?array
  {
    $query = Topic::select(['id', 'title', 'user_id', 'anonymous', 'cover_image', 'created_at'])
      ->with(['user:id,username', 'user.profile:id,auth_account_id,profile_name,updated_at'])
      ->where('hidden', 0)
      ->where('privacy', 'public')
      ->excludingNewsSubforum()
      ->fromMembers()
      ->whereBetween('created_at', [$start, $end])
      ->withCount([
        'views as views_count',
        'comments as raw_comments_count',
        'votes as upvotes_count' => fn($q) => $q->where('vote_value', 1),
      ]);

    if ($this->hasColumn('cyo_topics', 'moderation_status')) {
      $query->whereNotIn('moderation_status', ['pending', 'rejected']);
    }

    if ($sortBy === 'engagement') {
      $query->orderByDesc('raw_comments_count')->orderByDesc('upvotes_count')->orderByDesc('views_count');
    } else {
      $query->orderByDesc('views_count')->orderByDesc('raw_comments_count');
    }

    $topic = $query->first();
    if (!$topic) {
      return null;
    }

    $isAnon = (bool) $topic->anonymous;
    $authorUsername = $isAnon ? 'anonymous' : ($topic->user?->username ?? 'unknown');
    $slug = $topic->getSlug();

    return [
      'id' => (int) $topic->id,
      'title' => $topic->title,
      'url' => "/{$authorUsername}/posts/{$topic->id}-{$slug}",
      'views_count' => (int) ($topic->views_count ?? 0),
      'upvotes_count' => (int) ($topic->upvotes_count ?? 0),
      'comments_count' => (int) ($topic->raw_comments_count ?? 0),
      'created_at' => $topic->created_at?->toIso8601String(),
      'anonymous' => $isAnon,
      'author' => [
        'username' => $authorUsername,
        'profile_name' => $isAnon
          ? 'Thành viên ẩn danh'
          : ($topic->user?->profile?->profile_name ?: $authorUsername),
        'avatar_url' => $isAnon ? null : $topic->user?->avatarUrl(),
      ],
    ];
  }

  private function findPersonalTopPost(AuthAccount $user, Carbon $start, Carbon $end): ?array
  {
    $query = Topic::select(['id', 'title', 'user_id', 'anonymous', 'cover_image', 'created_at'])
      ->where('user_id', $user->id)
      ->where('hidden', 0)
      ->whereBetween('created_at', [$start, $end])
      ->withCount([
        'views as views_count',
        'comments as raw_comments_count',
        'votes as upvotes_count' => fn($q) => $q->where('vote_value', 1),
      ])
      ->orderByDesc('views_count')
      ->orderByDesc('upvotes_count');

    if ($this->hasColumn('cyo_topics', 'moderation_status')) {
      $query->whereNotIn('moderation_status', ['pending', 'rejected']);
    }

    $topic = $query->first();
    if (!$topic) {
      return null;
    }

    $authorSegment = $topic->anonymous ? 'anonymous' : $user->username;

    return [
      'id' => (int) $topic->id,
      'title' => $topic->title,
      'url' => "/{$authorSegment}/posts/{$topic->id}-" . $topic->getSlug(),
      'views_count' => (int) ($topic->views_count ?? 0),
      'upvotes_count' => (int) ($topic->upvotes_count ?? 0),
      'comments_count' => (int) ($topic->raw_comments_count ?? 0),
      'created_at' => $topic->created_at?->toIso8601String(),
      'cover_url' => $topic->cover_url,
    ];
  }

  private function findTopChatPartner(AuthAccount $user, Carbon $start, Carbon $end): ?array
  {
    $privateConvIds = DB::table('cyo_conversation_participants as p')
      ->join('cyo_conversations as c', 'c.id', '=', 'p.conversation_id')
      ->where('p.user_id', $user->id)
      ->where('c.type', 'private')
      ->where('c.is_public', false)
      ->where('c.is_shop_support', false)
      ->pluck('c.id');

    if ($privateConvIds->isEmpty()) {
      return null;
    }

    $rankedConvs = Message::whereIn('conversation_id', $privateConvIds)
      ->whereBetween('created_at', [$start, $end])
      ->selectRaw('conversation_id, COUNT(*) as messages_count')
      ->groupBy('conversation_id')
      ->orderByDesc('messages_count')
      ->take(5)
      ->get();

    if ($rankedConvs->isEmpty()) {
      return null;
    }

    $fallbackPartner = null;

    foreach ($rankedConvs as $convRow) {
      $conversation = Conversation::with([
        'participants' => fn($q) => $q->where('cyo_auth_accounts.id', '!=', $user->id)->with('profile'),
      ])->find($convRow->conversation_id);

      $other = $conversation?->participants?->first();
      if (!$other) {
        continue;
      }

      $payload = [
        'username' => $other->username,
        'profile_name' => $other->profile?->profile_name ?: $other->username,
        'avatar_url' => $other->avatarUrl(),
        'messages_count' => (int) $convRow->messages_count,
      ];

      if (!$other->is_ai) {
        return $payload;
      }

      $fallbackPartner ??= $payload;
    }

    return $fallbackPartner;
  }

  private function findPersonalPeakActivity(int $userId, Carbon $start, Carbon $end): array
  {
    $mExpr = $this->monthExpr('created_at');
    $hExpr = $this->hourExpr('created_at');

    $monthCounts = [];
    $hourCounts = [];

    $queries = [
      Message::where('user_id', $userId)->whereBetween('created_at', [$start, $end]),
      Topic::where('user_id', $userId)->where('hidden', 0)->whereBetween('created_at', [$start, $end]),
      TopicComment::where('user_id', $userId)->whereBetween('created_at', [$start, $end]),
      TopicVote::where('user_id', $userId)->whereBetween('created_at', [$start, $end]),
    ];

    foreach ($queries as $q) {
      $mRows = (clone $q)->selectRaw("{$mExpr} as m, COUNT(*) as c")->groupBy('m')->get();
      foreach ($mRows as $row) {
        $m = (int) $row->m;
        if ($m >= 1 && $m <= 12) {
          $monthCounts[$m] = ($monthCounts[$m] ?? 0) + (int) $row->c;
        }
      }

      $hRows = (clone $q)->selectRaw("{$hExpr} as h, COUNT(*) as c")->groupBy('h')->get();
      foreach ($hRows as $row) {
        $h = (int) $row->h;
        if ($h >= 0 && $h <= 23) {
          $hourCounts[$h] = ($hourCounts[$h] ?? 0) + (int) $row->c;
        }
      }
    }

    $mostActiveMonth = null;
    if (!empty($monthCounts)) {
      arsort($monthCounts);
      $topM = array_key_first($monthCounts);
      $mostActiveMonth = [
        'month' => (int) $topM,
        'count' => (int) $monthCounts[$topM],
      ];
    }

    $mostActiveHour = null;
    if (!empty($hourCounts)) {
      arsort($hourCounts);
      $mostActiveHour = (int) array_key_first($hourCounts);
    }

    return [$mostActiveMonth, $mostActiveHour];
  }

  private function derivePersona(array $stats): array
  {
    $year = (int) ($stats['year'] ?? self::activeWrappedYear());
    if (!$stats['has_activity']) {
      return [
        'title' => 'Ẩn sĩ Chuyên Biên Hòa',
        'subtitle' => 'Năm nay bạn lặng lẽ quan sát từ xa — năm tới lên sóng cùng tụi mình nhé!',
        'tag' => 'MYSTERY GUEST',
      ];
    }

    $hour = $stats['most_active_hour'];
    if ($hour !== null && ($hour >= 22 || $hour <= 4)) {
      $hourStr = str_pad((string) $hour, 2, '0', STR_PAD_LEFT) . ':00';
      return [
        'title' => 'Cú đêm Chuyên Biên Hòa',
        'subtitle' => "Hoạt động mạnh nhất lúc {$hourStr} — cả trường đi ngủ, bạn mới bắt đầu lên sóng.",
        'tag' => 'NIGHT OWL',
      ];
    }

    if ($stats['posts_count'] >= 5 || $stats['total_post_views'] >= 500) {
      return [
        'title' => 'Cây bút vàng CBH',
        'subtitle' => 'Những bài viết của bạn thu hút hàng loạt ánh nhìn trên diễn đàn suốt năm qua.',
        'tag' => 'CREATOR',
      ];
    }

    if ($stats['messages_sent'] >= 100) {
      return [
        'title' => "Thánh tán gẫu {$year}",
        'subtitle' => 'Hộp thoại chat luôn sáng đèn cùng những câu chuyện không hồi kết của bạn.',
        'tag' => 'CHATTERBOX',
      ];
    }

    if (($stats['comments_count'] + $stats['votes_given']) >= 50) {
      return [
        'title' => 'Chiến thần tương tác',
        'subtitle' => 'Không bài viết hay nào lọt khỏi tầm mắt và lượt thả tim, bình luận của bạn.',
        'tag' => 'SUPPORTER',
      ];
    }

    if ($stats['checkin_days'] >= 14) {
      return [
        'title' => 'Gương mặt thân quen',
        'subtitle' => 'Điểm danh đều đặn như đi học buổi sáng — diễn đàn thiếu bạn là buồn ngay.',
        'tag' => 'LOYAL MEMBER',
      ];
    }

    return [
      'title' => 'Khách ghé thăm thanh xuân',
      'subtitle' => "Mỗi lần ghé qua đều để lại một dấu ấn nhỏ trong năm {$year} rực rỡ của CBH.",
      'tag' => 'EXPLORER',
    ];
  }
}
