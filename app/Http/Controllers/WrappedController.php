<?php

namespace App\Http\Controllers;

use App\Services\WrappedStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Provides annual "CBH Wrapped" statistics for both the whole community and
 * the currently authenticated user (via optional Sanctum authentication).
 */
class WrappedController extends Controller
{
  public function __construct(
    private readonly WrappedStatsService $wrappedStats,
  ) {
  }

  /**
   * GET /v1.0/wrapped?year=YYYY
   */
  public function show(Request $request): JsonResponse
  {
    $defaultYear = WrappedStatsService::activeWrappedYear();
    $maxYear = max($defaultYear, (int) now(WrappedStatsService::TIMEZONE)->year + 1);
    $year = (int) $request->query('year', $defaultYear);
    if ($year < 2024 || $year > $maxYear) {
      $year = $defaultYear;
    }

    $skipCache = $request->boolean('fresh') || app()->environment('testing');
    $user = auth()->user();

    return response()->json(
      $this->wrappedStats->buildPayload($user, $year, $skipCache)
    );
  }
}
