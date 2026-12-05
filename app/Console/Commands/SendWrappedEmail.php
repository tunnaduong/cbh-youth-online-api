<?php

namespace App\Console\Commands;

use App\Mail\WrappedSummaryMail;
use App\Models\AuthAccount;
use App\Models\NotificationSettings;
use App\Services\WrappedStatsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;

class SendWrappedEmail extends Command
{
  protected $signature = 'wrapped:send-email
    {--year= : Wrapped year (defaults to active year)}
    {--user= : Send only to one account ID or username}
    {--test-to= : Send a single preview email to this email address (using --user or the top active account)}
    {--only-marketing : Only send to accounts with notify_email_marketing=true}
    {--limit= : Maximum number of recipients to queue}
    {--daily-limit=450 : Max emails scheduled per 24h window to stay safely under Gmail 500/day SMTP quota}
    {--delay-seconds=3 : Delay in seconds between each queued email}
    {--sync : Send synchronously instead of queueing}
    {--force : Ignore previously sent log file and resend}
    {--dry-run : Preview eligible recipients and batch schedule without sending}';

  protected $description = 'Send personalized CBH Wrapped year-in-review summary emails to members';

  public function handle(WrappedStatsService $wrappedStats): int
  {
    $year = max(2024, (int) ($this->option('year') ?: WrappedStatsService::activeWrappedYear()));
    $dailyLimit = max(1, (int) $this->option('daily-limit'));
    $delaySeconds = max(0, (int) $this->option('delay-seconds'));
    $dryRun = (bool) $this->option('dry-run');
    $sync = (bool) $this->option('sync');
    $force = (bool) $this->option('force');
    $onlyMarketing = (bool) $this->option('only-marketing');
    $testTo = $this->option('test-to') ? trim((string) $this->option('test-to')) : null;
    $userFilter = $this->option('user') ? trim((string) $this->option('user')) : null;

    $this->info("Đang tổng hợp dữ liệu cộng đồng CBH Wrapped {$year}...");
    $community = $wrappedStats->communityStats($year, true);
    $examCountdown = $wrappedStats->examCountdown($year);

    if ($testTo !== null) {
      if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
        $this->error("Email --test-to không hợp lệ: {$testTo}");
        return self::FAILURE;
      }

      $sampleAccount = $this->findSampleAccount($userFilter);
      if (!$sampleAccount) {
        $this->error('Không tìm thấy tài khoản mẫu để tạo preview.');
        return self::FAILURE;
      }

      $personal = $wrappedStats->personalStats($sampleAccount, $year, true);
      $mailable = new WrappedSummaryMail($sampleAccount, $year, $personal, $community, $examCountdown);

      if ($dryRun) {
        $this->info("[DRY-RUN] Preview cho {$testTo} (dùng dữ liệu của @{$sampleAccount->username}).");
        return self::SUCCESS;
      }

      if ($sync) {
        Mail::to($testTo)->send($mailable);
        $this->info("Đã gửi email preview tới {$testTo} (dữ liệu của @{$sampleAccount->username}).");
      } else {
        Mail::to($testTo)->queue($mailable);
        $this->info("Đã đưa email preview vào hàng đợi tới {$testTo} (dữ liệu của @{$sampleAccount->username}).");
      }

      return self::SUCCESS;
    }

    $ledgerPath = storage_path("app/wrapped_email_sent_{$year}.json");
    $sentMap = (!$force && File::exists($ledgerPath))
      ? (json_decode(File::get($ledgerPath), true) ?: [])
      : [];

    $query = AuthAccount::query()
      ->with('profile')
      ->where('is_ai', false)
      ->whereNull('banned_at')
      ->whereNotNull('email')
      ->where('email', '!=', '')
      ->where('email', 'not like', '%@tunnaduong.com');

    if ($userFilter !== null) {
      $query->where(function ($q) use ($userFilter) {
        if (ctype_digit($userFilter)) {
          $q->where('id', (int) $userFilter)->orWhere('username', $userFilter);
        } else {
          $q->where('username', $userFilter);
        }
      });
    } elseif ($onlyMarketing) {
      $query->whereIn(
        'id',
        NotificationSettings::query()
          ->where('notify_email_marketing', true)
          ->select('user_id')
      );
    } else {
      $query->whereNotIn(
        'id',
        NotificationSettings::query()
          ->where('notify_email_marketing', false)
          ->select('user_id')
      );
    }

