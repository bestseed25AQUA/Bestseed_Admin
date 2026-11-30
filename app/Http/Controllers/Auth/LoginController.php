<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\AdminOtpMail;
use App\Models\AdminLoginOtp;
use Carbon\Carbon;
// use Illuminate\Container\Attributes\Auth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = '/admin';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
        $this->middleware('auth')->only('logout');
    }

    
    /**
     * Second factor, after the password has been accepted.
     *
     * ORDER MATTERS HERE, and getting it wrong was an authentication bypass.
     *
     * By the time this runs, `AuthenticatesUsers` has ALREADY logged the user
     * in and regenerated the session — the only thing that undoes it is the
     * `Auth::logout()` below. This method used to send the OTP email FIRST,
     * with no try/catch. When Gmail refused the credentials the exception
     * escaped, the logout never ran, and the 500 page was served on top of a
     * fully authenticated admin session: deleting "/login" from the address
     * bar landed straight on the dashboard with no OTP.
     *
     * So the session is torn down BEFORE anything that can throw, and the
     * send is wrapped. A failure now ends at the login page with a message,
     * which is the only safe direction to fail in.
     */
    protected function authenticated($request, $user)
    {
        // Not an admin: nothing here applies, and returning null lets the
        // trait redirect as it normally would. Said explicitly because an
        // implicit null return is what this reads like by accident.
        if ($user->is_admin != 1) {
            return null;
        }

        // Second factor switched off (ADMIN_OTP_ENABLED=false). The password
        // alone signs them in, exactly as a non-admin above. Nothing is left
        // half-done: no code is written, no marker is set, and the middleware
        // reads the same flag, so the two cannot disagree.
        if (!config('auth.admin_otp')) {
            return null;
        }

        // Log out FIRST. Everything below can fail, and none of it may leave
        // a usable session behind.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        try {
            // Any earlier code still outstanding is spent.
            AdminLoginOtp::where('user_id', $user->id)
                ->update(['verified' => 1]);

            $otp = rand(100000, 999999);

            AdminLoginOtp::create([
                'user_id'    => $user->id,
                'otp_code'   => $otp,
                'verified'   => 0,
                'expires_at' => Carbon::now()->addMinutes(10),
            ]);

            Mail::to($user->email)->send(new AdminOtpMail($otp));
        } catch (\Throwable $e) {
            // Logged with the reason, because the admin is told only that it
            // failed — "535 Username and Password not accepted" belongs in
            // the log, not on a public page.
            Log::error('Admin OTP email failed', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);

            // No marker is written, so the OTP screen cannot be reached
            // either. Back to the login form, still logged out.
            return redirect()->route('login')->withErrors([
                'email' => 'We could not send your verification code. '
                    . 'Please try again in a moment, or contact support if it continues.',
            ]);
        }

        // Written only once the code is genuinely on its way. This marker is
        // what lets the OTP screen open at all.
        $request->session()->put('admin_2fa_user_id', $user->id);

        return redirect()->route('admin.otp');
    }




}
