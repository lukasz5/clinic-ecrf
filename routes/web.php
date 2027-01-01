<?php

use App\Http\Controllers\AuditTrailController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ConsentDocumentController;
use App\Http\Controllers\CrfFormController;
use App\Http\Controllers\CrfFormInstanceController;
use App\Http\Controllers\CrfRepeatingGroupController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataQueryController;
use App\Http\Controllers\EligibilityAssessmentController;
use App\Http\Controllers\InvitationAcceptanceController;
use App\Http\Controllers\LoginMfaController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PublicLegalDocumentController;
use App\Http\Controllers\SafetyEventController;
use App\Http\Controllers\StudyController;
use App\Http\Controllers\StudyLifecycleController;
use App\Http\Controllers\StudyMembershipController;
use App\Http\Controllers\StudyReleaseController;
use App\Http\Controllers\StudySiteActivationController;
use App\Http\Controllers\StudySiteController;
use App\Http\Controllers\SubjectConsentController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\SubjectLifecycleController;
use App\Http\Controllers\SubjectVisitController;
use App\Http\Controllers\SubjectVisitLifecycleController;
use App\Http\Controllers\TenantInvitationController;
use App\Http\Controllers\TenantUserController;
use App\Http\Controllers\VisitTemplateController;
use App\Http\Middleware\EnsurePublicMarketingSite;
use Illuminate\Support\Facades\Route;

Route::get('/up', fn () => response()->json([
    'status' => 'ok',
    'service' => 'clinic-ecrf',
    'release_stage' => 'functional-core-0.7.0-all-profile-technical-candidate-not-qualified-for-live-trials',
]));

