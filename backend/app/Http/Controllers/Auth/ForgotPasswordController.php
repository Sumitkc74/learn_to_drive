<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | Legacy /password/* endpoints, hardened to match the learner flow
    | (Learner\EmailSecurityController): the response never reveals
    | whether an account exists, and suspended accounts get no link.
    | The routes still need throttling (or removal) in routes/web.php.
    |
    */

    public function showLinkRequestForm()
    {
        return view('auth.passwords.email');
    }

    public function sendResetLinkEmail(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        // Resolve the stored form so a differently-cased address still
        // matches its account; unknown addresses keep the normalized
        // form and simply match nothing.
        $email = User::findByEmailInsensitive($data['email'])?->email
            ?? User::normalizeEmail($data['email']);

        try {
            Password::broker()->sendResetLink(['email' => $email, 'is_active' => true]);
        } catch (\Throwable $e) {
            report($e);
        }

        return back()->with('status', __('If an active account matches that email, a password reset link has been sent. Check your inbox and spam folder.'));
    }
}
