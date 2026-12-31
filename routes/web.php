<?php

use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\CandidateApplicationPdfController;
use App\Http\Controllers\CandidateScoreReportPdfController;
use App\Http\Controllers\DirectorUploadTemplateController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\EnsembleParticipantsCsvController;
use App\Http\Controllers\EstimateFormPdfController;
use App\Http\Controllers\Founder\PlatformInvoicePdfController as FounderPlatformInvoicePdfController;
use App\Http\Controllers\ParticipationFeesExportController;
use App\Http\Controllers\PaymentRegisterCsvController;
use App\Http\Controllers\PaymentRegisterPdfController;
use App\Http\Controllers\ReplacementObjectionController;
use App\Http\Controllers\Reports\AdjudicationBackupExportController;
use App\Http\Controllers\Reports\CandidateCountsExportController;
use App\Http\Controllers\Reports\ObligatedTeachersPdfController;
use App\Http\Controllers\Reports\ParticipatingCandidatesPdfController;
use App\Http\Controllers\Reports\ParticipatingSchoolsPdfController;
use App\Http\Controllers\Reports\ParticipatingTeachersCsvController;
use App\Http\Controllers\Reports\ParticipatingTeachersPdfController;
use App\Http\Controllers\Reports\ParticipationByCountyExportController;
use App\Http\Controllers\Reports\PaymentReconciliationExportController;
use App\Http\Controllers\Reports\RegistrationCardsPdfController;
use App\Http\Controllers\Reports\TabRoom\AuditionScoresPdfController;
use App\Http\Controllers\Reports\TabRoom\CombinedAuditionScoresExportController;
use App\Http\Controllers\Reports\TabRoom\EnsembleParticipationExportController;
use App\Http\Controllers\Reports\TabRoom\StudentSeniorityExportController;
use App\Http\Controllers\Reports\VersionDataDownloadController;
use App\Http\Controllers\SchoolEmailVerificationController;
use App\Http\Controllers\SchoolScoreReportPdfController;
use App\Http\Controllers\SharedScoresPdfController;
use App\Http\Controllers\StopImpersonatingController;
use App\Http\Controllers\StudentClaimController;
use App\Http\Controllers\UserGuidePdfController;
use App\Http\Controllers\VersionAnalyticsReportPdfController;
use App\Http\Controllers\VersionInvitationRequestController;
use App\Http\Controllers\VersionObligationPdfController;
use App\Http\Controllers\VersionRoomRosterPdfController;
use App\Http\Controllers\Webhooks\PaypalReturnController;
use App\Http\Controllers\Webhooks\PaypalWebhookController;
use App\Http\Controllers\Webhooks\SquareWebhookController;
use App\Livewire\Auth\SfdiLogin;
use App\Livewire\Auth\SocialPhoneCheck;
use App\Livewire\Auth\SocialProfileComplete;
use App\Livewire\Auth\StudentRegister;
use App\Livewire\Auth\TeacherRegister;
use App\Livewire\Events\Adjudicate;
use App\Livewire\Events\CreateEvent;
use App\Livewire\Events\Index as EventsIndex;
use App\Livewire\Events\Reports\AdjudicationBackup;
use App\Livewire\Events\Reports\CandidateCounts;
use App\Livewire\Events\Reports\Downloads as ReportsDownloads;
use App\Livewire\Events\Reports\Index as ReportsIndex;
use App\Livewire\Events\Reports\ObligatedTeachers;
use App\Livewire\Events\Reports\ParticipatingCandidates;
use App\Livewire\Events\Reports\ParticipatingSchools;
use App\Livewire\Events\Reports\ParticipatingTeachers;
use App\Livewire\Events\Reports\ParticipationByCounty;
use App\Livewire\Events\Reports\PaymentReconciliation;
use App\Livewire\Events\Reports\RegistrationCards;
use App\Livewire\Events\Show as EventsShow;
use App\Livewire\Events\TabRoom\AddEditScores as TabRoomAddEditScores;
use App\Livewire\Events\TabRoom\AdjudicationTracking as TabRoomAdjudicationTracking;
use App\Livewire\Events\TabRoom\CloseAudition as TabRoomCloseAudition;
use App\Livewire\Events\TabRoom\EnsembleCutoffs as TabRoomEnsembleCutoffs;
use App\Livewire\Events\TabRoom\Index as TabRoomIndex;
use App\Livewire\Events\TabRoom\Reports\AuditionScores as TabRoomAuditionScores;
use App\Livewire\Events\TabRoom\Reports\CombinedAuditionScoresConfidential;
use App\Livewire\Events\TabRoom\Reports\CombinedAuditionScoresPublic;
use App\Livewire\Events\TabRoom\Reports\EnsembleParticipation as TabRoomEnsembleParticipation;
use App\Livewire\Events\TabRoom\Reports\Index as TabRoomReportsIndex;
use App\Livewire\Events\TabRoom\Reports\StudentSeniority as TabRoomStudentSeniority;
use App\Livewire\Events\VersionCoRegistrationManagers;
use App\Livewire\Events\VersionEdit;
use App\Livewire\Events\VersionInvitations;
use App\Livewire\Events\VersionPitchFiles;
use App\Livewire\Events\VersionReadinessChecklist;
use App\Livewire\Events\VersionRooms;
use App\Livewire\Events\VersionScorecard;
use App\Livewire\Events\VersionScoringRubric;
use App\Livewire\Events\VersionSetupQuestions;
use App\Livewire\Events\WebRegistration;
use App\Livewire\Feedback\Index as FeedbackIndex;
use App\Livewire\Founder\AddTeacher as FounderAddTeacher;
use App\Livewire\Founder\EventDeadlines as FounderEventDeadlines;
use App\Livewire\Founder\Impersonate as FounderImpersonate;
use App\Livewire\Founder\Issues as FounderIssues;
use App\Livewire\Founder\MergeStudents as FounderMergeStudents;
use App\Livewire\Founder\PlatformInvoices as FounderPlatformInvoices;
use App\Livewire\Founder\RemoveBotRegistrations as FounderRemoveBotRegistrations;
use App\Livewire\Founder\ResetTeacherPassword as FounderResetTeacherPassword;
use App\Livewire\Founder\Runbook as FounderRunbook;
use App\Livewire\Founder\StudentFolio as FounderStudentFolio;
use App\Livewire\Founder\TeacherVerification as FounderTeacherVerification;
use App\Livewire\Founder\TrackablePages as FounderTrackablePages;
use App\Livewire\Founder\VoicePartAudit as FounderVoicePartAudit;
use App\Livewire\Onboarding\TeacherOnboardingWizard;
use App\Livewire\Registrations\CandidateDetail;
use App\Livewire\Registrations\EstimateForm;
use App\Livewire\Registrations\Index as RegistrationsIndex;
use App\Livewire\Registrations\ParticipationFees;
use App\Livewire\Registrations\PitchFiles as RegistrationsPitchFiles;
use App\Livewire\Registrations\RequestInvitation;
use App\Livewire\Registrations\Results;
use App\Livewire\Registrations\ResultsIndex;
use App\Livewire\Registrations\VersionDashboard;
use App\Livewire\Registrations\VersionObligations;
use App\Livewire\Schools\Index as SchoolsIndex;
use App\Livewire\Settings\EmailPreferences;
use App\Livewire\Settings\Password;
use App\Livewire\Settings\Profile;
use App\Livewire\Sfdi\EmergencyContacts as SfdiEmergencyContacts;
use App\Livewire\Sfdi\Events\Index as SfdiEventsIndex;
use App\Livewire\Sfdi\Events\Show as SfdiEventsShow;
use App\Livewire\Sfdi\School as SfdiSchool;
use App\Livewire\Sfdi\StudentDetails as SfdiStudentDetails;
use App\Livewire\Students\Index as StudentsIndex;
use App\Services\VersionDataDownloadService;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return request()->getHost() === config('app.sfdi_domain')
        ? view('welcome-sfdi')
        : view('welcome-tdr');
});

