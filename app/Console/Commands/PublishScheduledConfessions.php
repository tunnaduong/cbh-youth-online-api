<?php

namespace App\Console\Commands;

use App\Models\Confession;
use App\Services\FacebookPageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Publishes due scheduled confessions to the CBH Youth Online Facebook Page.
 * Runs every minute from App\Console\Kernel.
 */
class PublishScheduledConfessions extends Command
{
  protected $signature = 'confessions:publish-scheduled';

  protected $description = 'Tự động đăng các confession đã đến lịch lên fanpage Facebook';

  public function handle(FacebookPageService $facebook): int
  {
    $dueIds = Confession::where('status', 'scheduled')
      ->whereNotNull('scheduled_at')
      ->where('scheduled_at', '<=', now())
      ->where('publish_attempts', '<', 3)
      ->orderBy('scheduled_at')
      ->orderBy('id')
      ->limit(10)
      ->pluck('id');

    if ($dueIds->isEmpty()) {
      return self::SUCCESS;
    }

    if (!$facebook->isConfigured()) {
      Log::warning('Scheduled confessions due but Facebook Page credentials are not configured', [
        'count' => $dueIds->count(),
      ]);
      return self::SUCCESS;
    }

    foreach ($dueIds as $id) {
      $confession = DB::transaction(function () use ($id) {
        $row = Confession::lockForUpdate()->find($id);
        if (!$row || $row->status !== 'scheduled' || !$row->scheduled_at || $row->scheduled_at->isFuture()) {
          return null;
        }
        if (!$row->cfs_number) {
          $row->cfs_number = Confession::nextCfsNumber();
          $row->save();
        }
        return $row;
      });

      if (!$confession) {
        continue;
      }

      try {
        $result = $facebook->publishConfession($confession);
        $confession->update([
          'status' => 'posted',
          'facebook_post_id' => $result['post_id'],
          'facebook_post_url' => $result['post_url'],
          'posted_at' => now(),
          'publish_error' => null,
        ]);

        Log::info('Scheduled confession published to Facebook Page', [
          'confession_id' => $confession->id,
          'cfs_number' => $confession->cfs_number,
          'facebook_post_id' => $result['post_id'],
        ]);
      } catch (\Throwable $e) {
        $confession->update([
          'publish_attempts' => ($confession->publish_attempts ?? 0) + 1,
          'publish_error' => mb_substr($e->getMessage(), 0, 2000),
        ]);

        Log::error('Failed to publish scheduled confession to Facebook Page', [
          'confession_id' => $confession->id,
          'attempts' => $confession->publish_attempts,
          'error' => $e->getMessage(),
        ]);
      }
    }

    return self::SUCCESS;
  }
}
