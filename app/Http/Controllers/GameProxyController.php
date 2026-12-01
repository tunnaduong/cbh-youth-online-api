<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Services\GameProxyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Games played through game.chuyenbienhoa.com (see GameProxyService): no ads,
 * and the player's save follows the account to every device.
 */
class GameProxyController extends Controller
{
  public function __construct(private GameProxyService $proxy) {}

  /**
   * POST /v1.0/games/{slug}/play-ticket (auth): the address to put in the
   * game's iframe, carrying a signed ticket so the page can load and save
   * this player's progress.
   */
  public function ticket(Request $request, string $slug)
  {
    $game = Game::where('slug', $slug)->where('is_active', true)->firstOrFail();

    if (! $this->proxy->supports($game)) {
      return response()->json(['message' => 'Game này chưa hỗ trợ chế độ không quảng cáo.'], 422);
    }

    [$token, $expires] = $this->proxy->issueTicket(Auth::id(), $game->id);

    return response()->json([
      'url' => $this->proxy->pageUrl($game, $token),
      'proxy_host' => GameProxyService::host(),
      'expires_at' => date(DATE_ATOM, $expires),
    ]);
  }

  /** GET game.chuyenbienhoa.com/{slug}/{path?}: the game page or one of its files. */
  public function serve(Request $request, string $slug, ?string $path = '')
  {
    $game = $this->game($slug);
    $path = (string) ($path ?? '');
    $isPage = $path === '';

    // /{slug} without the slash: relative files would resolve one folder too high.
    if ($isPage && ! str_ends_with($request->getPathInfo(), '/')) {
      $query = $request->getQueryString();

      return redirect('/'.$game->slug.'/'.($query ? '?'.$query : ''), 301);
    }

    if ($isPage) {
      $upstream = $game->iframe_url;
    } else {
      // The ticket only belongs to the page; the files are the same for everyone.
      $query = $request->query();
      unset($query['t']);
      $upstream = $this->proxy->assetUrl($game, $path, $query ? http_build_query($query) : null);
      if ($upstream === null) {
        abort(404);
      }
    }

    $file = $this->proxy->fetch($upstream);
    if ($file === null || $file['status'] >= 500) {
      return $isPage
        ? response('<p style="font-family:sans-serif;color:#fff;text-align:center;margin-top:40vh">Không tải được game. Vui lòng thử lại sau.</p>', 502, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store'])
        : response('', 502, ['Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'no-store']);
    }

    if ($file['status'] !== 200) {
      return response('', $file['status'] ?: 404, ['Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'public, max-age=300']);
    }

    if ($isPage || str_starts_with($file['type'], 'text/html')) {
      return $this->page($request, $game, $file['body']);
    }

    return $this->asset($request, $file);
  }

  /** POST game.chuyenbienhoa.com/{slug}/__cyo/save?t=: the player's save (whole, replaces the old one). */
  public function save(Request $request, string $slug)
  {
    $game = $this->game($slug);
    $claims = $this->claims($request, $game);
    if (! $claims) {
      return response()->json(['message' => 'Phiên chơi đã hết hạn.'], 403, $this->cors());
    }

    $data = json_decode($request->getContent(), true);
    $storage = $this->proxy->cleanStorage($data['storage'] ?? null);
    $cookies = $this->proxy->cleanCookies($data['cookies'] ?? null);
    if ($storage === null || $cookies === null) {
      return response()->json(['message' => 'Dữ liệu lưu của game không hợp lệ.'], 422, $this->cors());
    }

    $version = $this->proxy->saveState($game->id, $claims['user_id'], $storage, $cookies);

    return response()->json(['version' => $version], 200, $this->cors() + ['Cache-Control' => 'no-store']);
  }

  /** GET game.chuyenbienhoa.com/{slug}/__cyo/state?t=: the save's version. */
  public function state(Request $request, string $slug)
  {
    $game = $this->game($slug);
    $claims = $this->claims($request, $game);
    if (! $claims) {
      return response()->json(['message' => 'Phiên chơi đã hết hạn.'], 403, $this->cors());
    }

    return response()->json(
      ['version' => $this->proxy->versionFor($game->id, $claims['user_id'])],
      200,
      $this->cors() + ['Cache-Control' => 'no-store']
    );
  }

  /** GET game.chuyenbienhoa.com/{slug}/__cyo/famobi-api.js: Famobi's API for this game, ads off. */
  public function famobiApi(string $slug)
  {
    $game = $this->game($slug);
    $script = $this->proxy->famobiApiScript($game);
    if ($script === null) {
      abort(404);
    }

    return response($script, 200, [
      'Content-Type' => 'application/javascript; charset=UTF-8',
      'Access-Control-Allow-Origin' => '*',
      'Cache-Control' => 'public, max-age=3600',
    ]);
  }

  /** GET game.chuyenbienhoa.com/__cyo/health: the save table is there and readable. */
  public function health()
  {
    try {
      GameProxyService::ensureTable();
      $count = \App\Models\GamePlayerState::count();

      return response()->json(['ok' => true, 'saves' => $count], 200, ['Cache-Control' => 'no-store']);
    } catch (\Throwable $e) {
      report($e);

      return response()->json(['ok' => false], 500, ['Cache-Control' => 'no-store']);
    }
  }

  /** GET game.chuyenbienhoa.com/__cyo/idb.js: in-memory IndexedDB synced with the save (resources/game-proxy/idb.src.js). */
  public function idbScript()
  {
    return response(file_get_contents(resource_path('game-proxy/idb.js')), 200, [
      'Content-Type' => 'application/javascript; charset=UTF-8',
      'Access-Control-Allow-Origin' => '*',
      'Cache-Control' => 'public, max-age=3600',
    ]);
  }

  /** GET game.chuyenbienhoa.com/html5games/gameapi/v1.js: see GameProxyService::famobiLoaderScript(). */
  public function famobiLoader()
  {
    return response($this->proxy->famobiLoaderScript(), 200, [
      'Content-Type' => 'application/javascript; charset=UTF-8',
      'Access-Control-Allow-Origin' => '*',
      'Cache-Control' => 'public, max-age=3600',
    ]);
  }

  /**
   * GET game.chuyenbienhoa.com/html5games/{path}: Famobi's shared files that
   * pages ask for from the site root (branding, preload images...).
   */
  public function famobiShared(Request $request, string $path)
  {
    if (str_contains($path, '..') || ! preg_match('#^[A-Za-z0-9._/-]+$#', $path)) {
      abort(404);
    }
    $query = $request->getQueryString();
    $file = $this->proxy->fetch('https://games.cdn.famobi.com/html5games/'.$path.($query ? '?'.$query : ''));
    if (! $file || $file['status'] !== 200) {
      return response('', $file['status'] ?? 502, $this->cors());
    }

    return $this->asset($request, $file);
  }

  // ---------------------------------------------------------------------

  private function game(string $slug): Game
  {
    $game = Game::where('slug', $slug)->where('is_active', true)->first();
    if (! $game || ! $this->proxy->supports($game)) {
      abort(404);
    }

    return $game;
  }

  /** @return array{user_id: int, game_id: int}|null */
  private function claims(Request $request, Game $game): ?array
  {
    $claims = $this->proxy->verifyTicket($request->query('t'));

    return ($claims && $claims['game_id'] === $game->id) ? $claims : null;
  }

  private function cors(): array
  {
    return ['Access-Control-Allow-Origin' => '*'];
  }

  private function page(Request $request, Game $game, string $html)
  {
    $claims = $this->claims($request, $game);
    $ticket = $claims ? (string) $request->query('t') : null;
    $base = '/'.$game->slug.'/__cyo/';

    $config = [
      'slug' => $game->slug,
      'famobi' => str_contains((string) $game->iframe_url, 'famobi.com'),
      'famobiReal' => $this->proxy->famobiApiScript($game) !== null,
      'saveUrl' => $ticket ? $base.'save?t='.$ticket : null,
      'stateUrl' => $ticket ? $base.'state?t='.$ticket : null,
    ];
    if ($claims) {
      try {
        $state = $this->proxy->stateFor($game->id, $claims['user_id']);
        $config['storage'] = (object) $state['storage'];
        $config['cookies'] = (object) $state['cookies'];
        $config['version'] = $state['version'];
      } catch (\Throwable $e) {
        // The save cannot be read (database trouble): the game still opens,
        // without loading or saving progress, rather than failing.
        report($e);
        $config['saveUrl'] = null;
        $config['stateUrl'] = null;
      }
    }

    $html = $this->proxy->rewriteDocument($html, $game, $config);

    return response($html, 200, [
      'Content-Type' => 'text/html; charset=UTF-8',
      'Content-Security-Policy' => $this->proxy->pageCsp($game),
      // The ticket is in this address; keep it out of Referer headers.
      'Referrer-Policy' => 'no-referrer',
      'Cache-Control' => 'no-store, private',
      'Access-Control-Allow-Origin' => '*',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

  /** A game file. Supports Range (Safari plays <audio>/<video> only with it). */
  private function asset(Request $request, array $file)
  {
    $body = $file['body'];
    $size = strlen($body);
    $headers = [
      'Content-Type' => $file['type'],
      'Access-Control-Allow-Origin' => '*',
      'Cross-Origin-Resource-Policy' => 'cross-origin',
      'Accept-Ranges' => 'bytes',
      'Cache-Control' => 'public, max-age=604800',
      'X-Content-Type-Options' => 'nosniff',
    ];

    $range = $request->header('Range');
    if ($range && $size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
      if ($m[1] === '') {
        $start = max(0, $size - (int) $m[2]);
        $end = $size - 1;
      } else {
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
      }
      if ($start > $end || $start >= $size) {
        return response('', 416, $headers + ['Content-Range' => "bytes */{$size}"]);
      }

      return response(substr($body, $start, $end - $start + 1), 206, $headers + [
        'Content-Range' => "bytes {$start}-{$end}/{$size}",
      ]);
    }

    return response($body, 200, $headers);
  }
}