// Path-based StudentFolder.info splash, kept for local/staging access when
// SFDI_DOMAIN isn't hit directly (e.g. no local hosts-file entry set up).
Route::get('/sfdi', function () {
    return view('welcome-sfdi');
})->name('sfdi.welcome');

// Vendor e-payment webhooks (epayment-integration.md §2.2/§2.4) — public,
// unauthenticated, CSRF-excluded (see bootstrap/app.php's validateCsrfTokens
// except list), rate-limited by IP. Each gateway verifies its own signature
// before doing anything with the payload. {event} is per-business, not a
// convenience — each Square/PayPal business (event_epayment_configs, §1.2)
// has its own webhook subscription and signing key (§5 item 8), so the URL
// itself must identify which key to verify against before the payload can
// be trusted at all.
Route::post('/webhooks/payments/square/{event}', SquareWebhookController::class)
    ->middleware('throttle:payment-webhooks')
    ->name('webhooks.payments.square');

Route::post('/webhooks/payments/paypal/{event}', PaypalWebhookController::class)
    ->middleware('throttle:payment-webhooks')
    ->name('webhooks.payments.paypal');

// Where PayPal sends the payer's browser back after approving an order —
// see PaypalReturnController's own docblock for why PayPal needs this and
// Square doesn't. GET, not a webhook: no signature to verify (the browser,
// not PayPal's servers, makes this request), so no CSRF exemption needed
// either — GET requests aren't covered by CSRF protection to begin with.
Route::get('/payments/paypal/return', PaypalReturnController::class)
    ->name('payments.paypal.return');

