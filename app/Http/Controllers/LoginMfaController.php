<?php

namespace App\Http\Controllers;

use App\Services\Auth\LoginMfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginMfaController extends Controller
{
    public function create(Request $request): View
    {
        abort_unless($request->session()->has('login_mfa_challenge'), 404);

        return view('auth.mfa');
    }

    public function store(Request $request, LoginMfaService $mfa): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $uuid = (string) $request->session()->get('login_mfa_challenge');
        abort_if($uuid === '', 419, 'Sesja potwierdzenia wygasła.');
        $user = $mfa->verify($uuid, $data['code'], $request->ip());
        $request->session()->forget('login_mfa_challenge');
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'))->with('status', 'Logowanie zostało potwierdzone drugim składnikiem.');
    }
}
