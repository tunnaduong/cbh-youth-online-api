<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GamePlayerState;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Serves games through our own host, game.chuyenbienhoa.com, instead of the
 * game's host (Famobi's CDN):
 *
 *   https://game.chuyenbienhoa.com/{slug}/?t={ticket}   the game page
 *   https://game.chuyenbienhoa.com/{slug}/{file}        the game's files (public, cached by Cloudflare)
 *   POST .../{slug}/__cyo/save?t={ticket}               the player's save (localStorage + cookies)
 *   GET  .../{slug}/__cyo/state?t={ticket}              the save's version (another device saved?)
 *
 * - Ads: the Famobi bootstrap (api.famobi.com -> the play.famobi.com wrapper
 *   with GPT/IMA/Prebid/GTM) is removed from the page and a shim takes its
 *   place; scripts from other hosts are dropped and blocked by CSP.
 * - Sync: the page runs sandboxed without same-origin (an opaque origin), so it
 *   can never read the site's cookies (auth_token lives on .chuyenbienhoa.com).
 *   The shim gives the game an in-memory localStorage and document.cookie,
 *   seeded from the player's save on the server and posted back on change, so
 *   the same progress is on every device signed in to the same account.
 * - Only the game's own host and folder are fetched; redirects are not followed.
 */
class GameProxyService
{
    public const DEFAULT_HOST = 'game.chuyenbienhoa.com';

    public const TICKET_TTL_SECONDS = 12 * 3600;

    private const MAX_CACHED_BODY_BYTES = 8_000_000;

    private const CACHE_TTL_SECONDS = 7 * 86400;

    public const MAX_STORAGE_KEYS = 1000;

    public const MAX_STORAGE_VALUE_BYTES = 3500000;

    public const MAX_STORAGE_BYTES = 4500000;

    public const MAX_COOKIES = 100;

    public const MAX_COOKIE_VALUE_BYTES = 4096;

    // Sandbox without allow-same-origin: the game gets an opaque origin.
    public const SANDBOX = 'sandbox allow-scripts allow-pointer-lock allow-forms allow-modals allow-orientation-lock';

    // Pages that may frame a game.
    public const FRAME_ANCESTORS = "frame-ancestors https://chuyenbienhoa.com https://*.chuyenbienhoa.com http://localhost:* http://chuyenbienhoa.test http://*.chuyenbienhoa.test";

    // Script hosts a game may use besides itself (libraries, not ads).
    public const SCRIPT_CDNS = [
        'cdnjs.cloudflare.com',
        'cdn.jsdelivr.net',
        'unpkg.com',
        'code.jquery.com',
        'ajax.googleapis.com',
    ];

    private const TYPES_BY_EXTENSION = [
        'js' => 'application/javascript',
        'mjs' => 'application/javascript',
        'json' => 'application/json',
        'wasm' => 'application/wasm',
        'css' => 'text/css',
        'html' => 'text/html; charset=UTF-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'm4a' => 'audio/mp4',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
    ];

    public static function host(): string
    {
        // A default here, not only in config: a cached config built before this
        // key existed would otherwise read null.
        return config('services.game_proxy.host') ?: self::DEFAULT_HOST;
    }

    // ----- table -----------------------------------------------------------

