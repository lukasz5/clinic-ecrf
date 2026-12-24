<?php

namespace App\Http\Controllers;

use App\Services\Auth\LoginMfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request, LoginMfaService $mfa): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'Nieprawidłowy adres e-mail lub hasło.'])->onlyInput('email');
        }

        $request->session()->regenerate();
        if ($request->user()->status !== 'active' || $request->user()->tenant?->status !== 'active') {
            Auth::logout();
            $request->session()->invalidate();

            return back()->withErrors(['email' => 'Konto lub organizacja są nieaktywne.']);
        }

        $user = $request->user();
        if ((bool) config('clinic.auth.mfa_required')) {
            Auth::logout();
            $request->session()->regenerate();
            $challenge = $mfa->issue($user, $request->ip());
            $request->session()->put('login_mfa_challenge', $challenge->uuid);

            return redirect()->route('mfa.challenge');
        }

        $user->update(['last_login_at' => now()]);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
