<?php

namespace App\Services;

use App\Models\AuthAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Captures silent client/network/device telemetry (IP, proxy & Cloudflare
 * metadata, full User-Agent, Sec-CH-UA client hints, X-Client-* headers, and
 * optional client_meta JSON) without altering visible API responses.
 */
class ClientTelemetryService
{
  private const PLATFORMS = ['web', 'ios', 'android'];

  // Safe non-secret metadata keys that contain "token" in their name.
  private const SAFE_META_KEYS = [
    'has_push_token',
    'push_token_hash',
    'token_id',
    'token_name',
  ];

  private const SECRET_META_PATTERN = '/password|token|secret|otp|credential|verifier|signature|cvv|card/i';

  /**
   * Resolve the best real client IP behind Cloudflare / reverse proxies.
   */
  public static function resolveClientIp(Request $request): ?string
  {
    foreach (['CF-Connecting-IP', 'True-Client-IP', 'X-Real-IP'] as $header) {
      $val = trim((string) $request->header($header, ''));
      if ($val !== '' && filter_var($val, FILTER_VALIDATE_IP)) {
        return $val;
      }
    }

    $xff = trim((string) $request->header('X-Forwarded-For', ''));
    if ($xff !== '') {
      foreach (explode(',', $xff) as $part) {
        $candidate = trim($part);
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
          return $candidate;
        }
      }
    }

