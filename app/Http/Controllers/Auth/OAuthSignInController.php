<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\User;
use App\Team\Application\RedeemEmailCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Browser sign-in for OAuth, with the same emailed code as the CLI and the dashboard.
 */
class OAuthSignInController extends Controller
{
    private const EMAIL = 'oauth.sign_in_email';

    public function sendCode(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        $email = $request->string('email')->trim()->lower()->value();

        Mail::to($email)->send(new LoginCodeMail(LoginCode::issue($email)));
        $request->session()->put(self::EMAIL, $email);

        return redirect()->route('oauth.login.code');
    }

    public function askForCode(Request $request): View|RedirectResponse
    {
        $email = $request->session()->get(self::EMAIL);

        return $email === null ? redirect()->route('oauth.login') : view('oauth.code', ['email' => $email]);
    }

    public function signIn(Request $request, RedeemEmailCode $redeemEmailCode): RedirectResponse
    {
        $email = $request->session()->get(self::EMAIL);

        if ($email === null) {
            return redirect()->route('oauth.login');
        }

        $request->validate(['code' => ['required', 'string', 'digits:6']]);

        $userId = $redeemEmailCode->redeem($email, $request->input('code'), fn (User $user) => $user->id);

        if ($userId === null) {
            throw ValidationException::withMessages(['code' => 'That code is not valid or has expired.']);
        }

        // Also replaces the session id, so one planted before the sign-in is worthless.
        Auth::guard('oauth-web')->loginUsingId($userId);
        $request->session()->forget(self::EMAIL);

        return redirect()->intended();
    }

    /**
     * Signs out of OAuth only (Passport's own prompt=login drops the whole session, and the dashboard's with it)
     * and reopens the consent page, which now asks to sign in.
     */
    public function switchAccount(Request $request): RedirectResponse
    {
        Auth::guard('oauth-web')->logoutCurrentDevice();

        return redirect()->to($request->session()->previousUrl() ?? route('oauth.login'));
    }
}
