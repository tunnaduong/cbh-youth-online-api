<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GifController extends Controller
{
    private const DEFAULT_LIMIT = 24;
    private const MAX_LIMIT = 40;

    /**
     * GET /v1.0/gifs/trending
     */
    public function trending(Request $request): JsonResponse
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) $request->query('limit', self::DEFAULT_LIMIT)));
        $offset = max(0, (int) $request->query('offset', 0));
        $lang = $this->resolveLang($request->query('lang'));

        $apiKey = $this->giphyKey();
        if (!$apiKey) {
            return $this->unconfiguredResponse();
        }

        $cacheKey = "giphy:trending:{$lang}:{$limit}:{$offset}";

        try {
            $payload = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($apiKey, $limit, $offset) {
                return $this->fetchGiphy('trending', [
                    'api_key' => $apiKey,
                    'limit' => $limit,
                    'offset' => $offset,
                    'rating' => config('services.giphy.rating', 'pg-13'),
                ]);
            });
        } catch (\Throwable $e) {
            Log::warning('GIPHY trending request failed', ['error' => $e->getMessage()]);
            return response()->json([
                'message' => 'Không thể tải danh sách GIF lúc này.',
                'data' => [],
                'pagination' => ['offset' => $offset, 'count' => 0, 'total_count' => 0],
                'powered_by' => 'giphy',
            ], 502);
        }

        return response()->json($payload);
    }

    /**
     * GET /v1.0/gifs/search?q=...
     */
    public function search(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            return $this->trending($request);
        }

        $limit = max(1, min(self::MAX_LIMIT, (int) $request->query('limit', self::DEFAULT_LIMIT)));
        $offset = max(0, (int) $request->query('offset', 0));
        $lang = $this->resolveLang($request->query('lang'));

        $apiKey = $this->giphyKey();
        if (!$apiKey) {
            return $this->unconfiguredResponse();
        }

        $cacheKey = 'giphy:search:' . sha1(mb_strtolower($query) . "|{$lang}|{$limit}|{$offset}");

        try {
            $payload = Cache::remember($cacheKey, now()->addMinutes(2), function () use ($apiKey, $query, $limit, $offset, $lang) {
                return $this->fetchGiphy('search', [
                    'api_key' => $apiKey,
                    'q' => mb_substr($query, 0, 100),
                    'limit' => $limit,
                    'offset' => $offset,
                    'rating' => config('services.giphy.rating', 'pg-13'),
                    'lang' => $lang,
                ]);
            });
        } catch (\Throwable $e) {
            Log::warning('GIPHY search request failed', ['query' => $query, 'error' => $e->getMessage()]);
            return response()->json([
                'message' => 'Không thể tìm kiếm GIF lúc này.',
                'data' => [],
                'pagination' => ['offset' => $offset, 'count' => 0, 'total_count' => 0],
                'powered_by' => 'giphy',
            ], 502);
        }

        return response()->json($payload);
    }

    private function giphyKey(): ?string
    {
        $key = trim((string) config('services.giphy.key', ''));
        return $key !== '' ? $key : null;
    }

    private function resolveLang($raw): string
    {
        $code = strtolower(trim((string) $raw));
        return in_array($code, ['vi', 'en', 'ru'], true) ? $code : 'vi';
    }

    private function unconfiguredResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Dịch vụ GIF chưa được cấu hình.',
            'code' => 'gif_service_unconfigured',
            'data' => [],
            'pagination' => ['offset' => 0, 'count' => 0, 'total_count' => 0],
            'powered_by' => 'giphy',
        ], 503);
    }

    private function fetchGiphy(string $endpoint, array $params): array
    {
        $baseUrl = rtrim((string) config('services.giphy.base_url', 'https://api.giphy.com/v1/gifs'), '/');
        $response = Http::timeout(8)->acceptJson()->get("{$baseUrl}/{$endpoint}", $params);

        if (!$response->successful()) {
            throw new \RuntimeException('GIPHY responded with status ' . $response->status());
        }

        $body = $response->json();
        $items = is_array($body['data'] ?? null) ? $body['data'] : [];
        $mapped = [];

        foreach ($items as $gif) {
            $images = $gif['images'] ?? [];
            $preview = $images['fixed_height_small'] ?? $images['fixed_height'] ?? $images['downsized'] ?? null;
            $full = $images['downsized_medium'] ?? $images['fixed_height'] ?? $images['downsized'] ?? $images['original'] ?? null;

            $previewUrl = $preview['url'] ?? ($full['url'] ?? null);
            $fullUrl = $full['url'] ?? $previewUrl;
            if (!$previewUrl || !$fullUrl) {
                continue;
            }

            $width = (int) ($preview['width'] ?? $full['width'] ?? 200);
            $height = (int) ($preview['height'] ?? $full['height'] ?? 150);

            $mapped[] = [
                'id' => (string) ($gif['id'] ?? ''),
                'title' => (string) ($gif['title'] ?? ''),
                'preview_url' => $previewUrl,
                'url' => $fullUrl,
                'width' => $width > 0 ? $width : 200,
                'height' => $height > 0 ? $height : 150,
            ];
        }

        $pagination = $body['pagination'] ?? [];

        return [
            'data' => $mapped,
            'pagination' => [
                'offset' => (int) ($pagination['offset'] ?? ($params['offset'] ?? 0)),
                'count' => count($mapped),
                'total_count' => (int) ($pagination['total_count'] ?? count($mapped)),
            ],
            'powered_by' => 'giphy',
        ];
    }
}
