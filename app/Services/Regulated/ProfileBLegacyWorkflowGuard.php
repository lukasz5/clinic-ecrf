<?php

namespace App\Services\Regulated;

use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use Illuminate\Validation\ValidationException;

final class ProfileBLegacyWorkflowGuard
{
    public function assertWriteAllowed(Study $study, string $replacement): void
    {
        $profile = RegulatedStudyProfile::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->latest('version')
            ->first();

        if ($profile && in_array($profile->profile_code, ['B', 'MIXED'], true)) {
            throw ValidationException::withMessages([
                'legacy_workflow' => "Ten zapis legacy jest wyłączony dla aktywnego profilu {$profile->profile_code}; użyj {$replacement}.",
            ]);
        }
    }
}