    $query->orderByRaw('last_activity IS NULL ASC')
      ->orderByDesc('last_activity')
      ->orderByDesc('points')
      ->orderBy('id');

    $accounts = $query->get();

    $seenEmails = [];
    $eligible = [];
    $skippedInvalid = 0;
    $skippedDuplicate = 0;
    $skippedSent = 0;

    foreach ($accounts as $account) {
      $email = strtolower(trim((string) $account->email));
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $skippedInvalid++;
        continue;
      }

      if (isset($seenEmails[$email])) {
        $skippedDuplicate++;
        continue;
      }
      $seenEmails[$email] = true;

      if (!$force && isset($sentMap[(string) $account->id])) {
        $skippedSent++;
        continue;
      }

      $eligible[] = ['account' => $account, 'email' => $email];
    }

    if ($this->option('limit')) {
      $eligible = array_slice($eligible, 0, max(1, (int) $this->option('limit')));
    }

    $total = count($eligible);
    if ($total === 0) {
      $this->info("Không có tài khoản hợp lệ nào cần gửi (đã bỏ qua: {$skippedInvalid} email lỗi, {$skippedDuplicate} trùng, {$skippedSent} đã gửi).");
      return self::SUCCESS;
    }

    $batchCounts = [];
    $queued = 0;

    foreach ($eligible as $idx => $entry) {
      /** @var AuthAccount $account */
      $account = $entry['account'];
      $email = $entry['email'];

      $batch = intdiv($idx, $dailyLimit);
      $posInBatch = $idx % $dailyLimit;
      $sendAt = now()->addHours($batch * 25)->addSeconds($posInBatch * $delaySeconds);

      $batchCounts[$batch] = ($batchCounts[$batch] ?? 0) + 1;

      if ($dryRun) {
        if ($idx < 10) {
          $this->line("[DRY-RUN][Batch " . ($batch + 1) . " @ {$sendAt->format('Y-m-d H:i:s')}] @{$account->username} <{$email}>");
        }
        $queued++;
        continue;
      }

      $personal = $wrappedStats->personalStats($account, $year, true);
      $mailable = new WrappedSummaryMail($account, $year, $personal, $community, $examCountdown);

      if ($sync) {
        Mail::to($email)->send($mailable);
      } else {
        Mail::to($email)->later($sendAt, $mailable);
      }

      $sentMap[(string) $account->id] = [
        'email' => $email,
        'scheduled_at' => $sendAt->toIso8601String(),
      ];
      $queued++;

      if ($queued % 50 === 0) {
        File::ensureDirectoryExists(dirname($ledgerPath));
        File::put($ledgerPath, json_encode($sentMap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->line("Đã xử lý {$queued}/{$total}...");
      }
    }

    if (!$dryRun) {
      File::ensureDirectoryExists(dirname($ledgerPath));
      File::put($ledgerPath, json_encode($sentMap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    $actionWord = $dryRun ? '[DRY-RUN] Sẽ gửi' : ($sync ? 'Đã gửi ngay' : 'Đã đưa vào hàng đợi');
    $this->info("{$actionWord} {$queued} email CBH Wrapped {$year} (bỏ qua: {$skippedInvalid} lỗi, {$skippedDuplicate} trùng, {$skippedSent} đã gửi trước đó).");
    foreach ($batchCounts as $b => $cnt) {
      $startLabel = $b === 0 ? 'ngay lập tức' : 'sau +' . ($b * 25) . ' giờ';
      $this->line(" - Đợt " . ($b + 1) . ": {$cnt} email ({$startLabel}, giãn cách {$delaySeconds}s/mail)");
    }

    return self::SUCCESS;
  }

  private function findSampleAccount(?string $userFilter): ?AuthAccount
  {
    $query = AuthAccount::query()->with('profile')->where('is_ai', false);

    if ($userFilter !== null) {
      $query->where(function ($q) use ($userFilter) {
        if (ctype_digit($userFilter)) {
          $q->where('id', (int) $userFilter)->orWhere('username', $userFilter);
        } else {
          $q->where('username', $userFilter);
        }
      });

      return $query->first();
    }

    return $query->orderByDesc('points')->first();
  }
}