    $ip = trim((string) ($request->ip() ?? ''));
    return $ip !== '' ? $ip : null;
  }

  /**
   * Decode a URL-encoded client header safely.
   */
  public static function decodeHeader(Request $request, string $name, int $maxLength = 255): ?string
  {
    $value = $request->header($name);
    if (!is_string($value)) {
      return null;
    }

    $decoded = trim(rawurldecode($value));

    return $decoded === '' ? null : Str::limit($decoded, $maxLength, '');
  }

  /**
   * Extract compact silent telemetry headers sent on every web/mobile request.
   */
  public static function clientHeadersFromRequest(Request $request): array
  {
    return array_filter([
      'client_id' => self::decodeHeader($request, 'X-Client-Id', 120),
      'fingerprint' => self::decodeHeader($request, 'X-Device-Fingerprint', 120),
      'timezone' => self::decodeHeader($request, 'X-Client-Timezone', 100),
      'locale' => self::decodeHeader($request, 'X-Client-Locale', 60),
      'screen' => self::decodeHeader($request, 'X-Client-Screen', 60),
      'ota' => self::decodeHeader($request, 'X-Client-Ota', 120),
    ], fn($v) => $v !== null && $v !== '');
  }

  /**
   * Parse and sanitize client_meta JSON/array up to $maxBytes.
   */
  public static function parseClientMeta(mixed $raw, int $maxBytes = 65536): ?array
  {
    $decoded = null;
    if (is_array($raw)) {
      $encoded = json_encode($raw);
      if (is_string($encoded) && strlen($encoded) <= $maxBytes) {
        $decoded = $raw;
      }
    } elseif (is_string($raw)) {
      $trimmed = trim($raw);
      if ($trimmed !== '' && strlen($trimmed) <= $maxBytes) {
        $parsed = json_decode($trimmed, true);
        if (is_array($parsed)) {
          $decoded = $parsed;
        }
      }
    }

    if (!is_array($decoded) || empty($decoded)) {
      return null;
    }

    $sanitized = self::sanitizeArray($decoded);
    return !empty($sanitized) ? $sanitized : null;
  }

  private static function sanitizeArray(array $data, int $depth = 0): array
  {
    if ($depth > 6) {
      return [];
    }

    $out = [];
    foreach ($data as $key => $value) {
      $keyStr = (string) $key;
      if (
        !in_array(strtolower($keyStr), self::SAFE_META_KEYS, true) &&
        preg_match(self::SECRET_META_PATTERN, $keyStr)
      ) {
        continue;
      }

      if (is_array($value)) {
        $nested = self::sanitizeArray($value, $depth + 1);
        if (!empty($nested)) {
          $out[$key] = $nested;
        }
      } elseif (is_string($value)) {
        $out[$key] = Str::limit($value, 2000, '');
      } elseif (is_int($value) || is_float($value) || is_bool($value)) {
        $out[$key] = $value;
      }
    }

    return $out;
  }

  /**
   * Build a concise human-readable device summary (<= 500 chars).
   */
  public static function buildDeviceInfoSummary(
    ?string $rawDeviceInfo,
    array $deviceHeaders,
    ?string $userAgent,
    ?array $clientHeaders = null
  ): ?string {
    $trimmed = trim((string) ($rawDeviceInfo ?? ''));
    if ($trimmed !== '') {
      return Str::limit($trimmed, 500, '');
    }

    $parts = array_filter([
      $deviceHeaders['device_model'] ?? null,
      $deviceHeaders['device_name'] ?? null,
      $deviceHeaders['platform'] ?? null,
      isset($deviceHeaders['app_version']) ? 'v' . $deviceHeaders['app_version'] : null,
      !empty($clientHeaders['ota']) ? 'ota ' . $clientHeaders['ota'] : null,
      !empty($clientHeaders['screen']) ? 'Screen ' . $clientHeaders['screen'] : null,
      $clientHeaders['timezone'] ?? null,
    ]);

    if (!empty($parts)) {
      return Str::limit(implode(' | ', $parts), 500, '');
    }

    return $userAgent ? Str::limit($userAgent, 500, '') : null;
  }

  /**
   * Capture all available server + client telemetry for a request.
   */
  public static function capture(
    Request $request,
    ?AuthAccount $user = null,
    mixed $rawClientMeta = null,
    ?string $rawDeviceInfo = null,
    ?string $explicitPlatform = null
  ): array {
    $ipAddress = self::resolveClientIp($request);
    $rawUa = $request->userAgent();
    $userAgent = is_string($rawUa) && trim($rawUa) !== ''
      ? Str::limit(trim($rawUa), 2000, '')
      : null;

    $deviceHeaders = DeviceSessionService::detailsFromRequest($request);
    $clientHeaders = self::clientHeadersFromRequest($request);

    $platformCandidate = strtolower(trim((string) ($explicitPlatform ?: ($deviceHeaders['platform'] ?? ''))));
    $platform = in_array($platformCandidate, self::PLATFORMS, true) ? $platformCandidate : null;

    if (!$platform && $userAgent) {
      if (str_contains($userAgent, 'CBHYouthApp/')) {
        if (stripos($userAgent, 'iOS') !== false || stripos($userAgent, 'iPhone') !== false || stripos($userAgent, 'iPad') !== false) {
          $platform = 'ios';
        } elseif (stripos($userAgent, 'Android') !== false) {
          $platform = 'android';
        }
      } elseif (str_contains($userAgent, 'Mozilla/') || str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'Safari/')) {
        $platform = 'web';
      }
    }

    $deviceInfo = self::buildDeviceInfoSummary($rawDeviceInfo, $deviceHeaders, $userAgent, $clientHeaders);

    $parsedClient = self::parseClientMeta($rawClientMeta) ?? [];
    if (!empty($clientHeaders)) {
      $parsedClient = array_merge($clientHeaders, $parsedClient);
    }

    $serverMeta = array_filter([
      'ip' => $ipAddress,
      'remote_addr' => $request->server('REMOTE_ADDR'),
      'remote_port' => $request->server('REMOTE_PORT'),
      'cf_connecting_ip' => $request->header('CF-Connecting-IP'),
      'cf_connecting_ipv6' => $request->header('CF-Connecting-IPv6'),
      'true_client_ip' => $request->header('True-Client-IP'),
      'x_forwarded_for' => $request->header('X-Forwarded-For'),
      'x_real_ip' => $request->header('X-Real-IP'),
      'forwarded' => $request->header('Forwarded'),
      'via' => $request->header('Via'),
      'cf_ray' => $request->header('CF-Ray'),
      'cf_ipcountry' => $request->header('CF-IPCountry'),
      'cf_ipcity' => $request->header('CF-IPCity'),
      'cf_ipcontinent' => $request->header('CF-IPContinent'),
      'cf_region' => $request->header('CF-Region'),
      'cf_region_code' => $request->header('CF-Region-Code'),
      'cf_postal_code' => $request->header('CF-Postal-Code'),
      'cf_iplatitude' => $request->header('CF-IPLatitude'),
      'cf_iplongitude' => $request->header('CF-IPLongitude'),
      'cf_timezone' => $request->header('CF-Timezone'),
      'cf_asn' => $request->header('CF-ASN'),
      'cf_visitor' => $request->header('CF-Visitor'),
      'user_agent' => $userAgent,
      'accept_language' => $request->header('Accept-Language'),
      'accept_encoding' => $request->header('Accept-Encoding'),
      'referer' => $request->header('Referer'),
      'origin' => $request->header('Origin'),
      'host' => $request->getHost(),
      'sec_ch_ua' => $request->header('Sec-CH-UA'),
      'sec_ch_ua_mobile' => $request->header('Sec-CH-UA-Mobile'),
      'sec_ch_ua_platform' => $request->header('Sec-CH-UA-Platform'),
      'sec_ch_ua_platform_version' => $request->header('Sec-CH-UA-Platform-Version'),
      'sec_ch_ua_model' => $request->header('Sec-CH-UA-Model'),
      'sec_ch_ua_arch' => $request->header('Sec-CH-UA-Arch'),
      'sec_ch_ua_bitness' => $request->header('Sec-CH-UA-Bitness'),
      'sec_ch_ua_full_version_list' => $request->header('Sec-CH-UA-Full-Version-List'),
      'sec_ch_ua_wow64' => $request->header('Sec-CH-UA-Wow64'),
      'sec_ch_prefers_color_scheme' => $request->header('Sec-CH-Prefers-Color-Scheme'),
      'sec_ch_dpr' => $request->header('Sec-CH-DPR'),
      'sec_ch_viewport_width' => $request->header('Sec-CH-Viewport-Width'),
      'sec_fetch_site' => $request->header('Sec-Fetch-Site'),
      'sec_fetch_mode' => $request->header('Sec-Fetch-Mode'),
      'sec_fetch_dest' => $request->header('Sec-Fetch-Dest'),
      'dnt' => $request->header('DNT'),
      'save_data' => $request->header('Save-Data'),
      'x_requested_with' => $request->header('X-Requested-With'),
      'x_from_frontend' => $request->header('X-From-Frontend'),
      'device_headers' => !empty($deviceHeaders) ? $deviceHeaders : null,
      'client_headers' => !empty($clientHeaders) ? $clientHeaders : null,
      'request' => array_filter([
        'method' => $request->method(),
        'path' => $request->path(),
        'protocol' => $request->server('SERVER_PROTOCOL'),
        'is_secure' => $request->isSecure(),
        'content_length' => $request->header('Content-Length'),
      ], fn($v) => $v !== null && $v !== ''),
    ], fn($v) => $v !== null && $v !== '');

    $authMeta = null;
    if ($user) {
      $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
      $profile = null;
      try {
        $profile = $user->relationLoaded('profile') ? $user->profile : $user->profile()->first();
      } catch (\Throwable $e) {
        $profile = null;
      }

      $authMeta = array_filter([
        'user_id' => $user->id,
        'username' => $user->username,
        'email' => $user->email,
        'role' => $user->role,
        'profile_name' => $profile?->profile_name,
        'class_name' => $profile?->getAttribute('class_name'),
        'token_id' => $token?->id,
        'token_name' => $token?->name,
        'login_method' => $token?->login_method ?? null,
      ], fn($v) => $v !== null && $v !== '');
    }

    $clientMeta = array_filter([
      'auth' => $authMeta,
      'client' => !empty($parsedClient) ? $parsedClient : null,
      'server' => !empty($serverMeta) ? $serverMeta : null,
    ], fn($v) => $v !== null);

    return [
      'ip_address' => $ipAddress ? Str::limit($ipAddress, 45, '') : null,
      'user_agent' => $userAgent,
      'platform' => $platform,
      'device_info' => $deviceInfo,
      'client_meta' => !empty($clientMeta) ? $clientMeta : null,
    ];
  }
}
