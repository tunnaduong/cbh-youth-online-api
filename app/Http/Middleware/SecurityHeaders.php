<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
  public function handle(Request $request, Closure $next): Response
  {
    $response = $next($request);

    $headers = [
      'X-Content-Type-Options' => 'nosniff',
      'X-Frame-Options' => 'SAMEORIGIN',
      'Referrer-Policy' => 'strict-origin-when-cross-origin',
      'Permissions-Policy' => 'camera=(self), microphone=(self), geolocation=()',
    ];

    foreach ($headers as $key => $value) {
      if (!$response->headers->has($key)) {
        $response->headers->set($key, $value);
      }
    }

    if (($request->isSecure() || app()->environment('production')) && !$response->headers->has('Strict-Transport-Security')) {
      $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    return $response;
  }
}
