<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserInvitation;
use App\Notifications\UserInvitationNotification;
use App\Services\Audit\AuditTrailService;
use App\Support\ClinicTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantInvitationController extends Controller
{
    public function store(Request $request, AuditTrailService $audit): RedirectResponse
    {
        abort_unless($request->user()->canAdministerTenant(), 403);
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255'],
        ]);
        if (User::query()->where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => 'Konto z tym adresem już istnieje.']);
        }

        $token = Str::random(64);
        $invitation = DB::transaction(function () use ($request, $data, $token, $audit): UserInvitation {
            UserInvitation::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->where('email', $data['email'])
                ->whereNull('accepted_at')
                ->delete();
            $invitation = UserInvitation::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $request->user()->tenant_id,
                'name' => $data['name'],
                'email' => $data['email'],
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(72),
                'invited_by' => $request->user()->id,
            ]);
            $audit->record($request->user()->tenant, null, $request->user(), 'access.user_invited', $invitation, [
                'invitation_uuid' => $invitation->uuid,
                'email' => $invitation->email,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ], 'Tenant user invitation created', $request);

            return $invitation;
        }, 3);

        $url = route('invitations.accept', ['token' => $token]);
        Notification::route('mail', $invitation->email)->notifyNow(new UserInvitationNotification(
            $url,
            $request->user()->tenant->name,
            ClinicTime::show($invitation->expires_at).' ('.ClinicTime::zone().')',
        ));

        return back()
            ->with('status', 'Zaproszenie zostało wysłane. Link jest dodatkowo widoczny tylko teraz.')
            ->with('invitation_url', $url);
    }
}
