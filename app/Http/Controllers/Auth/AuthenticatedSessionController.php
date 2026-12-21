<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
  /**
   * Display the login view.
   */
  public function create(): Response
  {
    return response()->json([
      'canResetPassword' => Route::has('password.request'),
      'status' => session('status'),
    ]);
  }

  /**
   * Handle an incoming authentication request.
   */
  public function store(LoginRequest $request): RedirectResponse
  {
    $request->authenticate();

    $request->session()->regenerate();

    // Get the return URL from query parameter or session, fallback to HOME.
    // Only allow internal relative paths to prevent open redirects.
    $rawReturnUrl = $request->input('continue') ?? session('url.intended', RouteServiceProvider::HOME);
    $returnUrl = (is_string($rawReturnUrl) && str_starts_with($rawReturnUrl, '/') && !preg_match('#^/[/\\\\]#', $rawReturnUrl))
      ? $rawReturnUrl
      : RouteServiceProvider::HOME;

    // Clear the intended URL from session
    session()->forget('url.intended');

    return redirect($returnUrl);
  }

  /**
   * Destroy an authenticated session.
   */
  public function destroy(Request $request): RedirectResponse
  {
    Auth::guard('web')->logout();

    $request->session()->invalidate();

    $request->session()->regenerateToken();

    return redirect('/');
  }
}
