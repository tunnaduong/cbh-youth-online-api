<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use App\Http\Controllers\GameProxyController;
use App\Services\GameProxyService;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * The application's route service provider.
 *
 * This provider is responsible for configuring the application's routes,
 * including rate limiting and loading the route files.
 */
class RouteServiceProvider extends ServiceProvider
{
  /**
   * The path to your application's "home" route.
   *
   * Typically, users are redirected here after authentication.
   *
   * @var string
   */
  public const HOME = '/';

  /**
   * Define your route model bindings, pattern filters, and other route configuration.
   *
   * @return void
   */
  public function boot(): void
  {
    RateLimiter::for('api', function (Request $request) {
      return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
    });

    // WebRTC call signaling (SDP offer/answer + trickle ICE candidates) bursts
    // 30-60 requests within a few seconds per call; give it a dedicated high limit.
    RateLimiter::for('calls', function (Request $request) {
      return Limit::perMinute(1000)->by('calls:' . ($request->user()?->id ?: $request->ip()));
    });

    // Game saves (game.chuyenbienhoa.com/{slug}/__cyo/*): key by ticket so a
    // busy household on one IP is not throttled together.
    RateLimiter::for('game-play', function (Request $request) {
      return Limit::perMinute(240)->by('game-play:' . ($request->query('t') ?: $request->ip()));
    });

    // Each AI quiz generation call burns AI credit across the shared
    // GEMINI_1..GEMINI_5 keys - cap it at 1 per user per minute so nobody
    // can spam /quiz/start and drain them.
    RateLimiter::for('quiz-generate', function (Request $request) {
      return Limit::perMinute(1)->by($request->user()?->id ?: $request->ip());
    });

    // In-app feedback is open to guests, so keep bots from flooding the
    // admin inbox: a few per minute, a couple dozen per day.
    RateLimiter::for('feedback', function (Request $request) {
      $key = $request->user()?->id ?: $request->ip();
      return [Limit::perMinute(3)->by('feedback-min:' . $key), Limit::perDay(20)->by('feedback-day:' . $key)];
    });

    // Anonymous confessions are completely public (no user_id stored), so
    // rate-limit by IP to keep spam out of the moderation queue.
    RateLimiter::for('confession', function (Request $request) {
      $key = $request->ip() ?: 'unknown';
      return [Limit::perMinute(3)->by('cfs-min:' . $key), Limit::perDay(15)->by('cfs-day:' . $key)];
    });

    RateLimiter::for('auth-login', function (Request $request) {
      $identifier = strtolower((string) $request->input('username', ''));
      return [
        Limit::perMinute(10)->by('login-ip:' . $request->ip()),
        Limit::perMinute(6)->by('login-acct:' . $request->ip() . '|' . $identifier),
      ];
    });

    RateLimiter::for('auth-register', function (Request $request) {
      return [
        Limit::perMinute(5)->by('register-min:' . $request->ip()),
        Limit::perHour(20)->by('register-hr:' . $request->ip()),
      ];
    });

    RateLimiter::for('password-reset', function (Request $request) {
      return [
        Limit::perMinute(5)->by('pwd-reset-min:' . $request->ip()),
        Limit::perHour(15)->by('pwd-reset-hr:' . $request->ip()),
      ];
    });

    $this->routes(function () {
      // Game proxy host (GameProxyService): registered first so the game's own
      // paths never reach the API / web routes. No session, cookies or CSRF.
      Route::domain(GameProxyService::host())->group(function () {
        Route::middleware('throttle:game-play')->group(function () {
          Route::post('/{slug}/__cyo/save', [GameProxyController::class, 'save'])->where('slug', '[a-z0-9-]+');
          Route::get('/{slug}/__cyo/state', [GameProxyController::class, 'state'])->where('slug', '[a-z0-9-]+');
        });
        Route::get('/', fn () => redirect('https://chuyenbienhoa.com/explore/games'));
        Route::get('/__cyo/idb.js', [GameProxyController::class, 'idbScript']);
        Route::get('/__cyo/health', [GameProxyController::class, 'health']);
        // Famobi pages ask for these from the site root.
        Route::get('/html5games/gameapi/v1.js', [GameProxyController::class, 'famobiLoader']);
        Route::get('/html5games/{path}', [GameProxyController::class, 'famobiShared'])->where('path', '.*');
        Route::get('/{slug}/__cyo/famobi-api.js', [GameProxyController::class, 'famobiApi'])->where('slug', '[a-z0-9-]+');
        Route::get('/{slug}/{path?}', [GameProxyController::class, 'serve'])
          ->where('slug', '[a-z0-9-]+')
          ->where('path', '.*');
      });

      Route::middleware('api')
        ->group(base_path('routes/api.php'));

      Route::middleware('web')
        ->group(base_path('routes/web.php'));
    });
  }
}
