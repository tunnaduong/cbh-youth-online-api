<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\OnlineUser;
use App\Models\OnlineRecord;
use App\Models\AuthAccount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OnlineUserController extends Controller
{
  public function track(Request $request)
  {
    // Get real client IP address, handling proxies properly
    $ip = $request->ip();

    // If we get localhost IPs, try to get the real IP from headers
    if (in_array($ip, ['127.0.0.1', '::1', 'localhost'])) {
      $ip = $request->header('X-Forwarded-For')
        ?? $request->header('X-Real-IP')
        ?? $request->header('CF-Connecting-IP')
        ?? $ip;

      // If X-Forwarded-For contains multiple IPs, get the first one
      if (strpos($ip, ',') !== false) {
        $ip = trim(explode(',', $ip)[0]);
      }
    }

    $now = Carbon::now();
    $userId = auth()->check() ? auth()->id() : null;
    $isHidden = $request->boolean('is_hidden', false);
    $userAgent = substr($request->header('User-Agent', ''), 0, 255);

    // Skip nếu không có header xác nhận từ frontend (Vercel, etc.)
    if (!$request->header('X-From-Frontend')) {
      return response()->json(['message' => 'Skipped: not frontend user']);
    }

    // Cleanup trước để tránh duplicate
    OnlineUser::where('last_activity', '<', Carbon::now()->subMinutes(5))->delete();

    // Sử dụng database transaction để đảm bảo atomicity
    return DB::transaction(function () use ($userId, $ip, $userAgent, $isHidden, $now) {
      // Nếu có user ID, nhận diện theo user_id (đăng nhập)
      if ($userId) {
        // Xóa tất cả records cũ của user này trước
        OnlineUser::where('user_id', $userId)->delete();

        // Cũng xóa guest records từ cùng IP (trường hợp user vừa login)
        OnlineUser::where('ip_address', $ip)
          ->whereNull('user_id')
          ->delete();

        // Tạo record mới
        $onlineUser = OnlineUser::create([
          'user_id' => $userId,
          'last_activity' => $now,
          'ip_address' => $ip,
          'user_agent' => $userAgent,
          'is_hidden' => $isHidden,
          'session_id' => session()->getId(),
        ]);

        // Cập nhật last_activity trong bảng cyo_auth_accounts
        AuthAccount::where('id', $userId)->update(['last_activity' => $now]);
      } else {
        // Nếu chưa đăng nhập, xóa tất cả records cũ từ IP + User-Agent trước
        OnlineUser::where('ip_address', $ip)
          ->where('user_agent', $userAgent)
          ->whereNull('user_id')
          ->delete();

        // Tạo record mới
        $onlineUser = OnlineUser::create([
          'user_id' => null,
          'last_activity' => $now,
          'ip_address' => $ip,
          'user_agent' => $userAgent,
          'is_hidden' => $isHidden,
          'session_id' => session()->getId(),
        ]);
      }

      // Cập nhật kỷ lục max online và thống kê lượt truy cập (tổng & hôm nay)
      $this->updateOnlineRecord((int) $onlineUser->id, $now);

      return response()->json(['message' => 'Online user tracked successfully.']);
    });
  }

  public function getStats()
  {
    $users = OnlineUser::where('last_activity', '>=', Carbon::now()->subMinutes(5))->get();

    $registered = $users->whereNotNull('user_id')->where('is_hidden', false)->count();
    $hidden = $users->whereNotNull('user_id')->where('is_hidden', true)->count();
    $guests = $users->whereNull('user_id')->count();
    $total = $users->count();

    // Fallback: If no users are tracked but someone is requesting stats,
    // assume there's at least 1 guest user (the person making the request)
    if ($total === 0) {
      $guests = 1;
      $total = 1;
    }

    return response()->json([
      'total' => $total,
      'registered' => $registered,
      'hidden' => $hidden,
      'guests' => $guests,
    ]);
  }

  /**
   * Get total visits (synced with cyo_online_users.id) and today's visit count.
   */
  public function getVisitStats(?object $onlineRecord = null): array
  {
    if ($onlineRecord === null) {
      $onlineRecord = DB::table('cyo_online_record')->orderBy('id')->first();
    }

    $storedTotal = (int) ($onlineRecord->total_visits ?? 0);
    $maxId = (int) (OnlineUser::max('id') ?? 0);
    $totalVisits = max($storedTotal, $maxId);

    if ($totalVisits === 0) {
      $totalVisits = $this->getAutoIncrementTotal();
    }

    $today = Carbon::today()->toDateString();

    if ($onlineRecord && property_exists($onlineRecord, 'today_date')) {
      $recordDate = $onlineRecord->today_date
        ? substr((string) $onlineRecord->today_date, 0, 10)
        : null;
      $todayVisits = $recordDate === $today
        ? (int) ($onlineRecord->today_visits ?? 0)
        : 0;
    } else {
      // Pre-migration fallback before cyo_online_record has today_* columns
      $todayVisits = (int) OnlineUser::where('last_activity', '>=', Carbon::today())->count();
    }

    return [
      'total_visits' => $totalVisits,
      'today_visits' => $todayVisits,
    ];
  }

  /**
   * Read cyo_online_users AUTO_INCREMENT - 1 on MySQL/MariaDB as a fallback when the table is empty.
   */
  protected function getAutoIncrementTotal(): int
  {
    try {
      if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $tableName = DB::getTablePrefix() . 'cyo_online_users';
        $row = DB::selectOne(
          'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
          [$tableName]
        );
        if ($row && isset($row->AUTO_INCREMENT) && (int) $row->AUTO_INCREMENT > 1) {
          return (int) $row->AUTO_INCREMENT - 1;
        }
      }
    } catch (\Throwable $e) {
      // Ignore on drivers or environments without information_schema access
    }

    return 0;
  }

  public function updateMaxOnline()
  {
    $this->updateOnlineRecord();
  }

  /**
   * Atomically update max_online and (when tracking a visit) total_visits / today_visits.
   */
  public function updateOnlineRecord(?int $onlineUserId = null, ?Carbon $now = null): void
  {
    $now = $now ?? Carbon::now();
    $today = $now->toDateString();
    $total = OnlineUser::where('last_activity', '>=', $now->copy()->subMinutes(5))->count();
    $record = OnlineRecord::orderBy('id')->lockForUpdate()->first();

    if (!$record) {
      $data = [
        'id' => 1,
        'max_online' => $total,
        'recorded_at' => $now,
      ];

      if ($onlineUserId !== null && Schema::hasColumn('cyo_online_record', 'total_visits')) {
        $data['total_visits'] = $onlineUserId;
        $data['today_visits'] = 1;
        $data['today_date'] = $today;
      }

      OnlineRecord::create($data);
      return;
    }

    $updates = [];

    if ($total > (int) $record->max_online) {
      $updates['max_online'] = $total;
      $updates['recorded_at'] = $now;
    }

    if ($onlineUserId !== null && array_key_exists('total_visits', $record->getAttributes())) {
      $storedTotal = (int) ($record->total_visits ?? 0);
      $updates['total_visits'] = $onlineUserId > $storedTotal
        ? $onlineUserId
        : $storedTotal + 1;

      $recordDate = $record->today_date
        ? substr((string) $record->today_date, 0, 10)
        : null;
      $updates['today_visits'] = $recordDate === $today
        ? (int) ($record->today_visits ?? 0) + 1
        : 1;
      $updates['today_date'] = $today;
    }

    if (!empty($updates)) {
      $record->update($updates);
    }
  }

  public function getMaxOnline()
  {
    $record = OnlineRecord::orderBy('id')->first();
    return response()->json($record);
  }
}
