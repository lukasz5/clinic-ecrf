<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Models\StudyUnlockRequest;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyLifecycleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StudyLifecycleController extends Controller
{
    public function suspend(Request $request, Study $study, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $data = $this->credentials($request);
        $service->suspend($study, $request->user(), $data['password'], $data['reason'], $request);

        return back()->with('status', 'Badanie zostało wstrzymane; zbieranie nowych danych jest zablokowane.');
    }

    public function resume(Request $request, Study $study, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $data = $this->credentials($request);
        $service->resume($study, $request->user(), $data['password'], $data['reason'], $request);

        return back()->with('status', 'Badanie zostało wznowione.');
    }

    public function lockDatabase(Request $request, Study $study, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $data = $this->credentials($request);
        $service->lockDatabase($study, $request->user(), $data['password'], $data['reason'], $request);

        return back()->with('status', 'Baza badania została formalnie zablokowana.');
    }

    public function requestUnlock(Request $request, Study $study, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $data = $this->credentials($request);
        $service->requestUnlock($study, $request->user(), $data['password'], $data['reason'], $request);

        return back()->with('status', 'Wniosek o odblokowanie bazy badania oczekuje na niezależną decyzję.');
    }

    public function approveUnlock(Request $request, StudyUnlockRequest $unlockRequest, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $unlockRequest->loadMissing('study');
        $access->assertStudy($request->user(), $unlockRequest->study, 'data.lock');
        $data = $this->credentials($request);
        $service->decideUnlock($unlockRequest, $request->user(), $data['password'], $data['reason'], true, $request);

        return back()->with('status', 'Odblokowanie bazy zostało zatwierdzone. Badanie pozostaje wstrzymane do czasu kontrolowanego wznowienia.');
    }

    public function rejectUnlock(Request $request, StudyUnlockRequest $unlockRequest, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $unlockRequest->loadMissing('study');
        $access->assertStudy($request->user(), $unlockRequest->study, 'data.lock');
        $data = $this->credentials($request);
        $service->decideUnlock($unlockRequest, $request->user(), $data['password'], $data['reason'], false, $request);

        return back()->with('status', 'Wniosek o odblokowanie bazy został odrzucony.');
    }

    public function close(Request $request, Study $study, ClinicalAccessService $access, StudyLifecycleService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $data = $this->credentials($request);
        $service->close($study, $request->user(), $data['password'], $data['reason'], $request);

        return back()->with('status', 'Badanie zostało zamknięte w trybie tylko do odczytu.');
    }

    /** @return array{password: string, reason: string} */
    private function credentials(Request $request): array
    {
        return $request->validate([
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
    }
}