Route::middleware(EnsurePublicMarketingSite::class)->group(function (): void {
    Route::view('/', 'landing')->name('landing');
    Route::view('/white-label', 'white-label')->name('white-label');
    Route::view('/ecrf-co-to-jest', 'ecrf-guide')->name('ecrf-guide');
    Route::view('/ile-kosztuje-ecrf', 'ecrf-pricing')->name('ecrf-pricing');
    Route::view('/porownanie-systemow-ecrf', 'ecrf-comparison')->name('ecrf-comparison');
    Route::view('/samouczki', 'tutorials')->name('tutorials');
    Route::view('/kontakt', 'contact')->name('contact');
    Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/feed.xml', [BlogController::class, 'feed'])->name('blog.feed');
    Route::get('/blog/{slug}', [BlogController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('blog.show');
    Route::get('/legal/{document}', [PublicLegalDocumentController::class, 'show'])
        ->where('document', 'terms|privacy|dpa|support-sla|cookies')
        ->name('legal.show');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:login');
    Route::get('/invitations/{token}', [InvitationAcceptanceController::class, 'create'])->name('invitations.accept');
    Route::post('/invitations/{token}', [InvitationAcceptanceController::class, 'store'])
        ->middleware('throttle:login')->name('invitations.store');
    Route::get('/mfa/challenge', [LoginMfaController::class, 'create'])->name('mfa.challenge');
    Route::post('/mfa/challenge', [LoginMfaController::class, 'store'])
        ->middleware('throttle:login')->name('mfa.verify');
    Route::get('/forgot-password', [PasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])
        ->middleware('throttle:login')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:login')->name('password.update');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::get('/studies', [StudyController::class, 'index'])->name('studies.index');
    Route::post('/studies', [StudyController::class, 'store'])->name('studies.store');
    Route::get('/studies/{study}', [StudyController::class, 'show'])->name('studies.show');
    Route::post('/studies/{study}/sites', [StudySiteController::class, 'store'])->name('studies.sites.store');
    Route::post('/studies/{study}/release', [StudyReleaseController::class, 'store'])->name('studies.release');
    Route::post('/studies/{study}/suspend', [StudyLifecycleController::class, 'suspend'])->name('studies.suspend');
    Route::post('/studies/{study}/resume', [StudyLifecycleController::class, 'resume'])->name('studies.resume');
    Route::post('/studies/{study}/database-lock', [StudyLifecycleController::class, 'lockDatabase'])->name('studies.database-lock');
    Route::post('/studies/{study}/database-unlock-requests', [StudyLifecycleController::class, 'requestUnlock'])->name('studies.database-unlock-requests.store');
    Route::post('/study-unlock-requests/{unlockRequest}/approve', [StudyLifecycleController::class, 'approveUnlock'])
        ->middleware('throttle:clinical-signature')->name('study-unlock-requests.approve');
    Route::post('/study-unlock-requests/{unlockRequest}/reject', [StudyLifecycleController::class, 'rejectUnlock'])
        ->middleware('throttle:clinical-signature')->name('study-unlock-requests.reject');
    Route::post('/studies/{study}/close', [StudyLifecycleController::class, 'close'])->name('studies.close');
    Route::post('/sites/{site}/activate', [StudySiteActivationController::class, 'store'])->name('sites.activate');
    Route::post('/tenant/invitations', [TenantInvitationController::class, 'store'])->name('tenant.invitations.store');
    Route::post('/studies/{study}/memberships', [StudyMembershipController::class, 'store'])->name('studies.memberships.store');
    Route::put('/memberships/{membership}', [StudyMembershipController::class, 'update'])->name('memberships.update');
    Route::get('/administration/users', [TenantUserController::class, 'index'])->name('tenant.users.index');
    Route::put('/administration/users/{user}', [TenantUserController::class, 'update'])->name('tenant.users.update');
    Route::post('/studies/{study}/consent-documents', [ConsentDocumentController::class, 'store'])->name('studies.consent-documents.store');
    Route::post('/consent-documents/{document}/approve', [ConsentDocumentController::class, 'approve'])->name('consent-documents.approve');
    Route::post('/studies/{study}/visit-templates', [VisitTemplateController::class, 'store'])->name('studies.visit-templates.store');
    Route::post('/studies/{study}/subjects', [SubjectController::class, 'store'])->name('studies.subjects.store');
    Route::post('/studies/{study}/forms', [CrfFormController::class, 'store'])->name('studies.forms.store');
    Route::post('/studies/{study}/forms/import', [CrfFormController::class, 'importPackage'])->name('studies.forms.import');

    Route::get('/subjects/{subject}', [SubjectController::class, 'show'])->name('subjects.show');
    Route::post('/subjects/{subject}/enroll', [SubjectController::class, 'enroll'])->name('subjects.enroll');
    Route::post('/subjects/{subject}/eligibility-assessments', [EligibilityAssessmentController::class, 'store'])->name('subjects.eligibility-assessments.store');
    Route::post('/subjects/{subject}/status', [SubjectLifecycleController::class, 'transition'])->name('subjects.status.transition');
    Route::post('/subjects/{subject}/consents', [SubjectConsentController::class, 'store'])->name('subjects.consents.store');
    Route::post('/subjects/{subject}/visits', [SubjectVisitController::class, 'store'])->name('subjects.visits.store');
    Route::post('/visits/{visit}/status', [SubjectVisitLifecycleController::class, 'transition'])->name('visits.status.transition');
    Route::post('/subjects/{subject}/safety-events', [SafetyEventController::class, 'store'])->name('subjects.safety-events.store');

    Route::post('/forms/{form}/publish', [CrfFormController::class, 'publish'])->name('forms.publish');
    Route::post('/visits/{visit}/forms', [CrfFormInstanceController::class, 'store'])->name('visits.forms.store');
    Route::put('/form-instances/{instance}', [CrfFormInstanceController::class, 'update'])->name('form-instances.update');
    Route::post('/form-instances/{instance}/groups/{groupPath}/rows', [CrfRepeatingGroupController::class, 'store'])
        ->name('form-instances.repeating-groups.rows.store');
    Route::put('/repeating-group-rows/{row}', [CrfRepeatingGroupController::class, 'update'])
        ->name('repeating-group-rows.update');
    Route::post('/repeating-group-rows/{row}/tombstone', [CrfRepeatingGroupController::class, 'tombstone'])
        ->name('repeating-group-rows.tombstone');
    Route::post('/form-instances/{instance}/complete', [CrfFormInstanceController::class, 'complete'])->name('form-instances.complete');
    Route::post('/form-instances/{instance}/sign', [CrfFormInstanceController::class, 'sign'])
        ->middleware('throttle:clinical-signature')->name('form-instances.sign');
    Route::post('/form-instances/{instance}/lock', [CrfFormInstanceController::class, 'lock'])->name('form-instances.lock');
    Route::post('/form-instances/{instance}/queries', [DataQueryController::class, 'store'])->name('form-instances.queries.store');
    Route::post('/queries/{query}/respond', [DataQueryController::class, 'respond'])->name('queries.respond');
    Route::post('/queries/{query}/resolve', [DataQueryController::class, 'resolve'])->name('queries.resolve');
    Route::post('/queries/{query}/assign', [DataQueryController::class, 'assign'])->name('queries.assign');
    Route::post('/queries/{query}/escalate', [DataQueryController::class, 'escalate'])->name('queries.escalate');
    Route::post('/queries/{query}/close', [DataQueryController::class, 'close'])->name('queries.close');
    Route::post('/queries/{query}/reopen', [DataQueryController::class, 'reopen'])->name('queries.reopen');

    Route::get('/studies/{study}/audit-trail', [AuditTrailController::class, 'index'])->name('studies.audit.index');
    Route::get('/studies/{study}/audit-trail/verify', [AuditTrailController::class, 'verify'])->name('studies.audit.verify');
});

require __DIR__.'/data-management.php';
require __DIR__.'/interoperability.php';
require __DIR__.'/profile-a.php';
require __DIR__.'/privacy.php';
