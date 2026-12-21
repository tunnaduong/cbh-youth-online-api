<?php

namespace App\Http\Controllers;

use App\Services\SEPayWebhookService;
use App\Services\PointsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class SEPayWebhookController extends Controller
{
  /**
   * Handle webhook from SEPay
   *
   * @param Request $request
   * @return \Illuminate\Http\JsonResponse
   */
  private function hasValidWebhookToken(Request $request): bool
  {
    $expected = trim((string) config('sepay.webhook_token'));
    if ($expected === '') {
      return false;
    }

    $candidates = [];
    $authHeader = (string) $request->header('Authorization', '');
    if (preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', trim($authHeader), $m)) {
      $candidates[] = trim($m[1]);
    }
    if ($request->header('X-Webhook-Token')) {
      $candidates[] = trim((string) $request->header('X-Webhook-Token'));
    }

    foreach ($candidates as $provided) {
      if ($provided !== '' && hash_equals($expected, $provided)) {
        return true;
      }
    }

    return false;
  }

  public function handleWebhook(Request $request)
  {
    try {
      if (trim((string) config('sepay.webhook_token')) === '') {
        Log::error('SEPay webhook rejected: SEPAY_WEBHOOK_TOKEN is not configured');
        return response()->json(['success' => false, 'message' => 'Webhook authentication not configured'], 503);
      }

      if (!$this->hasValidWebhookToken($request)) {
        Log::warning('SEPay webhook rejected: Invalid or missing webhook token', [
          'ip' => $request->ip(),
        ]);
        return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
      }

      $data = $request->all();

      Log::info('SEPay webhook received', [
        'id' => $data['id'] ?? null,
        'transferType' => $data['transferType'] ?? null,
        'transferAmount' => $data['transferAmount'] ?? null,
      ]);

      // Validate required fields
      if (!isset($data['id']) || !isset($data['transferType']) || !isset($data['transferAmount'])) {
        Log::warning('SEPay webhook: Missing required fields', $data);
        return response()->json(['success' => false, 'message' => 'Missing required fields'], 400);
      }

      $sepayId = $data['id'];
      $referenceCode = $data['referenceCode'] ?? null;
      $transferType = $data['transferType']; // 'in' or 'out'
      $transferAmount = $data['transferAmount'];

      // Check for duplicate transaction
      if (SEPayWebhookService::isDuplicateTransaction($sepayId, $referenceCode)) {
        Log::info('SEPay webhook: Duplicate transaction detected', [
          'id' => $sepayId,
          'reference_code' => $referenceCode
        ]);
        return response()->json(['success' => true, 'message' => 'Duplicate transaction'], 200);
      }

      // Process based on transfer type
      if ($transferType === 'in') {
        // Deposit - money coming in
        $success = $this->processDeposit($data);
      } elseif ($transferType === 'out') {
        // Withdrawal - money going out
        $success = $this->processWithdrawal($data);
      } else {
        Log::warning('SEPay webhook: Unknown transfer type', ['type' => $transferType]);
        return response()->json(['success' => false, 'message' => 'Unknown transfer type'], 400);
      }

      if ($success) {
        return response()->json(['success' => true], 201);
      } else {
        return response()->json(['success' => false, 'message' => 'Processing failed'], 500);
      }
    } catch (\Exception $e) {
      Log::error('SEPay webhook error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'data' => $request->all()
      ]);

      return response()->json(['success' => false, 'message' => 'Internal server error'], 500);
    }
  }

  /**
   * Process deposit transaction
   *
   * @param array $data
   * @return bool
   */
  private function processDeposit($data)
  {
    try {
      $content = $data['content'] ?? '';
      $userId = null;
      $code = null;

      // A "GS" code (Gift Shop) means this transfer is paying for a shop
      // order's QR payment method, not a wallet top-up - handle it entirely
      // separately (no points involved) before falling into the MW/wallet
      // parsing below, which would otherwise never match a GS code anyway
      // but exists as its own path for clarity.
      if (preg_match('/GS(\d+)/i', $content, $gsMatches)) {
        return $this->processShopOrderPayment($data, 'GS' . $gsMatches[1]);
      }

      // Try to parse MW pattern first (MW<UserID><Timestamp>)
      // Pattern: MW471732757864 where if length > 10, first part is user ID, last 10 digits are timestamp
      if (preg_match('/MW(\d+)/i', $content, $matches)) {
        $rawId = $matches[1];
        $code = 'MW' . $rawId;

        if (strlen($rawId) > 10) {
          $userId = (int) substr($rawId, 0, -10);
        } else {
          $userId = (int) $rawId;
        }

        Log::info('SEPay webhook: Parsed MW pattern', [
          'raw_id' => $rawId,
          'user_id' => $userId,
          'code' => $code,
        ]);
      } else {
        // Try to parse MW pattern (MW{user_id}{timestamp})
        $code = SEPayWebhookService::parseTransactionCode($content);
        if ($code) {
          // Find user by deposit code
          $userId = SEPayWebhookService::findUserByDepositCode($code);
          if (!$userId) {
            Log::warning('SEPay webhook: User not found for deposit code', ['code' => $code]);
            return false;
          }
        } else {
          Log::warning('SEPay webhook: No transaction code found in content', [
            'content' => $content,
            'id' => $data['id'] ?? null,
          ]);
          return false;
        }
      }

      if (!$userId) {
        Log::warning('SEPay webhook: Could not determine user ID', ['content' => $content]);
        return false;
      }

      // Verify user exists
      $user = \App\Models\AuthAccount::find($userId);
      if (!$user) {
        Log::warning('SEPay webhook: User not found', ['user_id' => $userId]);
        return false;
      }

      // Calculate points (amount - fee)
      $amountVND = $data['transferAmount'] ?? 0;
      $feeVND = 1000; // 1.000 VND fee
      $netAmountVND = max(0, $amountVND - $feeVND);
      $points = PointsService::convertVNDToPoints($netAmountVND);

      if ($points <= 0) {
        Log::warning('SEPay webhook: Amount too small after fee', ['id' => $data['id'] ?? null, 'transferAmount' => $amountVND]);
        return false;
      }

      // Process atomically inside a locked transaction so concurrent webhook retries cannot double-credit.
      $duplicate = DB::transaction(function () use ($userId, $points, $data, $code) {
        $lockedUser = \App\Models\AuthAccount::where('id', $userId)->lockForUpdate()->first();
        if (!$lockedUser) {
          throw new \Exception('User not found during locked deposit processing');
        }

        if (
          \App\Models\PointsTransaction::where('sepay_transaction_id', $data['id'])->lockForUpdate()->exists()
          || (!empty($data['referenceCode']) && \App\Models\PointsTransaction::where('reference_code', $data['referenceCode'])->lockForUpdate()->exists())
        ) {
          return true;
        }

        $pendingDeposit = null;
        if ($code) {
          $pendingDeposit = \App\Models\PendingDeposit::where('deposit_code', $code)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();
        }

        $added = PointsService::addPoints(
          $userId,
          $points,
          'deposit',
          "Nạp tiền qua SEPay: " . number_format($data['transferAmount'] ?? 0) . " VND",
          $pendingDeposit?->id,
          [
            'sepay_transaction_id' => (string) $data['id'],
            'reference_code' => $data['referenceCode'] ?? null,
          ]
        );

        if (!$added) {
          throw new \Exception('Failed to add deposit points');
        }

        if ($pendingDeposit && $pendingDeposit->status === 'pending') {
          $pendingDeposit->update(['status' => 'completed']);
        }

        return false;
      });

      if ($duplicate) {
        Log::info('SEPay webhook: Duplicate deposit prevented inside transaction', ['sepay_id' => $data['id'] ?? null]);
        return true;
      }

      // Send notification to user
      try {
        \App\Services\NotificationService::createSystemNotification(
          $userId,
          'payment_received',
          [
            'title' => 'Nạp tiền thành công',
            'message' => 'Hệ thống đã nhận được ' . number_format($data['transferAmount'] ?? 0) . "đ và cộng {$points} điểm vào ví của bạn.",
            'url' => '/wallet'
          ]
        );
      } catch (\Exception $e) {
        Log::error('SEPay notification error: ' . $e->getMessage());
      }

      Log::info('SEPay webhook: Successfully processed deposit', [
        'user_id' => $userId,
        'points' => $points,
        'amount_vnd' => $amountVND,
        'sepay_id' => $data['id']
      ]);

      return true;
    } catch (\Exception $e) {
      Log::error('SEPay deposit processing error: ' . $e->getMessage(), [
        'data' => $data,
        'trace' => $e->getTraceAsString()
      ]);
      return false;
    }
  }

  /**
   * Process a Gift Shop order's QR payment - confirms an incoming bank
   * transfer that used the "GS<order_id><timestamp>" payment_code
   * ShopController::storeOrder generated as the transfer content, the same
   * way processDeposit confirms an "MW<user_id><timestamp>" wallet top-up.
   *
   * @param array $data
   * @param string $paymentCode e.g. "GS4212345678901"
   * @return bool
   */
  private function processShopOrderPayment($data, $paymentCode)
  {
    try {
      $transferAmount = (int) ($data['transferAmount'] ?? 0);
      $sepayId = isset($data['id']) ? (string) $data['id'] : null;

      $result = DB::transaction(function () use ($paymentCode, $transferAmount, $sepayId) {
        $hasSepayColumn = \Illuminate\Support\Facades\Schema::hasColumn('cyo_shop_orders', 'sepay_transaction_id');

        if ($hasSepayColumn && $sepayId && \App\Models\ShopOrder::where('sepay_transaction_id', $sepayId)->lockForUpdate()->exists()) {
          return ['status' => 'already_paid', 'order' => null];
        }

        $order = \App\Models\ShopOrder::where('payment_code', $paymentCode)
          ->where('payment_method', 'qr')
          ->lockForUpdate()
          ->first();

        if (!$order) {
          return ['status' => 'not_found', 'order' => null];
        }

        if ($order->payment_status === 'paid') {
          return ['status' => 'already_paid', 'order' => $order];
        }

        if ($transferAmount < $order->total_amount) {
          return ['status' => 'low_amount', 'order' => $order];
        }

        $updates = [
          'payment_status' => 'paid',
          'status' => 'processing',
          'paid_at' => now(),
        ];
        if ($hasSepayColumn && $sepayId) {
          $updates['sepay_transaction_id'] = $sepayId;
        }
        $order->update($updates);

        return ['status' => 'paid', 'order' => $order];
      });

      $order = $result['order'];
      if ($result['status'] === 'not_found') {
        Log::warning('SEPay webhook: No shop order found for payment code', ['code' => $paymentCode]);
        return false;
      }

      if ($result['status'] === 'already_paid') {
        Log::info('SEPay webhook: Shop order already paid', ['order_id' => $order?->id, 'sepay_id' => $sepayId]);
        return true;
      }

      if ($result['status'] === 'low_amount') {
        Log::warning('SEPay webhook: Shop order transfer amount too low', [
          'order_id' => $order->id,
          'expected' => $order->total_amount,
          'received' => $transferAmount,
        ]);
        return false;
      }

      try {
        \App\Services\NotificationService::createSystemNotification(
          $order->user_id,
          'payment_received',
          [
            'title' => 'Thanh toán đơn hàng thành công',
            'message' => "Đơn hàng Giftshop #{$order->id} đã được thanh toán và đang được xử lý.",
            'url' => '/giftshop/orders/' . $order->id,
          ]
        );
      } catch (\Exception $e) {
        Log::error('SEPay shop order notification error: ' . $e->getMessage());
      }

      Log::info('SEPay webhook: Successfully processed shop order payment', [
        'order_id' => $order->id,
        'amount_vnd' => $transferAmount,
        'sepay_id' => $data['id'] ?? null,
      ]);

      return true;
    } catch (\Exception $e) {
      Log::error('SEPay shop order payment processing error: ' . $e->getMessage(), [
        'data' => $data,
        'trace' => $e->getTraceAsString(),
      ]);
      return false;
    }
  }

  /**
   * Process withdrawal transaction
   *
   * @param array $data
   * @return bool
   */
  private function processWithdrawal($data)
  {
    try {
      $code = SEPayWebhookService::parseTransactionCode($data['content'] ?? '');
      if (!$code) {
        Log::warning('SEPay webhook: No transaction code found', $data);
        return false;
      }

      // Find withdrawal request
      $withdrawalRequest = \App\Models\WithdrawalRequest::where('status', 'approved')
        ->whereRaw("CAST(id AS CHAR) = ?", [$code])
        ->first();

      if (!$withdrawalRequest) {
        Log::warning('SEPay webhook: Withdrawal request not found', ['code' => $code]);
        return false;
      }

      // Update withdrawal request status
      $withdrawalRequest->update(['status' => 'completed']);

      // Create transaction record for tracking
      \App\Models\PointsTransaction::create([
        'user_id' => $withdrawalRequest->user_id,
        'type' => 'withdrawal',
        'amount' => -($withdrawalRequest->amount + 10), // Include fee
        'sepay_transaction_id' => $data['id'],
        'reference_code' => $data['referenceCode'] ?? null,
        'status' => 'completed',
        'description' => "Rút tiền qua SEPay: " . number_format(PointsService::convertPointsToVND($withdrawalRequest->amount)) . " VND",
        'related_id' => $withdrawalRequest->id,
      ]);

      return true;
    } catch (\Exception $e) {
      Log::error('SEPay withdrawal processing error: ' . $e->getMessage(), $data);
      return false;
    }
  }
}

