<?php

namespace App\Http\Controllers;

use App\Enums\TenantRole;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TenantUserController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->canAdministerTenant(), 403);
        $tenant = $request->user()->tenant()->with([
            'users' => fn ($query) => $query->withCount(['studyMemberships as active_delegations_count' => fn ($query) => $query->where('is_active', true)])->orderBy('name'),
            'userInvitations' => fn ($query) => $query->latest()->limit(50),
        ])->firstOrFail();

        return view('admin.users', compact('tenant'));
    }

    public function update(Request $request, User $user, AuditTrailService $audit): RedirectResponse
    {
        abort_unless($request->user()->canAdministerTenant() && $user->tenant_id === $request->user()->tenant_id, 404);
        abort_if($user->tenant_role === TenantRole::PlatformAdmin && $request->user()->tenant_role !== TenantRole::PlatformAdmin, 403);
        $data = $request->validate([
            'tenant_role' => ['required', Rule::in([TenantRole::TenantAdmin->value, TenantRole::Member->value])],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        if ($user->is($request->user()) && $data['status'] !== 'active') {
            throw ValidationException::withMessages(['status' => 'Nie można dezaktywować własnego aktywnego konta.']);
        }

        DB::transaction(function () use ($request, $user, $data, $audit): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $wasAdmin = $locked->tenant_role === TenantRole::TenantAdmin && $locked->status === 'active';
            $remainsAdmin = $data['tenant_role'] === TenantRole::TenantAdmin->value && $data['status'] === 'active';
            if ($wasAdmin && ! $remainsAdmin) {
                $otherAdminExists = User::query()
                    ->where('tenant_id', $locked->tenant_id)
                    ->whereKeyNot($locked->id)
                    ->where('tenant_role', TenantRole::TenantAdmin->value)
                    ->where('status', 'active')
                    ->exists();
                if (! $otherAdminExists) {
                    throw ValidationException::withMessages(['tenant_role' => 'Nie można wyłączyć ostatniego aktywnego administratora organizacji.']);
                }
            }

            $before = ['tenant_role' => $locked->tenant_role->value, 'status' => $locked->status];
            $locked->update([
                'tenant_role' => $data['tenant_role'],
                'status' => $data['status'],
                'remember_token' => Str::random(60),
            ]);
            if ($data['status'] !== 'active') {
                $locked->studyMemberships()->update(['is_active' => false]);
                DB::table('sessions')->where('user_id', $locked->id)->delete();
            }
            $locked->loadMissing('tenant');
            $audit->record($locked->tenant, null, $request->user(), 'access.user_changed', $locked, [
                'user_uuid' => $locked->uuid,
                'before' => $before,
                'after' => ['tenant_role' => $locked->tenant_role->value, 'status' => $locked->status],
                'sessions_revoked' => $data['status'] !== 'active',
            ], $data['reason'], $request);
        }, 3);

        return back()->with('status', 'Konto użytkownika zostało zaktualizowane.');
    }
}
