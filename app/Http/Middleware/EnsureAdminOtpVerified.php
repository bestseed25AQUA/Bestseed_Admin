<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * No admin page opens until the OTP has actually been entered.
 *
 * This used to ask the opposite question — "is a 2FA attempt still pending?"
 * — and let the request through whenever the answer was no. That is not the
 * same thing. A session could be authenticated with no pending attempt and no
 * OTP ever entered, which is exactly what a failed OTP email produced: the
 * login had already signed the user in, the send threw before the logout
 * could run, and the dashboard was one URL edit away.
 *
 * So the test is now POSITIVE. A session reaches the panel only if it carries
 * `admin_otp_verified_at`, written in one place — AdminOtpController::verifyOtp
 * — and only after a real code has been matched. Anything else goes back to
 * the login page, however it came to be authenticated.
 *
 * It fails CLOSED: if the marker is missing the session is torn down rather
 * than merely redirected, so a half-made session cannot sit around waiting to
 * be used on a route that someone forgets to guard.
 */
class EnsureAdminOtpVerified
{
    /** Session key proving the second factor was completed. */
    public const VERIFIED_AT = 'admin_otp_verified_at';

    public function handle(Request $request, Closure $next): Response
    {
        // Second factor switched off (ADMIN_OTP_ENABLED=false). Read from the
        // same config as LoginController, so there is no state where one
        // issues no code and the other demands one — which would lock every
        // admin out of the panel entirely.
        if (!config('auth.admin_otp')) {
            return $next($request);
        }

        // Not logged in at all: leave it to the `auth` middleware, which
        // knows how to remember where they were going.
        if (!Auth::check()) {
            return $next($request);
        }

        if ($request->session()->has(self::VERIFIED_AT)) {
            return $next($request);
        }

        // Authenticated but unverified — the state that must never reach a
        // page. Ended here rather than redirected, so it cannot be reused.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'email' => 'Please sign in and enter the verification code sent to your email.',
        ]);
    }
}