    /**
     * The save table, created here if `php artisan migrate` has not been run on
     * this server yet (the migration does the same and skips an existing table).
     */
    public static function ensureTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }

        if (! Cache::get('game_proxy:table_ok')) {
            if (! Schema::hasTable('cyo_game_player_states')) {
                Schema::create('cyo_game_player_states', function (Blueprint $table) {
                    self::defineTable($table);
                });
            }
            Cache::forever('game_proxy:table_ok', true);
        }

        $checked = true;
    }

    public static function defineTable(Blueprint $table): void
    {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('game_id');
        // Encrypted JSON: the game's localStorage for this player (key => value).
        $table->longText('storage');
        // Encrypted JSON: the game's document.cookie jar (name => {v, e}).
        $table->longText('cookies');
        // Goes up on every save; a page compares it to know another device saved.
        $table->unsignedInteger('version')->default(0);
        $table->timestamps();

        $table->unique(['user_id', 'game_id']);
        $table->index('game_id');
    }

    // ----- addresses -------------------------------------------------------

    public function pageUrl(Game $game, ?string $ticket = null): string
    {
        // The game's own query (fg_uid, fg_pid... for Famobi) stays on the page
        // address: Famobi's API reads it from location.search.
        parse_str((string) parse_url((string) $game->iframe_url, PHP_URL_QUERY), $query);
        unset($query['original_ref'], $query['t']);
        if ($ticket) {
            $query['t'] = $ticket;
        }

        return 'https://'.self::host().'/'.$game->slug.'/'.($query ? '?'.http_build_query($query) : '');
    }

    // ----- Famobi's own API, with ads and tracking switched off -------------

    /** fg_uid / fg_pid of a Famobi game, or null. */
    public function famobiIds(Game $game): ?array
    {
        if (! str_contains((string) parse_url((string) $game->iframe_url, PHP_URL_HOST), 'famobi.com')) {
            return null;
        }
        parse_str((string) parse_url((string) $game->iframe_url, PHP_URL_QUERY), $q);
        $uid = $q['fg_uid'] ?? '';
        $pid = $q['fg_pid'] ?? '';
        if (! preg_match('/^[a-f0-9-]{36}$/', $uid) || ! preg_match('/^[a-f0-9-]{36}$/', $pid)) {
            return null;
        }

        return ['uid' => $uid, 'pid' => $pid];
    }

    /**
     * The game's Famobi API script (the fg_api config + loader of the core
     * gameapi.js) as Famobi serves it inside its own wrapper, with ads,
     * tracking, Google Tag Manager and the expiry redirect taken out.
     * Null when Famobi does not hand it out (the page then uses the stand-in).
     */
    public function famobiApiScript(Game $game): ?string
    {
        $ids = $this->famobiIds($game);
        if (! $ids) {
            return null;
        }

        $cacheKey = 'game_proxy:famobi_api:v1:'.$game->id;
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached !== '' ? $cached : null;
        }

        $script = null;
        try {
            $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
            // The wrapper hands out the game address with a fresh fg_beat; the
            // API only answers with the real script for such an address.
            $location = $game->iframe_url;
            $wrapper = Http::timeout(15)->withHeaders(['User-Agent' => $ua])->get("https://play.famobi.com/html5game/{$ids['uid']}/A1000-10B");
            if ($wrapper->ok() && preg_match('/redirectUrl\s*=\s*"([^"]+)"/', $wrapper->body(), $m)) {
                $decoded = json_decode('"'.$m[1].'"');
                if (is_string($decoded) && str_starts_with($decoded, 'https://games.cdn.famobi.com/')) {
                    $location = $decoded;
                }
            }

            $api = Http::timeout(15)
                ->withHeaders(['User-Agent' => $ua, 'Referer' => $location, 'Accept' => '*/*'])
                ->get("https://api.famobi.com/gameapi/script/{$ids['uid']}/{$ids['pid']}", ['_location' => $location]);
            if ($api->ok() && str_contains($api->body(), 'new fg_api(')) {
                $script = $this->sanitizeFamobiApi($api->body());
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // A miss is remembered briefly so a Famobi outage does not slow every page.
        Cache::put($cacheKey, $script ?? '', $script ? 6 * 3600 : 300);

        return $script;
    }

    public function sanitizeFamobiApi(string $js): string
    {
        // Everything after the core loader: the expiry redirect to
        // play.famobi.com and the Google Tag Manager loader.
        $cut = strpos($js, 'window.famobi_ts');
        if ($cut !== false) {
            $js = substr($js, 0, $cut);
        }
        $js = preg_replace('#\(function\s*\(document,\s*url,\s*newJS[\s\S]*?googletagmanager[\s\S]*$#', '', $js);

        // Ads off in the config the API is created with.
        $js = str_replace('"ads":{', '"ads":{"off":true,', $js);

        return strtr($js, [
            '"ads":1' => '"ads":0',
            '"rewarded":1' => '"rewarded":0',
            '"tracking":1' => '"tracking":0',
            '"googleanalytics":true' => '"googleanalytics":false',
            '"gameanalytics":true' => '"gameanalytics":false',
            '"show_initial":true' => '"show_initial":false',
            '"show_video":true' => '"show_video":false',
            '"show_banner":true' => '"show_banner":false',
            '"show_interstitial":true' => '"show_interstitial":false',
            '"dfp_available":true' => '"dfp_available":false',
            '"provider":"dfp"' => '"provider":"none"',
        ]);
    }

    /**
     * Answers the root path /html5games/gameapi/v1.js on the game host, which
     * every Famobi page asks for (its bootstrap, or GameInterface): loads the
     * page's game API from /{slug}/__cyo/famobi-api.js instead of Famobi's
     * redirect to the ad wrapper.
     */
    public function famobiLoaderScript(): string
    {
        return <<<'JS'
(function (d) {
  if (typeof fg_api == "function" && typeof famobi != "undefined" && famobi instanceof fg_api) return;
  var m = d.location.pathname.match(/^\/([a-z0-9-]+)\//);
  if (!m) return;
  var s = d.createElement('script');
  var first = d.getElementsByTagName('script')[0];
  s.src = '/' + m[1] + '/__cyo/famobi-api.js';
  if (first && first.parentNode) first.parentNode.insertBefore(s, first); else d.head.appendChild(s);
})(document);
JS;
    }

    // ----- tickets ---------------------------------------------------------

    /** @return array{0: string, 1: int} [token, expires_at unix timestamp] */
    public function issueTicket(int $userId, int $gameId): array
    {
        $expires = now()->getTimestamp() + self::TICKET_TTL_SECONDS;
        $payload = "{$userId}.{$gameId}.{$expires}";

        return ["{$payload}.".$this->sign($payload), $expires];
    }

    /** @return array{user_id: int, game_id: int}|null */
    public function verifyTicket(?string $token): ?array
    {
        if (! is_string($token) || ! preg_match('/^(\d+)\.(\d+)\.(\d+)\.([a-f0-9]{64})$/', $token, $m)) {
            return null;
        }

        [, $userId, $gameId, $expires, $signature] = $m;
        if ((int) $expires < now()->getTimestamp() || ! hash_equals($this->sign("{$userId}.{$gameId}.{$expires}"), $signature)) {
            return null;
        }

        return ['user_id' => (int) $userId, 'game_id' => (int) $gameId];
    }

    private function sign(string $payload): string
    {
        // A key derived from APP_KEY, so a ticket cannot be reused as any other signature.
        return hash_hmac('sha256', $payload, hash('sha256', 'game-proxy|'.config('app.key'), true));
    }

    // ----- upstream addresses ----------------------------------------------

    /**
     * The folder the game's files live in, from the stored iframe_url.
     * Returns null when the address is not one the proxy can serve.
     */
    public function gameBase(Game $game): ?string
    {
        $parts = parse_url((string) $game->iframe_url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        if (! str_ends_with($path, '/')) {
            // "/minecraft" is a folder; "/game/index.html" is a file inside "/game/".
            $last = basename($path);
            $path = str_contains($last, '.') ? dirname($path).'/' : $path.'/';
        }

        return 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').$path;
    }

    /**
     * Full upstream URL for one file under the game's folder, or null when the
     * path tries to leave the folder.
     */
    public function assetUrl(Game $game, string $path, ?string $query = null): ?string
    {
        $base = $this->gameBase($game);
        if ($base === null) {
            return null;
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            $decoded = rawurldecode($segment);
            if ($segment === '' || $decoded === '.') {
                continue;
            }
            // Reject ".." in any encoding, and anything that smuggles a separator.
            if ($decoded === '..' || str_contains($decoded, '/') || str_contains($decoded, '\\') || str_contains($decoded, "\0")) {
                return null;
            }
            $segments[] = $segment;
        }

        $url = $base.implode('/', $segments);
        if ($query !== null && $query !== '') {
            $url .= '?'.$query;
        }

        return $url;
    }

    /**
     * Games that cannot run through the proxy and keep their own address:
     * thug-racer is a GWT build that scripts into a child frame, which a
     * sandbox without same-origin never allows.
     */
    public const UNSUPPORTED_SLUGS = ['thug-racer'];

    /**
     * Only Famobi's games go through the proxy (they carry the ads). Others,
     * like the self-hosted Minecraft launcher, link across their own host and
     * keep their own address.
     */
    public function supports(Game $game): bool
    {
        return $this->gameBase($game) !== null
            && $this->famobiIds($game) !== null
            && ! in_array($game->slug, self::UNSUPPORTED_SLUGS, true);
    }

    // ----- fetching --------------------------------------------------------

    /**
     * Fetch one upstream file. Public files are cached for every player.
     *
     * @return array{status: int, type: string, body: string}|null (null = network failure)
     */
    public function fetch(string $url): ?array
    {
        $cacheKey = 'game_proxy:v2:'.sha1($url);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(60)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
                    'Accept' => '*/*',
                ])
                ->get($url);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        $status = $response->status();
        if ($status !== 200) {
            return ['status' => $status, 'type' => '', 'body' => ''];
        }

        $body = $response->body();
        $type = (string) ($response->header('Content-Type') ?: '');
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (($type === '' || str_starts_with($type, 'application/octet-stream') || str_starts_with($type, 'binary/') || str_starts_with($type, 'text/plain')) && isset(self::TYPES_BY_EXTENSION[$ext])) {
            $type = self::TYPES_BY_EXTENSION[$ext];
        }

        $result = ['status' => 200, 'type' => $type ?: 'application/octet-stream', 'body' => $body];

        if (strlen($body) <= self::MAX_CACHED_BODY_BYTES) {
            Cache::put($cacheKey, $result, self::CACHE_TTL_SECONDS);
        }

        return $result;
    }

    // ----- the player's save -----------------------------------------------

    /** @return array{storage: array, cookies: array, version: int} */
    public function stateFor(int $gameId, int $userId): array
    {
        self::ensureTable();
        $state = GamePlayerState::where('user_id', $userId)->where('game_id', $gameId)->first();

        return [
            'storage' => is_array($state?->storage) ? $state->storage : [],
            'cookies' => is_array($state?->cookies) ? $state->cookies : [],
            'version' => (int) ($state?->version ?? 0),
        ];
    }

    public function versionFor(int $gameId, int $userId): int
    {
        self::ensureTable();

        return (int) (GamePlayerState::where('user_id', $userId)->where('game_id', $gameId)->value('version') ?? 0);
    }

    /** A flat map of string => string within the limits, or null. */
    public function cleanStorage(mixed $data): ?array
    {
        if (! is_array($data) || count($data) > self::MAX_STORAGE_KEYS) {
            return null;
        }

        $clean = [];
        $total = 0;
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if (! is_string($value) || strlen($key) > 512 || strlen($value) > self::MAX_STORAGE_VALUE_BYTES) {
                return null;
            }
            $total += strlen($key) + strlen($value);
            if ($total > self::MAX_STORAGE_BYTES) {
                return null;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }

    /** name => {v: string, e: int|null (expiry, ms)} within the limits, or null. */
    public function cleanCookies(mixed $data): ?array
    {
        if ($data === null) {
            return [];
        }
        if (! is_array($data) || count($data) > self::MAX_COOKIES) {
            return null;
        }

        $clean = [];
        foreach ($data as $name => $cookie) {
            $name = (string) $name;
            if (strlen($name) > 256 || ! is_array($cookie) || ! is_string($cookie['v'] ?? null) || strlen($cookie['v']) > self::MAX_COOKIE_VALUE_BYTES) {
                return null;
            }
            $expires = $cookie['e'] ?? null;
            $clean[$name] = ['v' => $cookie['v'], 'e' => is_numeric($expires) ? (int) $expires : null];
        }

        return $clean;
    }

    /** Replace the player's save; returns the new version. */
    public function saveState(int $gameId, int $userId, array $storage, array $cookies): int
    {
        self::ensureTable();

        return DB::transaction(function () use ($gameId, $userId, $storage, $cookies) {
            // Creating the row first keeps two first saves from racing on the insert.
            GamePlayerState::query()->insertOrIgnore([
                'user_id' => $userId,
                'game_id' => $gameId,
                'storage' => Crypt::encryptString('[]'),
                'cookies' => Crypt::encryptString('[]'),
                'version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $state = GamePlayerState::where('user_id', $userId)->where('game_id', $gameId)->lockForUpdate()->firstOrFail();
            $state->storage = $storage;
            $state->cookies = $cookies;
            $state->version = (int) $state->version + 1;
            $state->save();

            return $state->version;
        });
    }

    // ----- the page --------------------------------------------------------

    /**
     * Make the game's page run through the proxy: remove the Famobi bootstrap
     * (ads) and scripts from other hosts, and put the shim first.
     *
     * @param  array  $config  window.__CYO__ for the shim
     */
    public function rewriteDocument(string $html, Game $game, array $config): string
    {
        $base = $this->gameBase($game);
        $json = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        $setup = 'window.__CYO__ = '.$json.";\n".$this->setupShim();

        // 1. Storage, cookies and the Famobi stand-in go first in <head>, before
        //    any of the game's scripts can run.
        // The in-memory IndexedDB (resources/game-proxy/idb.js) loads right
        // after, still before any of the game's scripts.
        $first = '<script>'.$setup.'</script><script src="/__cyo/idb.js"></script>';
        $html = preg_replace_callback('/<head([^>]*)>/i', fn ($m) => "<head{$m[1]}>\n".$first, $html, 1, $count);
        if ($count === 0) {
            $html = $first.$html;
        }

        // Pages that load Famobi's v1.js by full address would get the
        // redirect to the ad wrapper from it: use this host's loader instead.
        $html = preg_replace('#(?:https?:)?//games\.cdn\.famobi\.com(/html5games/gameapi/v1\.js)#i', '$1', $html);

        // 2. With Famobi's real API (famobiReal), the page's bootstrap stays: it
        //    asks this host for /html5games/gameapi/v1.js, which loads the API
        //    with ads off. Without it, the bootstrap (an IIFE that injects
        //    gameapi/v1.js) is replaced by a loader of the game's scripts and the
        //    shim's stand-in answers. Callbacks, not replacement strings:
        //    preg_replace would read "$1" in the code.
        if (empty($config['famobiReal'])) $html = preg_replace_callback(
            '/\(function\s*\(\s*document\s*,\s*url\s*,\s*fgJS[\s\S]*?gameapi\/v1\.js[^;]*;/',
            fn () => "/* proxy: ads and API bootstrap removed */\n".$this->loaderShim(),
            $html,
            1
        );

        // 3. Drop every script that loads from another host (ad and analytics
        //    tags), except a few library CDNs.
        $gameHost = parse_url((string) $base, PHP_URL_HOST);
        $html = preg_replace_callback(
            '/<script\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\'][^>]*>\s*<\/script>/i',
            function ($m) use ($gameHost) {
                $src = html_entity_decode($m[1]);
                $host = parse_url($src, PHP_URL_HOST);
                if (str_starts_with($src, '//')) {
                    $host = parse_url('https:'.$src, PHP_URL_HOST);
                }

                return ($host === null || $host === $gameHost || in_array($host, self::SCRIPT_CDNS, true)) ? $m[0] : '';
            },
            $html
        );

        return $html;
    }

    /** Content-Security-Policy for a game page. */
    public function pageCsp(Game $game): string
    {
        $upstream = parse_url((string) $this->gameBase($game), PHP_URL_HOST);
        // Famobi's core API only (its /gameapi/script/ redirects to the ad wrapper).
        $famobi = $this->famobiIds($game) ? 'api.famobi.com/assets/' : null;
        $scriptHosts = array_map(fn ($h) => 'https://'.$h, array_filter([self::host(), $upstream, $famobi, ...self::SCRIPT_CDNS]));

        return implode('; ', [
            self::SANDBOX,
            self::FRAME_ANCESTORS,
            // Ad SDKs a game injects at run time (IMA, GPT, GTM...) do not load.
            "script-src 'unsafe-inline' 'unsafe-eval' blob: data: ".implode(' ', $scriptHosts),
            "frame-src blob: data:",
        ]);
    }

    /**
     * Runs first on the page: localStorage, sessionStorage and document.cookie
     * (the opaque origin has none), the save, and the Famobi stand-in.
     */
    private function setupShim(): string
    {
        return <<<'JS'
(function () {
  var C = window.__CYO__ || {};
  var parentWin = window.parent && window.parent !== window ? window.parent : null;

  // Setting document.domain throws in a sandboxed frame; some games do it.
  try { Object.defineProperty(document, 'domain', { configurable: true, get: function () { return location.hostname; }, set: function () {} }); } catch (e) {}

  // ---- the player's save ----------------------------------------------------
  var initialStorage = C.storage || {};
  var initialCookies = C.cookies || {};
  if (!C.saveUrl) {
    // A guest: the page that frames the game keeps the save in its own
    // storage and passes it in the address (#cyo=...).
    try {
      var h = location.hash.match(/[#&]cyo=([^&]*)/);
      if (h) {
        var g = JSON.parse(decodeURIComponent(h[1]));
        initialStorage = g.storage || {};
        initialCookies = g.cookies || {};
      }
      if (h) history.replaceState(null, '', location.pathname + location.search);
    } catch (e) {}
  }

  var version = C.version || 0;
  var local = new Map();
  // Extra parts of the save that are not the game's localStorage
  // (__cyo_idb = the IndexedDB dump made by /__cyo/idb.js).
  var extra = {};
  Object.keys(initialStorage).forEach(function (k) {
    if (k.indexOf('__cyo_') === 0) { extra[k] = String(initialStorage[k]); return; }
    local.set(k, String(initialStorage[k]));
  });
  try { Object.defineProperty(window, '__cyoIdbRestore', { configurable: true, value: extra.__cyo_idb || null }); } catch (e) {}
  try {
    Object.defineProperty(window, '__cyoSync', { configurable: true, value: {
      set: function (k, v) {
        if (v === null || v === undefined || v === '') { if (k in extra) { delete extra[k]; changed(); } return; }
        if (extra[k] !== v) { extra[k] = String(v); changed(); }
      }
    } });
  } catch (e) {}
  var jar = {};
  Object.keys(initialCookies).forEach(function (k) { var c = initialCookies[k]; if (c && typeof c.v === 'string') jar[k] = { v: c.v, e: c.e || null }; });

  var dirty = false;
  var timer = null;
  var saving = false;

  function snapshot() {
    var now = Date.now();
    var cookies = {};
    Object.keys(jar).forEach(function (k) { if (!jar[k].e || jar[k].e > now) cookies[k] = jar[k]; });
    return { storage: Object.assign(Object.fromEntries(local), extra), cookies: cookies, base: version };
  }

  function tellParent(data) {
    if (!parentWin) return;
    try { parentWin.postMessage({ type: 'cyo-game-save', slug: C.slug, storage: data.storage, cookies: data.cookies }, '*'); } catch (e) {}
  }

  function flush(leaving) {
    if (!dirty) return;
    dirty = false;
    clearTimeout(timer);
    var data = snapshot();
    tellParent(data);
    if (!C.saveUrl) return;
    var body = JSON.stringify(data);
    if (leaving && navigator.sendBeacon && body.length < 60000) {
      try { if (navigator.sendBeacon(C.saveUrl, new Blob([body], { type: 'text/plain' }))) return; } catch (e) {}
    }
    saving = true;
    try {
      fetch(C.saveUrl, { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: body, keepalive: !!leaving && body.length < 60000 })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) { saving = false; if (j && j.version) version = j.version; })
        .catch(function () { saving = false; dirty = true; schedule(5000); });
    } catch (e) { saving = false; }
  }
  function schedule(ms) {
    clearTimeout(timer);
    timer = setTimeout(function () { flush(false); }, ms);
  }
  function changed() {
    dirty = true;
    schedule(1000);
  }
  window.addEventListener('pagehide', function () { flush(true); });
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { flush(true); return; }
    // Back to this tab: if another device saved since this page loaded, load
    // that save (the page reloads with it) instead of overwriting it later.
    if (!C.stateUrl || dirty || saving) return;
    fetch(C.stateUrl).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
      if (j && j.version > version && !dirty) location.reload();
    }).catch(function () {});
  });

  // ---- localStorage / sessionStorage ------------------------------------------
  function makeStorage(map, onChange) {
    var api = {
      getItem: function (k) { k = String(k); return map.has(k) ? map.get(k) : null; },
      setItem: function (k, v) { k = String(k); v = String(v); if (map.get(k) !== v) { map.set(k, v); onChange(); } },
      removeItem: function (k) { k = String(k); if (map.has(k)) { map.delete(k); onChange(); } },
      clear: function () { if (map.size) { map.clear(); onChange(); } },
      key: function (i) { var keys = Array.from(map.keys()); return i >= 0 && i < keys.length ? keys[i] : null; }
    };
    Object.defineProperty(api, 'length', { configurable: true, enumerable: false, get: function () { return map.size; } });
    return new Proxy(api, {
      get: function (t, k) {
        if (k in t) return t[k];
        if (typeof k === 'string' && map.has(k)) return map.get(k);
        if (k === Symbol.toStringTag) return 'Storage';
        return undefined;
      },
      set: function (t, k, v) { if (typeof k !== 'string' || k in t) return true; api.setItem(k, v); return true; },
      deleteProperty: function (t, k) { if (typeof k === 'string') api.removeItem(k); return true; },
      has: function (t, k) { return (k in t) || map.has(k); },
      ownKeys: function () { return Array.from(map.keys()); },
      getOwnPropertyDescriptor: function (t, k) {
        if (typeof k === 'string' && map.has(k)) return { value: map.get(k), writable: true, enumerable: true, configurable: true };
        return undefined;
      }
    });
  }
  var localStore = makeStorage(local, changed);
  var sessionStore = makeStorage(new Map(), function () {});
  try { Object.defineProperty(window, 'localStorage', { configurable: true, get: function () { return localStore; } }); } catch (e) {}
  try { Object.defineProperty(window, 'sessionStorage', { configurable: true, get: function () { return sessionStore; } }); } catch (e) {}
  // No IndexedDB / Cache Storage in an opaque origin: hide them so libraries
  // (localforage, Construct, Unity) fall back to localStorage, which is synced.
  try { Object.defineProperty(window, 'indexedDB', { configurable: true, value: undefined }); } catch (e) {}
  try { void window.caches; } catch (e) { try { Object.defineProperty(window, 'caches', { configurable: true, value: undefined }); } catch (e2) {} }

  // ---- document.cookie ----------------------------------------------------------
  try {
    Object.defineProperty(document, 'cookie', {
      configurable: true,
      get: function () {
        var now = Date.now();
        return Object.keys(jar).filter(function (k) { return !jar[k].e || jar[k].e > now; }).map(function (k) { return k ? k + '=' + jar[k].v : jar[k].v; }).join('; ');
      },
      set: function (str) {
        var parts = String(str).split(';');
        var first = parts.shift();
        var eq = first.indexOf('=');
        var name = (eq === -1 ? '' : first.slice(0, eq)).trim();
        var value = (eq === -1 ? first : first.slice(eq + 1)).trim();
        var expires = null;
        parts.forEach(function (p) {
          var i = p.indexOf('=');
          var key = (i === -1 ? p : p.slice(0, i)).trim().toLowerCase();
          var val = i === -1 ? '' : p.slice(i + 1).trim();
          if (key === 'max-age') { var s = parseInt(val, 10); if (!isNaN(s)) expires = Date.now() + s * 1000; }
          else if (key === 'expires' && expires === null) { var t = Date.parse(val); if (!isNaN(t)) expires = t; }
        });
        if (expires !== null && expires <= Date.now()) { if (jar[name]) { delete jar[name]; changed(); } return; }
        jar[name] = { v: value, e: expires };
        changed();
      }
    });
  } catch (e) {}

  // ---- requests from the opaque origin --------------------------------------
  // The game's files answer with Access-Control-Allow-Origin: *, which does not
  // allow credentials, and there are none to send here anyway.
  try {
    var xhrCreds = Object.getOwnPropertyDescriptor(XMLHttpRequest.prototype, 'withCredentials');
    if (xhrCreds && xhrCreds.set) {
      Object.defineProperty(XMLHttpRequest.prototype, 'withCredentials', { configurable: true, get: function () { return false; }, set: function () {} });
    }
  } catch (e) {}
  // Tracking and ad pings answer "ok, nothing" without leaving the page.
  var BLOCKED = /(^|\.)(ip-api\.com|tracking\.html5games\.com|data\.html5games\.com|game-collector\.famobi\.com|google-analytics\.com|googletagmanager\.com|doubleclick\.net|googlesyndication\.com|googleadservices\.com|adservice\.google\.com|imasdk\.googleapis\.com|mixpanel\.com|mxpnl\.com|gameanalytics\.com|cookiepro\.com|cookielaw\.org|amazon-adsystem\.com|adnxs\.com|pubmatic\.com|rubiconproject\.com|criteo\.com|taboola\.com|outbrain\.com)$/i;
  function blocked(u) {
    try { return BLOCKED.test(new URL(String(u && u.url ? u.url : u), document.baseURI).hostname); } catch (e) { return false; }
  }
  var nativeFetch = window.fetch;
  if (nativeFetch) {
    window.fetch = function (input, init) {
      if (blocked(input)) return Promise.resolve(new Response('{}', { status: 200, headers: { 'Content-Type': 'application/json' } }));
      if (init && init.credentials === 'include') { init = Object.assign({}, init, { credentials: 'same-origin' }); }
      return nativeFetch.call(window, input, init);
    };
  }
  var xhrOpen = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (method, url) {
    if (blocked(url)) { arguments[0] = 'GET'; arguments[1] = 'data:application/json,%7B%7D'; }
    return xhrOpen.apply(this, arguments);
  };
  if (navigator.sendBeacon) {
    var beacon = navigator.sendBeacon.bind(navigator);
    try { navigator.sendBeacon = function (u, d) { return blocked(u) ? true : beacon(u, d); }; } catch (e) {}
  }

  // The game's own images count as cross-origin here, and WebGL refuses them
  // as textures unless they were loaded with CORS.
  var srcDesc = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'src');
  if (srcDesc && srcDesc.set) {
    Object.defineProperty(HTMLImageElement.prototype, 'src', {
      configurable: true,
      enumerable: srcDesc.enumerable,
      get: srcDesc.get,
      set: function (v) {
        try { if (!this.crossOrigin && !/^(data|blob):/.test(String(v))) this.crossOrigin = 'anonymous'; } catch (e) {}
        srcDesc.set.call(this, v);
      }
    });
  }

  // new Worker('file.js') needs a same-origin script, which an opaque origin
  // never has. Start it from a blob that loads the file, with relative
  // addresses inside the worker resolved against the file's real address.
  var NativeWorker = window.Worker;
  if (NativeWorker) {
    var PatchedWorker = function (url, opts) {
      var abs;
      try { abs = new URL(String(url), document.baseURI).href; } catch (e) { return new NativeWorker(url, opts); }
      if (/^(blob|data):/.test(abs)) return new NativeWorker(url, opts);
      var b = JSON.stringify(abs);
      var prelude = 'var __cyoBase=' + b + ';' +
        'var __cyoAbs=function(u){try{return new URL(String(u),__cyoBase).href}catch(e){return u}};' +
        'if(self.importScripts){var __cyoIS=self.importScripts;self.importScripts=function(){return __cyoIS.apply(self,Array.prototype.map.call(arguments,__cyoAbs))}}' +
        'if(self.fetch){var __cyoF=self.fetch;self.fetch=function(i,o){if(typeof i==="string"||i instanceof URL)i=__cyoAbs(i);return __cyoF.call(self,i,o)}}' +
        'if(self.XMLHttpRequest){var __cyoO=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){arguments[1]=__cyoAbs(u);return __cyoO.apply(this,arguments)}}';
      var isModule = opts && opts.type === 'module';
      var src = prelude + (isModule ? 'import ' + b + ';' : 'importScripts(' + b + ');');
      var blobUrl = URL.createObjectURL(new Blob([src], { type: 'application/javascript' }));
      return new NativeWorker(blobUrl, opts);
    };
    PatchedWorker.prototype = NativeWorker.prototype;
    window.Worker = PatchedWorker;
  }

  // No new tabs or windows from the game.
  window.open = function () { return null; };

  // Famobi's real API is loaded by the page (ads off): nothing to stand in for.
  if (C.famobiReal) return;

  // ---- Famobi API stand-in -------------------------------------------------
  // Games talk to window.famobi, which the Famobi wrapper and ad stack
  // provide. Calls that would show an ad answer "no ad" at once, handlers the
  // game registers are kept, and the start is sent when the game is ready.
  var handlers = {};
  var playerIsReady = false;
  var started = false;
  function startIfReady() {
    if (started || !playerIsReady || !handlers.startGame) return;
    started = true;
    setTimeout(function () { try { handlers.startGame(); } catch (e) {} }, 0);
  }

  // Anything not listed below resolves to another stub. A callback argument is
  // called with false, so nothing waits on an ad that never comes.
  function unknown() {
    var stub = function () {
      var cb = null;
      for (var i = 0; i < arguments.length; i++) if (typeof arguments[i] === 'function') cb = arguments[i];
      if (cb) { try { cb(false); } catch (e) {} }
      return unknown();
    };
    return new Proxy(stub, {
      get: function (t, k) {
        if (k === Symbol.toPrimitive) return function () { return ''; };
        if (k === 'then') return function (resolve) {
          if (typeof resolve === 'function') { try { resolve(undefined); } catch (e) {} }
          return unknown();
        };
        return unknown();
      }
    });
  }

  // famobi.__(key): text from the en-US strings file in the game's folder.
  var strings = {};
  function flatten(obj, prefix) {
    Object.keys(obj).forEach(function (k) {
      var v = obj[k];
      var key = prefix ? prefix + '.' + k : k;
      if (v && typeof v === 'object') flatten(v, key); else strings[key] = String(v);
    });
  }
  if (C.famobi) {
    nativeFetch && nativeFetch.call(window, new URL('localized/en-US/strings.json', document.baseURI).href)
      .then(function (r) { return r.ok ? r.json() : {}; })
      .then(function (j) { flatten(j['en-US'] || j, ''); })
      .catch(function () {});
  }

  function resolved(v) { return Promise.resolve(v); }
  var api = {
    onRequest: function (name, fn) { handlers[name] = fn; if (name === 'startGame') startIfReady(); },
    playerReady: function () { playerIsReady = true; startIfReady(); },
    gameReady: function () {},
    setPreloadProgress: function () {},
    log: function () {},
    hasFeature: function () { return false; },
    getFeatureProperties: function () { return {}; },
    getVolume: function () { return 1; },
    isMuted: function () { return false; },
    getCurrentLanguage: function () { return 'en'; },
    getBrandingButtonImage: function () { return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='; },
    moreGamesLink: function () { return ''; },
    getMoreGamesButtonImage: function () { return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='; },
    showAd: function () { var cb = null; for (var i = 0; i < arguments.length; i++) if (typeof arguments[i] === 'function') cb = arguments[i]; if (cb) setTimeout(function () { try { cb(false); } catch (e) {} }, 0); return resolved(false); },
    showInterstitialAd: function () { return resolved(false); },
    hasRewardedAd: function () { return false; },
    isRewardedAdAvailable: function () { return false; },
    rewardedAd: function (cb) { if (typeof cb === 'function') setTimeout(function () { try { cb({ rewardGranted: false }); } catch (e) {} }, 0); return resolved({ rewardGranted: false }); },
    __: function (text) {
      var s = String(text);
      if (s.indexOf('/') !== -1 || s.indexOf('text!') === 0) return s.replace(/localized\/$/, 'localized/en-US/');
      return Object.prototype.hasOwnProperty.call(strings, s) ? strings[s] : s;
    },
    localStorage: localStore,
    sessionStorage: sessionStore
  };
  window.famobi = new Proxy(api, { get: function (t, k) { return (k in t) ? t[k] : unknown(); } });
  window.famobi_analytics = unknown();
  window.famobi_tracking = unknown();
  // "fenster" is the wrapper's window object: the real window, plus stubs
  // for what only the wrapper had (subscribeToOffsetUpdates...).
  window.fenster = new Proxy({}, {
    get: function (t, k) {
      if (k in window) { var v = window[k]; return typeof v === 'function' && !/^[A-Z]/.test(String(k)) ? v.bind(window) : v; }
      return unknown();
    },
    set: function (t, k, v) { window[k] = v; return true; },
    has: function (t, k) { return true; }
  });

  // Pause and resume with the tab, as the wrapper does.
  document.addEventListener('visibilitychange', function () {
    var h = document.visibilityState === 'hidden' ? handlers.pauseGameplay : handlers.resumeGameplay;
    if (h) { try { h(); } catch (e) {} }
  });
})();
JS;
    }

    /** Takes the Famobi bootstrap's place: runs the game's script list in order. */
    private function loaderShim(): string
    {
        return <<<'JS'
(function () {
  var list = (window.famobi_gameJS || []).slice();
  (function next() {
    if (!list.length) return;
    var entry = list.shift();
    if (typeof entry === 'function') {
      try { entry(); } catch (e) { if (window.console) console.error(e); }
      next();
      return;
    }
    var s = document.createElement('script');
    s.src = entry;
    s.onload = next;
    s.onerror = next;
    document.head.appendChild(s);
  })();
})();
JS;
    }
}
