<?php

namespace App\Http\Controllers;

use App\Models\AuthAccount;
use App\Models\Game;
use App\Models\GameSession;
use App\Services\PointsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class GameController extends Controller
{
  private function formatGame(Game $game): array
  {
    return [
      'id' => $game->id,
      'name' => $game->name,
      'slug' => $game->slug,
      'description' => $game->description,
      'category' => $game->category,
      'image_url' => $game->image_url,
      'platform' => $game->platform,
      // Drives the "MỚI" badge - true only while the game is still within
      // its first week, regardless of how it was sorted/selected.
      'is_new' => $game->created_at?->greaterThanOrEqualTo(now()->subDays(7)) ?? false,
    ];
  }

  /**
   * "Most played" score = total minutes played across all sessions this
   * period * distinct player count for that period - a game a few people
   * play for hours and a game hundreds of people briefly try can both
   * surface, rather than pure playtime or pure headcount alone.
   */
  private function mostPlayedQuery($sinceDays = 7)
  {
    return GameSession::query()
      ->where('created_at', '>=', now()->subDays($sinceDays))
      ->select('game_id')
      ->selectRaw('SUM(duration_seconds) as total_seconds')
      ->selectRaw('COUNT(DISTINCT user_id) as player_count')
      ->selectRaw('SUM(duration_seconds) * COUNT(DISTINCT user_id) as score')
      ->groupBy('game_id')
      ->orderByDesc('score');
  }

  /**
   * List games: categories, most-played, newest, and (optionally) filtered
   * by category/search query.
   */
  public function index(Request $request)
  {
    $query = Game::where('is_active', true);

    if ($request->filled('category') && $request->category !== 'all') {
      $query->where('category', $request->category);
    }

    if ($request->filled('q')) {
      $search = $request->q;
      $query->where('name', 'like', "%{$search}%");
    }

    $games = $query->orderBy('sort_order')->orderByDesc('id')->get();

    $mostPlayedStats = $this->mostPlayedQuery()->limit(10)->get()->keyBy('game_id');
    $mostPlayed = Game::where('is_active', true)
      ->whereIn('id', $mostPlayedStats->keys())
      ->get()
      ->map(function ($game) use ($mostPlayedStats) {
        $stats = $mostPlayedStats[$game->id];
        return [
          ...$this->formatGame($game),
          'play_count' => (int) $stats->player_count,
          'total_minutes' => (int) floor($stats->total_seconds / 60),
        ];
      })
      ->sortByDesc(fn($g) => $g['play_count'] * $g['total_minutes'])
      ->values();

    // Top 10 most-recently-added games, regardless of age - the "MỚI" badge
    // on each one is what's actually time-limited (see formatGame()).
    $newest = Game::where('is_active', true)
      ->orderByDesc('created_at')
      ->limit(10)
      ->get()
      ->map(fn($g) => $this->formatGame($g));

    return response()->json([
      'games' => $games->map(fn($g) => $this->formatGame($g)),
      'most_played' => $mostPlayed,
      'newest' => $newest,
      'categories' => Game::where('is_active', true)
        ->select('category')
        ->distinct()
        ->pluck('category'),
    ]);
  }

  public function show($slug)
  {
    $game = Game::where('slug', $slug)->where('is_active', true)->firstOrFail();

    $proxy = app(\App\Services\GameProxyService::class);
    $proxied = $proxy->supports($game);

    return response()->json([
      ...$this->formatGame($game),
      'iframe_url' => $game->iframe_url,
      // Ad-free copy on game.chuyenbienhoa.com (guests: progress kept on the
      // device; signed-in players get a URL with a ticket from POST play-ticket).
      'proxy_url' => $proxied ? $proxy->pageUrl($game) : null,
      'proxy_host' => $proxied ? \App\Services\GameProxyService::host() : null,
    ]);
  }

  public function random(Request $request)
  {
    $query = Game::where('is_active', true);

    if ($request->filled('platform') && in_array($request->platform, ['pc', 'mobile'])) {
      $query->where(function ($q) use ($request) {
        $q->where('platform', 'both')->orWhere('platform', $request->platform);
      });
    }

    $game = $query->inRandomOrder()->first();

    if (!$game) {
      return response()->json(['message' => 'Không có game nào khả dụng.'], 404);
    }

    return response()->json($this->formatGame($game));
  }

  /**
   * Start a play session. Called right when the iframe is shown.
   */
  public function startSession(Request $request, $slug)
  {
    $game = Game::where('slug', $slug)->where('is_active', true)->firstOrFail();
    $user = Auth::user();

    $session = GameSession::create([
      'user_id' => $user->id,
      'game_id' => $game->id,
      'started_at' => now(),
    ]);

    return response()->json(['session_id' => $session->id]);
  }

  /**
   * Heartbeat/end shared logic: recompute duration server-side from
   * started_at (never trust a client-supplied elapsed value), and award
   * 1 XP for every newly-completed minute since the last heartbeat.
   *
   * Game XP is its own score (the games leaderboard). It feeds the site-wide
   * points at a fixed rate: every XP_PER_POINTS_STEP XP a player has earned
   * in total - across all their sessions, so short plays add up - is worth
   * POINTS_PER_STEP points.
   */
  private const SECONDS_PER_XP = 60;
  private const XP_PER_POINTS_STEP = 5;
  private const POINTS_PER_STEP = 2;

  private function syncSession(GameSession $session, bool $closing): array
  {
    $now = now();
    $newDuration = max($session->duration_seconds, $session->started_at->diffInSeconds($now));
    $previousBlocks = intdiv($session->duration_seconds, self::SECONDS_PER_XP);
    $newBlocks = intdiv($newDuration, self::SECONDS_PER_XP);
    $xpToAward = max(0, $newBlocks - $previousBlocks);

    // The player's total before this award, to see how many 5-XP steps the
    // award completes.
    $totalBefore = $xpToAward > 0
      ? (int) GameSession::where('user_id', $session->user_id)->sum('xp_earned')
      : 0;

    $session->duration_seconds = $newDuration;
    $session->xp_earned += $xpToAward;
    if ($closing) {
      $session->ended_at = $now;
    }
    $session->save();

    if ($xpToAward > 0) {
      $steps = intdiv($totalBefore + $xpToAward, self::XP_PER_POINTS_STEP)
        - intdiv($totalBefore, self::XP_PER_POINTS_STEP);

      if ($steps > 0) {
        PointsService::onGamePlayed($session->user_id, $steps * self::POINTS_PER_STEP, $session->id);
      }
    }

    return [
      'duration_seconds' => $session->duration_seconds,
      'xp_earned' => $session->xp_earned,
      'xp_awarded_this_call' => $xpToAward,
    ];
  }

  public function heartbeat(Request $request, $sessionId)
  {
    $session = GameSession::where('id', $sessionId)
      ->where('user_id', Auth::id())
      ->whereNull('ended_at')
      ->firstOrFail();

    return response()->json($this->syncSession($session, false));
  }

  public function endSession(Request $request, $sessionId)
  {
    $session = GameSession::where('id', $sessionId)
      ->where('user_id', Auth::id())
      ->whereNull('ended_at')
      ->firstOrFail();

    return response()->json($this->syncSession($session, true));
  }

  /**
   * Game-specific leaderboard - total XP earned from playing games only
   * (separate from the site-wide forum points ranking).
   */
  public function leaderboard(Request $request)
  {
    $period = $request->input('period', 'week'); // week|all
    $query = DB::table('cyo_game_sessions')
      ->select('user_id')
      ->selectRaw('SUM(xp_earned) as total_xp')
      ->groupBy('user_id')
      ->orderByDesc('total_xp')
      ->limit(20);

    if ($period === 'week') {
      $query->where('created_at', '>=', now()->subWeek());
    }

    $rows = $query->get();

    $users = AuthAccount::whereIn('id', $rows->pluck('user_id'))
      ->with('profile')
      ->get()
      ->keyBy('id');

    $leaderboard = $rows
      ->filter(fn($row) => isset($users[$row->user_id]))
      ->map(function ($row) use ($users) {
        $user = $users[$row->user_id];
        return [
          'id' => $user->id,
          'username' => $user->username,
          'profile_name' => $user->profile->profile_name ?? $user->username,
          'avatar_url' => $user->avatarUrl(),
          'xp' => (int) $row->total_xp,
        ];
      })
      ->values();

    return response()->json(['leaderboard' => $leaderboard]);
  }

  // A session counts as "currently playing" if it hasn't ended and had a
  // heartbeat within this window - heartbeats fire every 20s from the
  // client, so 2 missed beats means the player is gone (tab closed, app
  // killed, etc. without a clean endSession call).
  private const ACTIVE_WINDOW_SECONDS = 60;

  /**
   * Who is playing what, right now - shown under the leaderboard alongside
   * the XP ranking. Most-recently-active players first, one row per session.
   */
  public function nowPlaying(Request $request)
  {
    $sessions = GameSession::query()
      ->whereNull('ended_at')
      ->where('updated_at', '>=', now()->subSeconds(self::ACTIVE_WINDOW_SECONDS))
      ->with(['game', 'user.profile'])
      ->orderByDesc('updated_at')
      ->limit(30)
      ->get();

    $players = $sessions
      ->filter(fn($session) => $session->game && $session->user)
      ->map(function ($session) {
        $user = $session->user;
        return [
          'user_id' => $user->id,
          'username' => $user->username,
          'profile_name' => $user->profile->profile_name ?? $user->username,
          'avatar_url' => $user->avatarUrl(),
          'game_name' => $session->game->name,
          'game_slug' => $session->game->slug,
        ];
      })
      ->values();

    return response()->json(['playing' => $players]);
  }
}