Route::middleware('guest')->group(function () {
    Route::get('/tdr/register', TeacherRegister::class)->name('tdr.register');
    Route::get('/sfdi/register', StudentRegister::class)->name('sfdi.register');
    Route::get('/sfdi/login', SfdiLogin::class)->name('sfdi.login');

    Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirect'])
        ->name('social.redirect');

    Route::get('/tdr/social/phone', SocialPhoneCheck::class)
        ->name('social.phone.check');
});

// Callback is outside the guest group: also handles email-match for existing authenticated users.
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'callback'])
    ->middleware('throttle:social-callback')
    ->name('social.callback');

// Signed, unauthenticated links clicked from an email inbox that may not have
// an app session. Each GET only shows a confirmation page; the POST to the
// same signed URL acts — mail scanners open every link in an email
// (resources/views/signed-link-confirm.blade.php). The GET names are the ones
// emails are built with, so links already sent keep working.
Route::get('/school-email/verify/{schoolTeacher}', [SchoolEmailVerificationController::class, 'show'])
    ->middleware('signed')
    ->name('school-email.verify');
Route::post('/school-email/verify/{schoolTeacher}', [SchoolEmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('school-email.verify.store');

// Signed, unauthenticated: "I still teach here" link emailed to a teacher
// another teacher says they replaced. GET asks, POST records the objection
// (mail scanners prefetch links — see ReplacementObjectionController).
Route::get('/school-replacement/{schoolTeacher}/{teacher}/object', [ReplacementObjectionController::class, 'show'])
    ->middleware('signed')
    ->name('school-replacement.objection');
Route::post('/school-replacement/{schoolTeacher}/{teacher}/object', [ReplacementObjectionController::class, 'store'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('school-replacement.objection.store');

// Signed, unauthenticated: approve/deny links emailed to a student's existing
// teacher(s) when a different school/studio tries to claim that student.
Route::get('/student-claim/{student}/{teacher}/{school}/approve', [StudentClaimController::class, 'confirmApprove'])
    ->middleware('signed')
    ->name('student-claim.approve');
Route::post('/student-claim/{student}/{teacher}/{school}/approve', [StudentClaimController::class, 'approve'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('student-claim.approve.store');
Route::get('/student-claim/{student}/{teacher}/{school}/deny', [StudentClaimController::class, 'confirmDeny'])
    ->middleware('signed')
    ->name('student-claim.deny');
Route::post('/student-claim/{student}/{teacher}/{school}/deny', [StudentClaimController::class, 'deny'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('student-claim.deny.store');

// Signed, unauthenticated: approve/deny links emailed to each Event Manager
// when a teacher requests a Version invitation (§5.8). {user} is the specific
// recipient the link was generated for, so decided_by can be attributed
// without an active session.
Route::get('/version-invitation-requests/{versionInvitationRequest}/{user}/approve', [VersionInvitationRequestController::class, 'confirmApprove'])
    ->middleware('signed')
    ->name('version-invitation-requests.approve');
Route::post('/version-invitation-requests/{versionInvitationRequest}/{user}/approve', [VersionInvitationRequestController::class, 'approve'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('version-invitation-requests.approve.store');
Route::get('/version-invitation-requests/{versionInvitationRequest}/{user}/deny', [VersionInvitationRequestController::class, 'confirmDeny'])
    ->middleware('signed')
    ->name('version-invitation-requests.deny');
Route::post('/version-invitation-requests/{versionInvitationRequest}/{user}/deny', [VersionInvitationRequestController::class, 'deny'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('version-invitation-requests.deny.store');

// Signed, unauthenticated: unsubscribe links in the scheduled digest emails.
// GET confirms, POST unsubscribes (also the RFC 8058 one-click target, so
// it's CSRF-exempt in bootstrap/app.php).
Route::get('/email/unsubscribe/{user}/{email}', [EmailUnsubscribeController::class, 'show'])
    ->middleware('signed')
    ->name('email-unsubscribe');
Route::post('/email/unsubscribe/{user}/{email}', [EmailUnsubscribeController::class, 'unsubscribe'])
    ->middleware('signed')
    ->name('email-unsubscribe.store');

// Profile completion: auth only — user may not yet have a verified email.
Route::middleware('auth')->group(function () {
    Route::get('/tdr/profile/complete', SocialProfileComplete::class)
        ->name('social.profile.complete');
});

// Onboarding wizard: outside the onboarding.complete-gated group below, else it would redirect to itself.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/tdr/onboarding', TeacherOnboardingWizard::class)->name('teacher.onboarding');
});

// Founder routes: kept outside the onboarding.complete-gated group below — the
// Founder account has no Teacher profile, so that middleware would redirect it
// to the onboarding wizard.
Route::middleware(['auth', 'verified', 'founder'])->group(function () {
    Route::get('/founder/add-teacher', FounderAddTeacher::class)->name('founder.add-teacher');
    Route::get('/founder/impersonate', FounderImpersonate::class)->name('founder.impersonate');
    Route::get('/founder/reset-teacher-password', FounderResetTeacherPassword::class)->name('founder.reset-teacher-password');
    Route::get('/founder/event-deadlines', FounderEventDeadlines::class)->name('founder.event-deadlines');
    Route::get('/founder/trackable-pages', FounderTrackablePages::class)->name('founder.trackable-pages');
    Route::get('/founder/merge-students', FounderMergeStudents::class)->name('founder.merge-students');
    Route::get('/founder/student-folio', FounderStudentFolio::class)->name('founder.student-folio');
    Route::get('/founder/teacher-verification', FounderTeacherVerification::class)->name('founder.teacher-verification');
    Route::get('/founder/remove-bot-registrations', FounderRemoveBotRegistrations::class)->name('founder.remove-bot-registrations');
    Route::get('/founder/issues', FounderIssues::class)->name('founder.issues');
    Route::get('/founder/runbook', FounderRunbook::class)->name('founder.runbook');
    Route::get('/founder/voice-part-audit', FounderVoicePartAudit::class)->name('founder.voice-part-audit');
    Route::get('/founder/invoices', FounderPlatformInvoices::class)->name('founder.invoices');
    Route::get('/founder/invoices/{invoice}/pdf', FounderPlatformInvoicePdfController::class)->name('founder.invoices.pdf');
});

// Not behind the 'founder' middleware: once impersonating, the active user is
// the impersonated teacher, not the Founder — the controller itself checks
// session('impersonator_id') to confirm an impersonation is actually in progress.
Route::middleware(['auth'])->post('/founder/stop-impersonating', StopImpersonatingController::class)
    ->name('founder.stop-impersonating');

Route::middleware(['auth', 'verified', 'onboarding.complete'])->group(function () {
    Route::view('/dashboard', 'dashboard')->name('dashboard')->middleware('student.has.active.school');

    // Available to every authenticated account (teacher, student, Founder)
    // regardless of portal, same as Settings/Profile below.
    Route::get('/feedback', FeedbackIndex::class)->name('feedback.index');

    // Sidebar "User Guides" downloads — {guide} is allowlisted in the
    // controller, same pattern as the {provider} social-login routes.
    Route::get('/guides/{guide}', UserGuidePdfController::class)->name('guides.show');

    // StudentFolder.info student portal (studentfolder-module.md). School
    // is reachable without an active school — it's how a student gets one —
    // and doubles as the mandatory first-run destination the middleware
    // above redirects to. Student Details/Emergency Contacts are always
    // reachable regardless of school status, same as Settings/Profile is
    // for a teacher.
    Route::get('/sfdi/school', SfdiSchool::class)->name('sfdi.school');
    Route::get('/sfdi/student-details', SfdiStudentDetails::class)->name('sfdi.student-details');
    Route::get('/sfdi/emergency-contacts', SfdiEmergencyContacts::class)->name('sfdi.emergency-contacts');

    // "My Events" (studentfolder-module.md §5.1-§5.2) depends on having an
    // active school/teacher link to have auto-enrolled any Candidate rows in
    // the first place, so it's gated the same way the Dashboard is.
    Route::middleware('student.has.active.school')->group(function () {
        Route::get('/sfdi/events', SfdiEventsIndex::class)->name('sfdi.events.index');
        Route::get('/sfdi/events/{candidate}', SfdiEventsShow::class)->name('sfdi.events.candidate');
    });

    Route::get('/schools', SchoolsIndex::class)->name('schools.index');
    Route::view('/organizations', 'organizations')->name('organizations.index');

    // Students and Registrations depend on having an active school to attach
    // records to, so both are gated behind the teacher having at least one.
    Route::middleware('has.active.school')->group(function () {
        Route::get('/students', StudentsIndex::class)->name('students.index');
        Route::get('/registrations', RegistrationsIndex::class)->name('registrations.index');
        Route::get('/registrations/results', ResultsIndex::class)->name('registrations.results-index');
        Route::get('/registrations/{version}', VersionDashboard::class)->name('registrations.version');
        Route::get('/registrations/{version}/request-invitation', RequestInvitation::class)->name('registrations.request-invitation');
        Route::get('/registrations/{version}/obligations', VersionObligations::class)->name('registrations.obligations');
        Route::get('/registrations/{version}/obligations.pdf', VersionObligationPdfController::class)->name('registrations.obligations-pdf');
        Route::get('/registrations/{version}/participation-fees', ParticipationFees::class)->name('registrations.participation-fees');
        Route::get('/registrations/{version}/participation-fees/export.{format}', ParticipationFeesExportController::class)->whereIn('format', ['pdf', 'csv'])->name('registrations.participation-fees-export');
        Route::get('/registrations/{version}/results', Results::class)->name('registrations.results');
        Route::get('/registrations/{version}/results/schools/{school}/report.pdf', SchoolScoreReportPdfController::class)->name('registrations.results.school-report-pdf');
        Route::get('/registrations/{version}/results/shared-scores.pdf', SharedScoresPdfController::class)->name('registrations.results.shared-scores-pdf');
        Route::get('/registrations/{version}/estimate-form', EstimateForm::class)->name('registrations.estimate-form');
        Route::get('/registrations/{version}/pitch-files', RegistrationsPitchFiles::class)->name('registrations.pitch-files');
        Route::get('/registrations/{version}/estimate-form/{school}.pdf', EstimateFormPdfController::class)->name('registrations.estimate-form-pdf');
        Route::get('/registrations/{version}/payment-register.csv', PaymentRegisterCsvController::class)->name('registrations.payment-register-csv');
        Route::get('/registrations/{version}/payment-register.pdf', PaymentRegisterPdfController::class)->name('registrations.payment-register-pdf');
        Route::get('/registrations/{version}/{candidate}', CandidateDetail::class)->name('registrations.candidate');
        Route::get('/registrations/{version}/{candidate}/application.pdf', CandidateApplicationPdfController::class)->name('registrations.candidate.application-pdf');
        Route::get('/registrations/{version}/{candidate}/score-report.pdf', CandidateScoreReportPdfController::class)->name('registrations.results.candidate-report-pdf');
    });

    // Events is gated behind having an active school OR holding a
    // version-scoped role (Event Manager, Registration Manager, etc.) on at
    // least one Version — a teacher administering an Event doesn't need an
    // active school of their own to do so.
    Route::middleware('can.access.events')->group(function () {
        Route::get('/events', EventsIndex::class)->name('events.index');
        Route::get('/events/new', CreateEvent::class)->name('events.create');
        Route::get('/events/{event}', EventsShow::class)->name('events.show');
        Route::get('/events/versions/{version}/edit', VersionEdit::class)->name('events.versions.edit');
        Route::get('/events/versions/{version}/invitations', VersionInvitations::class)->name('events.versions.invitations');
        Route::get('/events/versions/{version}/invitations/director-template.csv', DirectorUploadTemplateController::class)->name('events.versions.invitations.director-template');
        Route::get('/events/versions/{version}/co-registration-managers', VersionCoRegistrationManagers::class)->name('events.versions.co-registration-managers');
        Route::get('/events/versions/{version}/pitch-files', VersionPitchFiles::class)->name('events.versions.pitch-files');
        Route::get('/events/versions/{version}/rooms', VersionRooms::class)->name('events.versions.rooms');
        Route::get('/events/versions/{version}/rooms/roster.pdf', VersionRoomRosterPdfController::class)->name('events.versions.rooms.roster-pdf');
        Route::get('/events/versions/{version}/scoring-rubric', VersionScoringRubric::class)->name('events.versions.scoring-rubric');
        Route::get('/events/versions/{version}/readiness', VersionReadinessChecklist::class)->name('events.versions.readiness');
        Route::get('/events/versions/{version}/scorecard', VersionScorecard::class)->name('events.versions.scorecard');
        Route::get('/events/versions/{version}/scorecard/analytics-report.pdf', VersionAnalyticsReportPdfController::class)->name('events.versions.scorecard.analytics-report');
        Route::get('/events/versions/{version}/setup-questions', VersionSetupQuestions::class)->name('events.versions.setup-questions');
        Route::get('/events/versions/{version}/adjudicate', Adjudicate::class)->name('events.versions.adjudicate');

        // Tab Room Module (Tab Room Module.docx). Phase 1: Add/Edit Scores +
        // Adjudication Tracking. Phase 2: Ensemble Cut-offs. Reports and
        // Close Audition land in a later phase.
        Route::get('/events/versions/{version}/tab-room', TabRoomIndex::class)->name('events.versions.tab-room.index');
        Route::get('/events/versions/{version}/tab-room/scores', TabRoomAddEditScores::class)->name('events.versions.tab-room.scores');
        Route::get('/events/versions/{version}/tab-room/tracking', TabRoomAdjudicationTracking::class)->name('events.versions.tab-room.tracking');
        Route::get('/events/versions/{version}/tab-room/cutoffs', TabRoomEnsembleCutoffs::class)->name('events.versions.tab-room.cutoffs');
        Route::get('/events/versions/{version}/tab-room/close', TabRoomCloseAudition::class)->name('events.versions.tab-room.close');
        Route::get('/events/versions/{version}/tab-room/reports', TabRoomReportsIndex::class)->name('events.versions.tab-room.reports.index');
        Route::get('/events/versions/{version}/tab-room/reports/audition-scores', TabRoomAuditionScores::class)->name('events.versions.tab-room.reports.audition-scores');
        Route::get('/events/versions/{version}/tab-room/reports/audition-scores/export.pdf', AuditionScoresPdfController::class)->name('events.versions.tab-room.reports.audition-scores.pdf');
        Route::get('/events/versions/{version}/tab-room/reports/combined-scores/confidential', CombinedAuditionScoresConfidential::class)->name('events.versions.tab-room.reports.combined-scores-confidential');
        Route::get('/events/versions/{version}/tab-room/reports/combined-scores/confidential/export.{format}', CombinedAuditionScoresExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.tab-room.reports.combined-scores-confidential.export');
        Route::get('/events/versions/{version}/tab-room/reports/combined-scores/public', CombinedAuditionScoresPublic::class)->name('events.versions.tab-room.reports.combined-scores-public');
        Route::get('/events/versions/{version}/tab-room/reports/combined-scores/public/export.{format}', CombinedAuditionScoresExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.tab-room.reports.combined-scores-public.export');
        Route::get('/events/versions/{version}/tab-room/reports/ensemble-participation', TabRoomEnsembleParticipation::class)->name('events.versions.tab-room.reports.ensemble-participation');
        Route::get('/events/versions/{version}/tab-room/reports/ensemble-participation/export.{format}', EnsembleParticipationExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.tab-room.reports.ensemble-participation.export');
        Route::get('/events/versions/{version}/tab-room/reports/student-seniority', TabRoomStudentSeniority::class)->name('events.versions.tab-room.reports.student-seniority');
        Route::get('/events/versions/{version}/tab-room/reports/student-seniority/export.{format}', StudentSeniorityExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.tab-room.reports.student-seniority.export');

        // Web Registration Manager Module (event-version-orientation.md §5.11).
        Route::get('/events/versions/{version}/web-registration', WebRegistration::class)->name('events.versions.web-registration');

        // Registration Manager Reporting Module (event-version-orientation.md §5.10).
        Route::get('/events/versions/{version}/reports', ReportsIndex::class)->name('events.versions.reports');
        Route::get('/events/versions/{version}/reports/obligated-teachers', ObligatedTeachers::class)->name('events.versions.reports.obligated-teachers');
        Route::get('/events/versions/{version}/reports/obligated-teachers/export.pdf', ObligatedTeachersPdfController::class)->name('events.versions.reports.obligated-teachers.pdf');
        Route::get('/events/versions/{version}/reports/participating-teachers', ParticipatingTeachers::class)->name('events.versions.reports.participating-teachers');
        Route::get('/events/versions/{version}/reports/participating-teachers/export.pdf', ParticipatingTeachersPdfController::class)->name('events.versions.reports.participating-teachers.pdf');
        Route::get('/events/versions/{version}/reports/participating-teachers/export.csv', ParticipatingTeachersCsvController::class)->name('events.versions.reports.participating-teachers.csv');
        Route::get('/events/versions/{version}/reports/participating-schools', ParticipatingSchools::class)->name('events.versions.reports.participating-schools');
        Route::get('/events/versions/{version}/reports/participating-schools/export.pdf', ParticipatingSchoolsPdfController::class)->name('events.versions.reports.participating-schools.pdf');
        Route::get('/events/versions/{version}/reports/payment-reconciliation', PaymentReconciliation::class)->name('events.versions.reports.payment-reconciliation');
        Route::get('/events/versions/{version}/reports/payment-reconciliation/export.{format}', PaymentReconciliationExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.reports.payment-reconciliation.export');
        Route::get('/events/versions/{version}/reports/participating-candidates', ParticipatingCandidates::class)->name('events.versions.reports.participating-candidates');
        Route::get('/events/versions/{version}/reports/participating-candidates/export.pdf', ParticipatingCandidatesPdfController::class)->name('events.versions.reports.participating-candidates.pdf');
        Route::get('/events/versions/{version}/reports/participation-by-county', ParticipationByCounty::class)->name('events.versions.reports.participation-by-county');
        Route::get('/events/versions/{version}/reports/participation-by-county/export.{format}', ParticipationByCountyExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.reports.participation-by-county.export');
        Route::get('/events/versions/{version}/reports/candidate-counts', CandidateCounts::class)->name('events.versions.reports.candidate-counts');
        Route::get('/events/versions/{version}/reports/candidate-counts/export.{format}', CandidateCountsExportController::class)->whereIn('format', ['pdf', 'csv'])->name('events.versions.reports.candidate-counts.export');
        Route::get('/events/versions/{version}/reports/adjudication-backup', AdjudicationBackup::class)->name('events.versions.reports.adjudication-backup');
        Route::get('/events/versions/{version}/reports/adjudication-backup/export.{type}', AdjudicationBackupExportController::class)->whereIn('type', ['paper', 'csv', 'checklist'])->name('events.versions.reports.adjudication-backup.export');
        Route::get('/events/versions/{version}/reports/registration-cards', RegistrationCards::class)->name('events.versions.reports.registration-cards');
        Route::get('/events/versions/{version}/reports/registration-cards/export.pdf', RegistrationCardsPdfController::class)->name('events.versions.reports.registration-cards.pdf');
        Route::get('/events/versions/{version}/reports/downloads', ReportsDownloads::class)->name('events.versions.reports.downloads');
        Route::get('/events/versions/{version}/reports/downloads/ensemble-participants/{ensemble}.csv', EnsembleParticipantsCsvController::class)->name('events.versions.reports.downloads.ensemble-participants');
        Route::get('/events/versions/{version}/reports/downloads/{topic}.csv', VersionDataDownloadController::class)->whereIn('topic', VersionDataDownloadService::TOPICS)->name('events.versions.reports.downloads.export');
    });

    Route::get('/settings/profile', Profile::class)->name('settings.profile');
    Route::get('/settings/password', Password::class)->name('settings.password');
    Route::get('/settings/email-preferences', EmailPreferences::class)->name('settings.email-preferences');
});
