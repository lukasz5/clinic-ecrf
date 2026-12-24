<?php

namespace App\Http\Controllers;

use App\Models\ParticipantEvidenceEnvelope;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\ParticipantEvidenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ParticipantEvidenceReviewController extends Controller
{
    public function update(
        Request $request,
        ParticipantEvidenceEnvelope $envelope,
        ClinicalAccessService $access,
        ParticipantEvidenceService $service,
    ): JsonResponse {
        $envelope->loadMissing('subject.study', 'subject.site');
        $ability = $envelope->evidence_type === 'econsent' ? 'consent.manage' : 'data.capture';
        $access->assertSubject($request->user(), $envelope->subject, $ability);
        $data = $request->validate([
            'decision' => ['required', 'in:accepted,rejected'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
        ]);

        return response()->json($service->review(
            $envelope,
            $request->user(),
            $data['decision'],
            $data['reason'],
            $request,
        ));
    }
}
