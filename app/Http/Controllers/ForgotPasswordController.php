<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Notifications\ResetPassword;
use App\Services\TwoFactorService;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;

/**
 * Handles the logic for password reset requests.
 */
class ForgotPasswordController extends Controller
{
  /**
   * Send a password reset link to the user.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function sendResetLinkResponse(Request $request)
  {
    // Validate the email input
    $validator = Validator::make($request->all(), [
      'email' => 'required|email',
    ]);

    if ($validator->fails()) {
      return response()->json([
        'status' => 'error',
        'errors' => $validator->errors()
      ], 422); // Unprocessable Entity
    }

    // Find the user to get the email
    $user = \App\Models\User::where('email', $request->email)->first();

    if ($user) {
      // Generate the reset token
      $token = Password::broker()->createToken($user);

      // Send the reset password email using notification
      $user->notify(new ResetPassword($token, $user->email));
    }

    // Always return the same response so callers cannot enumerate registered emails.
    return response()->json([
      'status' => 'success',
      'message' => 'Nếu email tồn tại trong hệ thống, liên kết đặt lại mật khẩu đã được gửi.',
    ]);
  }

  /**
   * Reset the user's password.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function reset(Request $request)
  {
    // Validate the request
    $validator = Validator::make($request->all(), [
      'email' => 'required|email',
      'password' => 'required|confirmed|min:6',
      'token' => 'required',
    ]);

    if ($validator->fails()) {
      return response()->json([
        'status' => 'error',
        'errors' => $validator->errors()
      ], 422); // Unprocessable Entity
    }

    // Find the user by email
    $user = \App\Models\User::where('email', $request->email)->first();

    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Liên kết hoặc mã đặt lại mật khẩu không hợp lệ.'], 422);
    }

    // Reset the password
    $response = Password::reset(
      $request->only('email', 'password', 'password_confirmation', 'token'),
      function ($user, $password) {
        $user->password = bcrypt($password);
        $user->save();

        // Revoke every existing API token and push token so sessions opened
        // with the old password cannot stay active.
        if (method_exists($user, 'tokens')) {
          $user->tokens()->delete();
        }
        \App\Models\ExpoPushToken::deactivateForUser((int) $user->id);
        \App\Models\NotificationSubscription::removeForUser((int) $user->id);

        // Same as changing the password while signed in: remembered devices
        // have to pass the two-factor challenge again.
        TwoFactorService::forgetTrustedDevices($user->id);
        // A passkey logs in without the password: whoever knew the old one could
        // have left a passkey behind, so they go too (the owner can add theirs again).
        \App\Models\Passkey::where('user_id', $user->id)->delete();
      }
    );

    // Check for success or failure
    if ($response == Password::PASSWORD_RESET) {
      return response()->json(['status' => 'success', 'message' => 'Mật khẩu đã được reset thành công.']);
    }

    return response()->json(['status' => 'error', 'message' => 'Không thể reset mật khẩu.'], 500); // Internal Server Error
  }
}
