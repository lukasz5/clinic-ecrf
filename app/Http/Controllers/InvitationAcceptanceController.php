<?php

namespace App\Http\Controllers;

use App\Enums\TenantRole;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InvitationAcceptanceController extends Controller
{
    public function create(string $token): View
    {
        return view('auth.accept-invitation', ['invitation' => $this->validInvitation($token), 'token' => $token]);
    }

    public function store(Request $request, string $token, AuditTrailService $audit): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'confirmed', Password::min(14)->mixedCase()->numbers()->symbols()],
        ]);

        $user = DB::transaction(function () use ($token, $data, $request, $audit): User {
            $invitation = UserInvitation::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();
            if (! $invitation || $invitation->accepted_at !== null || $invitation->expires_at->isPast()) {
                throw ValidationException::withMessages(['invitation' => 'Zaproszenie wygasło lub zostało już wykorzystane.']);
            }
            if (User::query()->where('email', $invitation->email)->exists()) {
                throw ValidationException::withMessages(['invitation' => 'Konto z tym adresem już istnieje.']);
            }

            $user = User::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $invitation->tenant_id,
                'name' => $invitation->name,
                'email' => $invitation->email,
                'password' => Hash::make($data['password']),
                'tenant_role' => TenantRole::Member,
                'status' => 'active',
                'email_verified_at' => now(),
            ]);
            $invitation->update(['accepted_at' => now()]);
            $invitation->loadMissing('tenant');
            $audit->record($invitation->tenant, null, $user, 'access.invitation_accepted', $user, [
                'invitation_uuid' => $invitation->uuid,
                'user_uuid' => $user->uuid,
            ], 'User accepted tenant invitation and set an individual password', $request);

            return $user;
        }, 3);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('status', 'Konto zostało aktywowane. Administrator może teraz nadać delegację do badania.');
    }

    private function validInvitation(string $token): UserInvitation
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);
        $invitation = UserInvitation::query()->where('token_hash', hash('sha256', $token))->firstOrFail();
        abort_if($invitation->accepted_at !== null || $invitation->expires_at->isPast(), 410, 'Zaproszenie wygasło lub zostało wykorzystane.');

        return $invitation;
    }
}
