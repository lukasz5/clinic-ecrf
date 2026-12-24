<?php

namespace App\Http\Controllers;

use App\Enums\StudyRole;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudyMembershipController extends Controller
{
    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        AuditTrailService $audit,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $data = $this->validated($request, $study);
        $user = User::query()->whereKey($data['user_id'])->where('tenant_id', $study->tenant_id)->where('status', 'active')->firstOrFail();
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['user_id' => 'Nie można samodzielnie nadać sobie nowej delegacji.']);
        }
        $siteId = $data['study_site_id'] ?? null;
        DB::transaction(function () use ($request, $study, $data, $user, $audit, $siteId, $access): void {
            $study = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $access->assertStudy($request->user(), $study, 'study.manage');
            $duplicate = StudyMembership::query()
                ->where('study_id', $study->id)
                ->where('user_id', $user->id)
                ->when($siteId === null, fn ($query) => $query->whereNull('study_site_id'), fn ($query) => $query->where('study_site_id', $siteId))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['user_id' => 'Użytkownik ma już delegację w tym zakresie.']);
            }
            $trained = $request->boolean('training_confirmed');
            $membership = $study->memberships()->create([
                'user_id' => $user->id,
                'study_site_id' => $siteId,
                'role' => $data['role'],
                'is_active' => true,
                'training_confirmed_at' => $trained ? now() : null,
                'training_confirmed_by' => $trained ? $request->user()->id : null,
                'training_expires_at' => $trained ? ($data['training_expires_at'] ?? null) : null,
                'last_access_reviewed_at' => now(),
                'access_review_due_at' => now()->addYear(),
            ]);
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'access.delegation_created', $membership, [
                'user_uuid' => $user->uuid,
                'role' => $membership->role->value,
                'study_site_id' => $membership->study_site_id,
                'training_confirmed' => $trained,
                'training_expires_at' => $membership->training_expires_at?->toIso8601String(),
            ], 'Study delegation assigned', $request);
        }, 3);

        return back()->with('status', 'Delegacja została nadana.');
    }

    public function update(
        Request $request,
        StudyMembership $membership,
        ClinicalAccessService $access,
        AuditTrailService $audit,
    ): RedirectResponse {
        $membership->loadMissing('study.tenant', 'user');
        $access->assertStudy($request->user(), $membership->study, 'study.manage');
        if ($membership->user_id === $request->user()->id) {
            throw ValidationException::withMessages(['membership' => 'Zmiana własnej delegacji wymaga innego uprawnionego administratora.']);
        }
        $data = $this->validated($request, $membership->study, false);

        DB::transaction(function () use ($request, $membership, $data, $audit, $access): void {
            $study = Study::query()->whereKey($membership->study_id)->lockForUpdate()->firstOrFail();
            $access->assertStudy($request->user(), $study, 'study.manage');
            $locked = StudyMembership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('study.tenant', 'user');
            $siteId = $data['study_site_id'] ?? null;
            $duplicate = StudyMembership::query()
                ->where('study_id', $locked->study_id)
                ->where('user_id', $locked->user_id)
                ->whereKeyNot($locked->id)
                ->when($siteId === null, fn ($query) => $query->whereNull('study_site_id'), fn ($query) => $query->where('study_site_id', $siteId))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['study_site_id' => 'Istnieje już delegacja użytkownika w tym zakresie.']);
            }

            $isActive = $request->exists('is_active') ? $request->boolean('is_active') : $locked->is_active;
            $this->guardLastSponsorAdministrator($locked, $data['role'], $siteId, $isActive);
            $wasTrainingCurrent = $locked->hasCurrentTraining();
            $trained = $request->exists('training_confirmed')
                ? $request->boolean('training_confirmed')
                : $wasTrainingCurrent;
            $scopeChanged = $locked->role->value !== $data['role']
                || $locked->study_site_id !== $siteId
                || $locked->is_active !== $isActive;
            $before = [
                'role' => $locked->role->value,
                'study_site_id' => $locked->study_site_id,
                'is_active' => $locked->is_active,
                'training_confirmed_at' => $locked->training_confirmed_at?->toIso8601String(),
                'training_expires_at' => $locked->training_expires_at?->toIso8601String(),
            ];
            $locked->update([
                'role' => $data['role'],
                'study_site_id' => $siteId,
                'is_active' => $isActive,
                'training_confirmed_at' => $trained ? ($wasTrainingCurrent ? $locked->training_confirmed_at : now()) : null,
                'training_confirmed_by' => $trained ? $request->user()->id : null,
                'training_expires_at' => $trained ? ($data['training_expires_at'] ?? null) : null,
                'last_access_reviewed_at' => $scopeChanged ? null : $locked->last_access_reviewed_at,
                'access_review_due_at' => $scopeChanged && $isActive ? now() : $locked->access_review_due_at,
            ]);
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'access.delegation_changed', $locked, [
                'user_uuid' => $locked->user->uuid,
                'before' => $before,
                'after' => [
                    'role' => $locked->role->value,
                    'study_site_id' => $locked->study_site_id,
                    'is_active' => $locked->is_active,
                    'training_confirmed_at' => $locked->training_confirmed_at?->toIso8601String(),
                    'training_expires_at' => $locked->training_expires_at?->toIso8601String(),
                ],
            ], 'Study delegation or training status changed', $request);
        }, 3);

        return back()->with('status', 'Delegacja została zaktualizowana.');
    }

    private function validated(Request $request, Study $study, bool $includeUser = true): array
    {
        $rules = [
            'role' => ['required', Rule::enum(StudyRole::class)],
            'study_site_id' => ['nullable', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $study->id)],
            'training_confirmed' => ['sometimes', 'boolean'],
            'training_expires_at' => ['nullable', 'date', 'after:today'],
            'is_active' => ['sometimes', 'boolean'],
        ];
        if ($includeUser) {
            $rules['user_id'] = ['required', 'integer', Rule::exists('users', 'id')->where('tenant_id', $study->tenant_id)->where('status', 'active')];
        }

        return $request->validate($rules);
    }

    private function guardLastSponsorAdministrator(StudyMembership $membership, string $newRole, ?int $newSiteId, bool $isActive): void
    {
        $wasGlobalSponsorAdmin = $membership->study_site_id === null && $membership->role === StudyRole::SponsorAdmin && $membership->is_active;
        $remainsGlobalSponsorAdmin = $newSiteId === null && $newRole === StudyRole::SponsorAdmin->value && $isActive;
        if (! $wasGlobalSponsorAdmin || $remainsGlobalSponsorAdmin) {
            return;
        }

        $otherExists = StudyMembership::query()
            ->where('study_id', $membership->study_id)
            ->whereKeyNot($membership->id)
            ->whereNull('study_site_id')
            ->where('role', StudyRole::SponsorAdmin->value)
            ->where('is_active', true)
            ->exists();
        if (! $otherExists) {
            throw ValidationException::withMessages(['role' => 'Nie można wyłączyć ostatniego administratora sponsora z zakresem całego badania.']);
        }
    }
}
