<?php

namespace App\Http\Controllers;

use App\Services\OgImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Share cards (og:image) for the web site: /v1.0/og/post/{id},
 * /v1.0/og/profile/{username}, /v1.0/og/page?title=&description=&label=.
 * Drawn by OgImageService; each card is kept 10 minutes in the cache and
 * sent with long CDN cache headers.
 */
class OgImageController extends Controller
{
  public function post(OgImageService $og, string $id)
  {
    $id = (int) $id;
    return $this->respond("og:v1:post:{$id}", fn () => $og->post($id));
  }

  public function profile(OgImageService $og, string $username)
  {
    return $this->respond('og:v1:profile:' . mb_strtolower($username), fn () => $og->profile($username));
  }

  public function page(Request $request, OgImageService $og)
  {
    $q = [
      'title' => mb_substr((string) $request->query('title', ''), 0, 200),
      'description' => mb_substr((string) $request->query('description', ''), 0, 400),
      'label' => mb_substr((string) $request->query('label', ''), 0, 60),
    ];
    return $this->respond('og:v1:page:' . md5(json_encode($q)), fn () => $og->page($q));
  }

  private function respond(string $key, \Closure $render)
  {
    $jpeg = Cache::get($key);
    if (!is_string($jpeg) || $jpeg === '') {
      $jpeg = $render();
      Cache::put($key, $jpeg, now()->addMinutes(10));
    }

    return response($jpeg, 200, [
      'Content-Type' => 'image/jpeg',
      'Content-Length' => strlen($jpeg),
      'Cache-Control' => 'public, max-age=3600, s-maxage=86400, stale-while-revalidate=604800',
      'Access-Control-Allow-Origin' => '*',
    ]);
  }
}
