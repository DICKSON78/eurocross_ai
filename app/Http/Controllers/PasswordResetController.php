<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordResetController extends Controller
{
    private const NEUTRAL_LINK_STATUS = 'If an account exists for that email, we have sent a password reset link.';

    public function showRequestForm(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Send a reset link without revealing whether the email has an account.
     */
    public function sendResetLink(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = $this->findUserByEmail($data['email']);

        if ($user instanceof User) {
            Password::sendResetLink(['email' => $user->email]);
        }

        return back()->with('status', self::NEUTRAL_LINK_STATUS);
    }

    public function showResetForm(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->string('email')->toString(),
        ]);
    }

    public function reset(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $this->findUserByEmail($data['email']);

        $status = Password::reset(
            [
                'email' => $user instanceof User ? $user->email : $data['email'],
                'password' => $data['password'],
                'password_confirmation' => $request->input('password_confirmation'),
                'token' => $data['token'],
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()
                ->withErrors(['email' => 'This password reset link is invalid or has expired. Please request a new one.'])
                ->onlyInput('email');
        }

        return redirect()->route('login')->with('status', 'Your password has been reset. You can now sign in.');
    }

    private function findUserByEmail(string $email): ?User
    {
        return User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }
}
