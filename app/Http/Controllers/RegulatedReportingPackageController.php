<?php

namespace App\Http\Controllers;

use App\Models\RegulatedReportingPackage;
use App\Models\Study;
use App\Services\Regulated\ReportingPackageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class RegulatedReportingPackageController extends Controller
{
    public function store(Request $request, Study $study, ReportingPackageService $service): JsonResponse
    {
        $data = $request->validate([
            'package_type' => ['required', Rule::in(['ctis', 'dsur'])],
            'reporting_period_from' => ['required', 'date'],
            'reporting_period_to' => ['required', 'date', 'after_or_equal:reporting_period_from'],
            'data_cutoff_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        return response()->json($service->prepare($study, $request->user(), $data), 201);
    }

    public function approve(Request $request, RegulatedReportingPackage $package, ReportingPackageService $service): JsonResponse
    {
        return response()->json($service->approve($package, $request->user()));
    }
}
