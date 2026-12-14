<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Enums\ApplicationType;
use App\Enums\AuditionType;
use App\Enums\CutoffStrategy;
use App\Enums\EventStatus;
use App\Enums\PaymentEnvironment;
use App\Enums\PitchFileVisibility;
use App\Enums\ReadinessPhase;
use App\Enums\ScoreOrder;
use App\Enums\UploadType;
use App\Enums\Vendor;
use App\Enums\VersionApplicationStatus;
use App\Enums\VersionDateType;
use App\Enums\VersionObligationStatus;
use App\Models\County;
use App\Models\EventEpaymentConfig;
use App\Models\Geostate;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionApplication;
use App\Models\VersionClassOf;
use App\Models\VersionDate;
use App\Models\VersionEnsembleOrder;
use App\Models\VersionEpaymentConfig;
use App\Models\VersionFee;
use App\Models\VersionMailToAddress;
use App\Models\VersionMembershipRequirement;
use App\Models\VersionObligation;
use App\Models\VersionUploadFile;
use App\Services\EnsembleCutoffService;
use App\Services\EnsembleHistoryService;
use App\Services\Readiness\ReadinessResult;
use App\Services\Readiness\VersionReadiness;
use App\Services\VersionRoleAssignmentService;
use App\Support\CandidateApplicationData;
use App\Support\ClassOfCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('components.layouts.app')]
class VersionEdit extends Component
{
    /**
     * Ordinal color ramp for upload_files.order_by (position in a sequence, not identity):
     * one hue, monotone lightness, validated in both light/dark via the dataviz color formula.
     * order_by values beyond the ramp reuse the darkest step.
     */
    private const UPLOAD_FILE_ORDER_COLORS = ['#86b6ef', '#5598e7', '#2a78d6', '#1c5cab'];

    public Version $version;

    #[Url(as: 'tab')]
    public string $activeTab = 'general';

    // General tab
    public string $name = '';

    public string $short_name = '';

    public string $senior_class_of = '';

    /**
     * Grades (4-12) eligible for this Version, translated to graduating
     * class years (version_class_ofs) via senior_class_of on save — an
     * additional filter on top of the Event's own eligible grades, see
     * EligibilityService::eligibleStudents().
     *
     * @var list<int>
     */
    public array $eligible_grades = [];

    public string $status = '';

    public string $audition_type = '';

    public string $audition_timeslot = '0';

    public string $application_type = '';

    public string $upload_type = '';

    public string $judge_count = '1';

    public string $score_order = '';

    public string $cutoff_strategy = '';

    public string $pitch_file_visibility = '';

    public bool $share_results = false;

    public bool $judge_survey = true;

    /**
     * Set when a Sandbox → Active save was held back by incomplete
     * readiness items (version-readiness.md §5); rendered under Status.
     *
     * @var list<array{question: string, url: string}>
     */
    public array $activation_blockers = [];

    public string $max_registrants = '';

    public string $max_upper_voice_registrants = '0';

    public string $audition_cap_per_school = '';

    /** @var array<int, array{name: string, order_by: int}> keyed by version_upload_files.id */
    public array $upload_files = [];

    public string $new_upload_file_name = '';

    public bool $birthday = false;

    public bool $emergency_contact_name = true;

    public bool $emergency_contact_cell = true;

    public bool $emergency_contact_email = false;

    public bool $height = false;

    public bool $home_address = false;

    public bool $shirt_size = false;

    public bool $teacher_cell = true;

    // Dates tab — keyed by VersionDateType value
    /** @var array<string, string> */
    public array $date_start = [];

    /** @var array<string, string> */
    public array $date_end = [];

    // Fees tab (in dollars, stored as cents)
    public string $fee_registration = '';

    public string $fee_on_site_registration = '';

    public string $fee_participation = '';

    public string $fee_epayment_surcharge = '';

    public string $fee_housing = '';

    // Requirements tab
    public bool $membership_card = false;

    public bool $mail_required = false;

    public string $membership_valid_thru = '';

    /** @var list<int> */
    public array $selected_county_ids = [];

    /** @var array<int, int> ensemble_id → order_by */
    public array $ensemble_order = [];

    // Application tab
    public string $student_endorsement_body = '';

    public string $parent_endorsement_body = '';

    public string $teacher_principal_endorsement_body = '';

    public string $schedule_body = '';

    public string $policies_body = '';

    public string $application_status = 'draft';

    public ?string $application_published_at = null;

    // Obligations tab
    public string $obligation_title = '';

    public string $obligation_body = '';

    public string $obligation_status = 'draft';

    public ?string $obligation_published_at = null;

    public int $obligation_response_count = 0;

    // Payments tab — vendor credential is Event-scoped (event_epayment_configs,
    // one row per PaymentEnvironment — see EventEpaymentConfig's own
    // docblock); epayment_student/epayment_teacher are Version-scoped
    // (version_epayment_configs).
    public string $payment_environment = 'sandbox';

    public string $payment_vendor = '';

    public string $payment_vendor_account_id = '';

    // Never pre-filled with the real decrypted value — see
    // loadPaymentCredential()'s own comment. Blank on save means "keep the
    // existing secret", not "clear it".
    public string $payment_secret = '';

    public bool $payment_has_secret = false;

    public string $payment_webhook_signature_key = '';

    public bool $payment_has_webhook_signature_key = false;

    public bool $epayment_student = false;

    public bool $online_payment_required = false;

    public bool $epayment_teacher = false;

    // Roles tab
    public string $assign_search = '';

    public ?int $assign_user_id = null;

    public string $assign_role = '';

    // Roles tab — Rehearsal Manager ensembles (only asked when the Event has more than one)
    public bool $assign_rehearsal_all = false;

    /** @var list<int|string> */
    public array $assign_rehearsal_ensemble_ids = [];

    public ?int $rehearsal_user_id = null;

    public string $rehearsal_user_name = '';

    public bool $rehearsal_all = false;

    /** @var list<int|string> */
    public array $rehearsal_ensemble_ids = [];

    // Roles tab — Registration Manager mail-to address (§5.12)
    public ?int $mailto_user_id = null;

    public string $mailto_recipient_name = '';

    public string $mailto_organization_line = '';

    public string $mailto_address_line1 = '';

    public string $mailto_address_line2 = '';

    public string $mailto_city = '';

    public ?int $mailto_geostate_id = null;

    public string $mailto_zip = '';

    public function mount(Version $version, VersionRoleAssignmentService $service): void
    {
        abort_unless($service->canManageEvent(Auth::user(), $version->event), 403);

        $this->version = $version->load(['dates', 'fees', 'membershipRequirement', 'counties', 'classOfs', 'uploadFiles', 'obligation', 'candidateApplication']);

        $this->name = $version->name;
        $this->short_name = $version->short_name ?? '';
        $this->senior_class_of = (string) $version->senior_class_of;
        $this->eligible_grades = $version->classOfs
            ->map(fn (VersionClassOf $c) => ClassOfCalculator::gradeFromClassOf((int) $c->class_of, (int) $version->senior_class_of))
            ->all();
        $this->status = $version->getRawOriginal('status');
        $this->audition_type = $version->getRawOriginal('audition_type');
        $this->audition_timeslot = (string) $version->audition_timeslot;
        $this->application_type = $version->getRawOriginal('application_type');
        $this->upload_type = $version->getRawOriginal('upload_type');
        $this->judge_count = (string) $version->judge_count;
        $this->score_order = $version->getRawOriginal('score_order');
        $this->cutoff_strategy = $version->getRawOriginal('cutoff_strategy') ?? '';
        $this->pitch_file_visibility = $version->getRawOriginal('pitch_file_visibility');
        $this->share_results = (bool) $version->share_results;
        $this->judge_survey = (bool) $version->judge_survey;
        $this->max_registrants = $version->max_registrants !== null ? (string) $version->max_registrants : '';
        $this->max_upper_voice_registrants = $version->max_upper_voice_registrants !== null ? (string) $version->max_upper_voice_registrants : '';
        $this->audition_cap_per_school = $version->audition_cap_per_school !== null ? (string) $version->audition_cap_per_school : '';
        $this->birthday = (bool) $version->birthday;
        $this->emergency_contact_name = (bool) $version->emergency_contact_name;
        $this->emergency_contact_cell = (bool) $version->emergency_contact_cell;
        $this->emergency_contact_email = (bool) $version->emergency_contact_email;
        $this->height = (bool) $version->height;
        $this->home_address = (bool) $version->home_address;
        $this->shirt_size = (bool) $version->shirt_size;
        $this->teacher_cell = (bool) $version->teacher_cell;
        $this->mail_required = (bool) $version->mail_required;

        foreach ($version->dates as $vd) {
            $key = $vd->getRawOriginal('date_type');
            $rawStart = $vd->getRawOriginal('start_at');
            $rawEnd = $vd->getRawOriginal('end_at');
            // Stored in UTC; the datetime-local inputs are Eastern wall-clock.
            $this->date_start[$key] = $rawStart ? Carbon::parse((string) $rawStart, 'UTC')->forDisplay()->format('Y-m-d\TH:i') : '';
            $this->date_end[$key] = $rawEnd ? Carbon::parse((string) $rawEnd, 'UTC')->forDisplay()->format('Y-m-d\TH:i') : '';
        }

        $fees = $version->fees;
        $this->fee_registration = $fees ? number_format($fees->registration / 100, 2, '.', '') : '0.00';
        $this->fee_on_site_registration = $fees ? number_format($fees->on_site_registration / 100, 2, '.', '') : '0.00';
        $this->fee_participation = $fees ? number_format($fees->participation / 100, 2, '.', '') : '0.00';
        $this->fee_epayment_surcharge = $fees ? number_format($fees->epayment_surcharge / 100, 2, '.', '') : '0.00';
        $this->fee_housing = $fees ? number_format($fees->housing / 100, 2, '.', '') : '0.00';

        $req = $version->membershipRequirement;
        $this->membership_card = $req !== null && (bool) $req->membership_card;
        $rawValidThru = $req !== null ? $req->getRawOriginal('valid_thru') : null;
        $this->membership_valid_thru = $rawValidThru !== null ? (string) $rawValidThru : '';

        $this->selected_county_ids = $version->counties->pluck('county_id')->map(fn ($id) => (int) $id)->all();

        $existingOrder = $version->ensembleOrder->keyBy('ensemble_id');
        foreach ($version->event->ensembles as $ensemble) {
            $row = $existingOrder->get($ensemble->id);
            $this->ensemble_order[$ensemble->id] = $row !== null ? (int) $row->order_by : 1;
        }

        foreach ($version->uploadFiles as $uploadFile) {
            $this->upload_files[$uploadFile->id] = [
                'name' => $uploadFile->name,
                'order_by' => (int) $uploadFile->order_by,
            ];
        }

        $application = $version->candidateApplication;
        $this->student_endorsement_body = $application !== null ? $application->student_endorsement_body : '';
        $this->parent_endorsement_body = $application !== null ? $application->parent_endorsement_body : '';
        $this->teacher_principal_endorsement_body = $application !== null ? ($application->teacher_principal_endorsement_body ?? '') : '';
        $this->schedule_body = $application !== null ? ($application->schedule_body ?? '') : '';
        $this->policies_body = $application !== null ? ($application->policies_body ?? '') : '';
        $this->application_status = $application !== null ? $application->getRawOriginal('status') : VersionApplicationStatus::Draft->value;
        $rawApplicationPublishedAt = $application !== null ? $application->getRawOriginal('published_at') : null;
        $this->application_published_at = $rawApplicationPublishedAt !== null
            ? Carbon::parse($rawApplicationPublishedAt)->format('M j, Y g:ia')
            : null;

        $obligation = $version->obligation;
        $this->obligation_title = $obligation !== null ? ($obligation->title ?? '') : '';
        $this->obligation_body = $obligation !== null ? $obligation->body : '';
        $this->obligation_status = $obligation !== null ? $obligation->getRawOriginal('status') : VersionObligationStatus::Draft->value;
        $rawPublishedAt = $obligation !== null ? $obligation->getRawOriginal('published_at') : null;
        $this->obligation_published_at = $rawPublishedAt !== null
            ? Carbon::parse($rawPublishedAt)->format('M j, Y g:ia')
            : null;
        $this->obligation_response_count = $obligation !== null ? $obligation->responses()->count() : 0;

        // getRawOriginal()/explicit null-check, not the magic-cast property
        // or ?-> — Larastan can't infer VersionEpaymentConfig's HasOne
        // relation type through the casts() accessor (same quirk noted
        // throughout the e-payment feature, e.g. PaymentGatewayFactory).
        $versionEpaymentConfig = $version->versionEpaymentConfig;
        $this->epayment_student = $versionEpaymentConfig !== null && $versionEpaymentConfig->epayment_student;
        $this->online_payment_required = $versionEpaymentConfig !== null && $versionEpaymentConfig->online_payment_required;
        $this->epayment_teacher = $versionEpaymentConfig !== null && $versionEpaymentConfig->epayment_teacher;

        $this->loadPaymentCredential((string) config('services.payments.environment', PaymentEnvironment::Sandbox->value));
    }

    /**
     * Loads the Payments tab's vendor-credential fields for one
     * environment — switching environments (updatedPaymentEnvironment())
     * re-runs this rather than loading both up front, since a Version's
     * Event may not have a row for every environment yet.
     *
     * secret/webhook_signature_key are deliberately never populated with
     * the real decrypted value here — showing a live API secret back in a
     * plain form field on every page load is unnecessary exposure (browser
     * history, screen-sharing, etc.). payment_has_secret/
     * payment_has_webhook_signature_key drive a "already saved" hint in the
     * view instead; saveEventEpaymentCredential() only overwrites either
     * field when the teacher actually types a new value.
     */
    private function loadPaymentCredential(string $environment): void
    {
        $this->payment_environment = $environment;

        $eventConfig = $this->version->event->eventEpaymentConfigs()->where('environment', $environment)->first();

        $this->payment_vendor = $eventConfig === null ? '' : ((string) $eventConfig->getRawOriginal('vendor'));
        $this->payment_vendor_account_id = $eventConfig === null ? '' : ($eventConfig->vendor_account_id ?? '');
        $this->payment_secret = '';
        // getRawOriginal(), not the encrypted-cast property — checking
        // presence never needs to decrypt, and decrypting here would throw
        // if the ciphertext was written under a different APP_KEY (e.g. a
        // row seeded from a prod DB copy onto a local environment).
        $this->payment_has_secret = $eventConfig !== null && $eventConfig->getRawOriginal('secret') !== null;
        $this->payment_webhook_signature_key = '';
        $this->payment_has_webhook_signature_key = $eventConfig !== null && $eventConfig->getRawOriginal('webhook_signature_key') !== null;
    }

    public function updatedPaymentEnvironment(string $value): void
    {
        $this->loadPaymentCredential($value);
    }

    public function saveEventEpaymentCredential(): void
    {
        $validated = $this->validate([
            'payment_environment' => ['required', 'string', 'in:'.implode(',', array_column(PaymentEnvironment::cases(), 'value'))],
            'payment_vendor' => ['nullable', 'string', 'in:'.implode(',', array_column(Vendor::cases(), 'value'))],
            'payment_vendor_account_id' => ['nullable', 'string', 'max:255'],
            'payment_secret' => ['nullable', 'string', 'max:2000'],
            'payment_webhook_signature_key' => ['nullable', 'string', 'max:2000'],
        ]);

        $eventConfig = EventEpaymentConfig::firstOrNew([
            'event_id' => $this->version->event_id,
            'environment' => $validated['payment_environment'],
        ]);

        $eventConfig->vendor = ($validated['payment_vendor'] ?? '') !== '' ? $validated['payment_vendor'] : null;
        $eventConfig->vendor_account_id = ($validated['payment_vendor_account_id'] ?? '') !== '' ? $validated['payment_vendor_account_id'] : null;

        if (($validated['payment_secret'] ?? '') !== '') {
            $eventConfig->secret = $validated['payment_secret'];
        }

        if (($validated['payment_webhook_signature_key'] ?? '') !== '') {
            $eventConfig->webhook_signature_key = $validated['payment_webhook_signature_key'];
        }

        $eventConfig->save();

        $this->loadPaymentCredential($validated['payment_environment']);

        Flux::toast("Payment credential saved for {$validated['payment_environment']}.");
    }

    public function saveEpaymentFlags(VersionReadiness $readiness): void
    {
        $validated = $this->validate([
            'epayment_student' => ['boolean'],
            'online_payment_required' => ['boolean'],
            'epayment_teacher' => ['boolean'],
        ]);

        VersionEpaymentConfig::updateOrCreate(
            ['version_id' => $this->version->id],
            [
                'epayment_student' => $validated['epayment_student'],
                // "Online only" means nothing unless teachers can pay online.
                'online_payment_required' => $validated['epayment_teacher'] && $validated['online_payment_required'],
                'epayment_teacher' => $validated['epayment_teacher'],
            ],
        );

        $readiness->markSectionReviewed($this->version, 'payments', Auth::user());

        Flux::toast('E-payment settings saved.');
    }

    public function saveGeneral(EnsembleHistoryService $history, EnsembleCutoffService $cutoffs, VersionReadiness $readiness): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['nullable', 'string', 'max:100'],
            'senior_class_of' => ['required', 'integer', 'min:2000', 'max:2100'],
            'eligible_grades' => ['array'],
            'eligible_grades.*' => ['integer', 'min:1', 'max:12'],
            'status' => ['required', 'string', 'in:'.implode(',', array_column(EventStatus::cases(), 'value'))],
            'audition_type' => ['required', 'string', 'in:'.implode(',', array_column(AuditionType::cases(), 'value'))],
            'audition_timeslot' => $this->audition_type === AuditionType::InPerson->value
                ? ['required', 'integer', 'min:5', 'max:120']
                : ['nullable', 'integer', 'min:0', 'max:120'],
            'application_type' => ['required', 'string', 'in:'.implode(',', array_column(ApplicationType::cases(), 'value'))],
            'upload_type' => ['required', 'string', 'in:'.implode(',', array_column(UploadType::cases(), 'value'))],
            'judge_count' => ['required', 'integer', 'min:1', 'max:20'],
            'score_order' => ['required', 'string', 'in:'.implode(',', array_column(ScoreOrder::cases(), 'value'))],
            'cutoff_strategy' => ['nullable', 'string', 'in:'.implode(',', array_column(CutoffStrategy::cases(), 'value'))],
            'pitch_file_visibility' => ['required', 'string', 'in:'.implode(',', array_column(PitchFileVisibility::cases(), 'value'))],
            'share_results' => ['boolean'],
            'judge_survey' => ['boolean'],
            'max_registrants' => ['nullable', 'integer', 'min:0'],
            'max_upper_voice_registrants' => ['nullable', 'integer', 'min:0'],
            'audition_cap_per_school' => ['nullable', 'integer', 'min:0'],
        ]);

        // Sandbox → Active is gated on readiness (version-readiness.md §5):
        // hold the status back, save everything else, then re-check once the
        // other General fields (audition type etc.) are in place.
        $originalStatus = $this->version->getRawOriginal('status');
        $activating = $originalStatus === EventStatus::Sandbox->value
            && $validated['status'] === EventStatus::Active->value;
        $this->activation_blockers = [];

        $this->version->update([
            'name' => $validated['name'],
            'short_name' => ($validated['short_name'] ?? '') ?: null,
            'senior_class_of' => (int) $validated['senior_class_of'],
            'status' => $activating ? $originalStatus : $validated['status'],
            'audition_type' => $validated['audition_type'],
            'audition_timeslot' => ($validated['audition_timeslot'] ?? '') !== '' ? (int) $validated['audition_timeslot'] : 0,
            'application_type' => $validated['application_type'],
            'upload_type' => $validated['upload_type'],
            'judge_count' => (int) $validated['judge_count'],
            'score_order' => $validated['score_order'],
            'cutoff_strategy' => ($validated['cutoff_strategy'] ?? '') ?: null,
            'pitch_file_visibility' => $validated['pitch_file_visibility'],
            'share_results' => $validated['share_results'],
            'judge_survey' => $validated['judge_survey'],
            'max_registrants' => ($validated['max_registrants'] ?? '') !== '' && (int) $validated['max_registrants'] !== 0 ? (int) $validated['max_registrants'] : null,
            'max_upper_voice_registrants' => ($validated['max_upper_voice_registrants'] ?? '') !== '' ? (int) $validated['max_upper_voice_registrants'] : null,
            'audition_cap_per_school' => ($validated['audition_cap_per_school'] ?? '') !== '' ? (int) $validated['audition_cap_per_school'] : null,
        ]);

        $this->version->classOfs()->delete();

        foreach ($validated['eligible_grades'] as $grade) {
            $this->version->classOfs()->create([
                'class_of' => ClassOfCalculator::classOfFromGrade((int) $grade, (int) $validated['senior_class_of']),
            ]);
        }

        // Closing a Version is "Close Version processing" (Tab Room Module.docx's
        // Close Audition: "close the audition and version" is one action) —
        // snapshotting Ensemble Cut-offs' current counts into EnsembleHistory
        // belongs here, not behind a separate, easy-to-miss button. Runs on
        // every save that results in Closed, not just the first transition
        // into it, so a reopen-correct-reclose cycle re-snapshots the
        // corrected totals rather than leaving the stale first pass.
        if ($validated['status'] === EventStatus::Closed->value) {
            $history->recordCurrentSeason($this->version, $cutoffs);
        }

        $readiness->markSectionReviewed($this->version, 'general', Auth::user());

        if ($activating) {
            $blockers = Auth::user()->isFounder()
                ? collect()
                : $readiness->blockers($this->version->fresh(), ReadinessPhase::BeforeRegistration);

            if ($blockers->isNotEmpty()) {
                $this->status = $originalStatus;
                $this->activation_blockers = $blockers
                    ->map(fn (ReadinessResult $r): array => ['question' => $r->item->question, 'url' => $r->url])
                    ->values()
                    ->all();
                $this->addError('status', "Still in Sandbox — finish {$blockers->count()} setup ".Str::plural('item', $blockers->count()).' before activating.');

                Flux::toast(text: "{$this->version->name} general settings saved, but it stays in Sandbox until setup is finished.", variant: 'warning');

                return;
            }

            $this->version->update(['status' => EventStatus::Active->value]);
        }

        Flux::toast("{$this->version->name} general settings saved.");
    }

    public function saveDates(VersionReadiness $readiness): void
    {
        $rules = [];

        foreach (VersionDateType::cases() as $type) {
            $key = $type->value;
            $rules["date_start.{$key}"] = ['nullable', 'date'];
            if ($type->hasEndAt()) {
                $rules["date_end.{$key}"] = ['nullable', 'date', "after_or_equal:date_start.{$key}"];
            }
        }

        $this->validate($rules);

        foreach (VersionDateType::cases() as $type) {
            $key = $type->value;
            $startRaw = $this->date_start[$key] ?? '';

            if ($startRaw === '') {
                VersionDate::where('version_id', $this->version->id)
                    ->where('date_type', $key)
                    ->delete();

                continue;
            }

            $endRaw = $type->hasEndAt() ? ($this->date_end[$key] ?? null) : null;

            // The inputs are Eastern wall-clock (config('app.display_timezone'));
            // every datetime is stored in UTC.
            VersionDate::updateOrCreate(
                ['version_id' => $this->version->id, 'date_type' => $key],
                [
                    'start_at' => Carbon::parse($startRaw, config('app.display_timezone'))->utc(),
                    'end_at' => $endRaw ? Carbon::parse($endRaw, config('app.display_timezone'))->utc() : null,
                ],
            );
        }

        $readiness->markSectionReviewed($this->version, 'dates', Auth::user());

        Flux::toast('Version dates saved.');
    }

    public function saveFees(VersionReadiness $readiness): void
    {
        $this->validate([
            'fee_registration' => ['required', 'numeric', 'min:0'],
            'fee_on_site_registration' => ['required', 'numeric', 'min:0'],
            'fee_participation' => ['required', 'numeric', 'min:0'],
            'fee_epayment_surcharge' => ['required', 'numeric', 'min:0'],
            'fee_housing' => ['required', 'numeric', 'min:0'],
        ]);

        VersionFee::updateOrCreate(
            ['version_id' => $this->version->id],
            [
                'registration' => (int) round((float) $this->fee_registration * 100),
                'on_site_registration' => (int) round((float) $this->fee_on_site_registration * 100),
                'participation' => (int) round((float) $this->fee_participation * 100),
                'epayment_surcharge' => (int) round((float) $this->fee_epayment_surcharge * 100),
                'housing' => (int) round((float) $this->fee_housing * 100),
            ],
        );

        $readiness->markSectionReviewed($this->version, 'fees', Auth::user());

        Flux::toast('Version fees saved.');
    }

    public function saveRequirements(VersionReadiness $readiness): void
    {
        $validated = $this->validate([
            'membership_card' => ['boolean'],
            'membership_valid_thru' => ['nullable', 'date'],
            'mail_required' => ['boolean'],
            'selected_county_ids' => ['array'],
            'selected_county_ids.*' => ['integer', 'exists:counties,id'],
            'birthday' => ['boolean'],
            'emergency_contact_name' => ['boolean'],
            'emergency_contact_cell' => ['boolean'],
            'emergency_contact_email' => ['boolean'],
            'height' => ['boolean'],
            'home_address' => ['boolean'],
            'shirt_size' => ['boolean'],
            'teacher_cell' => ['boolean'],
        ]);

        VersionMembershipRequirement::updateOrCreate(
            ['version_id' => $this->version->id],
            [
                'membership_card' => $this->membership_card,
                'valid_thru' => $this->membership_valid_thru ?: null,
            ],
        );

        $this->version->update([
            'birthday' => $validated['birthday'],
            'emergency_contact_name' => $validated['emergency_contact_name'],
            'emergency_contact_cell' => $validated['emergency_contact_cell'],
            'emergency_contact_email' => $validated['emergency_contact_email'],
            'height' => $validated['height'],
            'home_address' => $validated['home_address'],
            'shirt_size' => $validated['shirt_size'],
            'teacher_cell' => $validated['teacher_cell'],
            'mail_required' => $validated['mail_required'],
        ]);

        $this->version->counties()->delete();

        foreach ($this->selected_county_ids as $countyId) {
            $this->version->counties()->create(['county_id' => $countyId]);
        }

        $readiness->markSectionReviewed($this->version, 'requirements', Auth::user());

        Flux::toast('Version requirements saved.');
    }

    public function saveApplication(VersionReadiness $readiness): void
    {
        $validated = $this->validateApplication();

        VersionApplication::updateOrCreate(
            ['version_id' => $this->version->id],
            $validated,
        )->refresh();

        $readiness->markSectionReviewed($this->version, 'application', Auth::user());

        Flux::toast('Candidate Application saved.');
    }

    public function publishApplication(): void
    {
        $validated = $this->validateApplication();

        $application = VersionApplication::updateOrCreate(
            ['version_id' => $this->version->id],
            [
                ...$validated,
                'status' => VersionApplicationStatus::Published->value,
                'published_at' => now(),
                'published_by_user_id' => Auth::id(),
            ],
        );

        $this->application_status = $application->getRawOriginal('status');
        $this->application_published_at = Carbon::parse($application->getRawOriginal('published_at'))->format('M j, Y g:ia');

        Flux::toast(text: 'Candidate Application published — visible on candidate records.', variant: 'success');
    }

    public function unpublishApplication(): void
    {
        $application = $this->version->candidateApplication;

        if ($application === null) {
            return;
        }

        $application->update(['status' => VersionApplicationStatus::Draft->value]);

        $this->application_status = VersionApplicationStatus::Draft->value;

        Flux::toast(text: 'Candidate Application unpublished — hidden from candidate records until republished.', variant: 'warning');
    }

    public function downloadApplicationPreviewPdf(): StreamedResponse
    {
        $data = CandidateApplicationData::placeholder($this->version);

        $studentBody = VersionApplication::mergeTokens($this->student_endorsement_body, $data);
        $parentBody = VersionApplication::mergeTokens($this->parent_endorsement_body, $data);
        $teacherBody = $this->teacher_principal_endorsement_body !== ''
            ? VersionApplication::mergeTokens($this->teacher_principal_endorsement_body, $data)
            : null;
        $scheduleBody = $this->schedule_body !== ''
            ? VersionApplication::mergeTokens($this->schedule_body, $data)
            : null;
        $policiesBody = $this->policies_body !== ''
            ? VersionApplication::mergeTokens($this->policies_body, $data)
            : null;

        $pdf = Pdf::loadView('pdf.candidate-application', [
            'version' => $this->version,
            'data' => $data,
            'studentBody' => $studentBody,
            'parentBody' => $parentBody,
            'teacherBody' => $teacherBody,
            'scheduleBody' => $scheduleBody,
            'policiesBody' => $policiesBody,
            'showTeacherSection' => $this->version->getRawOriginal('application_type') === ApplicationType::Pdf->value,
        ]);

        $filename = 'application-preview-'.Str::slug($this->version->short_name ?? $this->version->name).'.pdf';

        return response()->streamDownload(fn () => print $pdf->output(), $filename);
    }

    /**
     * @return array{student_endorsement_body: string, parent_endorsement_body: string, teacher_principal_endorsement_body: ?string, schedule_body: ?string, policies_body: ?string}
     */
    private function validateApplication(): array
    {
        $isPdfMode = $this->version->getRawOriginal('application_type') === ApplicationType::Pdf->value;

        $validated = $this->validate([
            'student_endorsement_body' => ['required', 'string'],
            'parent_endorsement_body' => ['required', 'string'],
            'teacher_principal_endorsement_body' => [$isPdfMode ? 'required' : 'nullable', 'string'],
            'schedule_body' => ['nullable', 'string'],
            'policies_body' => ['nullable', 'string'],
        ]);

        return [
            'student_endorsement_body' => $validated['student_endorsement_body'],
            'parent_endorsement_body' => $validated['parent_endorsement_body'],
            'teacher_principal_endorsement_body' => $isPdfMode ? $validated['teacher_principal_endorsement_body'] : null,
            'schedule_body' => $validated['schedule_body'] !== '' ? $validated['schedule_body'] : null,
            'policies_body' => $validated['policies_body'] !== '' ? $validated['policies_body'] : null,
        ];
    }

    public function saveObligation(VersionReadiness $readiness): void
    {
        $validated = $this->validate([
            'obligation_title' => ['nullable', 'string', 'max:255'],
            'obligation_body' => ['required', 'string'],
        ]);

        $obligation = VersionObligation::updateOrCreate(
            ['version_id' => $this->version->id],
            [
                'title' => ($validated['obligation_title'] ?? '') ?: null,
                'body' => $validated['obligation_body'],
            ],
        )->refresh();

        $this->obligation_status = $obligation->getRawOriginal('status');
        $this->obligation_response_count = $obligation->responses()->count();

        $readiness->markSectionReviewed($this->version, 'obligations', Auth::user());

        Flux::toast('Obligations saved.');
    }

    public function publishObligation(): void
    {
        $validated = $this->validate([
            'obligation_title' => ['nullable', 'string', 'max:255'],
            'obligation_body' => ['required', 'string'],
        ]);

        $obligation = VersionObligation::updateOrCreate(
            ['version_id' => $this->version->id],
            [
                'title' => ($validated['obligation_title'] ?? '') ?: null,
                'body' => $validated['obligation_body'],
                'status' => VersionObligationStatus::Published->value,
                'published_at' => now(),
                'published_by_user_id' => Auth::id(),
            ],
        );

        $this->obligation_status = $obligation->getRawOriginal('status');
        $this->obligation_published_at = Carbon::parse($obligation->getRawOriginal('published_at'))->format('M j, Y g:ia');

        Flux::toast(text: 'Obligations published — teachers can now view and respond.', variant: 'success');
    }

    public function unpublishObligation(): void
    {
        $obligation = $this->version->obligation;

        if ($obligation === null) {
            return;
        }

        $obligation->update(['status' => VersionObligationStatus::Draft->value]);

        $this->obligation_status = VersionObligationStatus::Draft->value;

        Flux::toast(text: 'Obligations unpublished — hidden from teachers until republished.', variant: 'warning');
    }

    public function saveEnsembleOrder(): void
    {
        $this->validate([
            'ensemble_order' => ['array'],
            'ensemble_order.*' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        foreach ($this->ensemble_order as $ensembleId => $orderBy) {
            VersionEnsembleOrder::updateOrCreate(
                ['version_id' => $this->version->id, 'ensemble_id' => $ensembleId],
                ['order_by' => (int) $orderBy],
            );
        }

        Flux::toast('Ensemble order saved.');
    }

    public function addUploadFile(): void
    {
        $validated = $this->validate([
            'new_upload_file_name' => ['required', 'string', 'max:100'],
        ]);

        $nextOrder = ((int) $this->version->uploadFiles()->max('order_by')) + 1;

        $uploadFile = $this->version->uploadFiles()->create([
            'name' => $validated['new_upload_file_name'],
            'order_by' => $nextOrder,
        ]);

        $this->upload_files[$uploadFile->id] = ['name' => $uploadFile->name, 'order_by' => $uploadFile->order_by];
        $this->new_upload_file_name = '';
        $this->resetValidation('new_upload_file_name');

        Flux::toast("\"{$uploadFile->name}\" added to expected uploads.");
    }

    public function saveUploadFiles(): void
    {
        $this->validate([
            'upload_files' => ['array'],
            'upload_files.*.name' => ['required', 'string', 'max:100'],
            'upload_files.*.order_by' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        foreach ($this->upload_files as $id => $row) {
            VersionUploadFile::where('id', $id)->where('version_id', $this->version->id)->update([
                'name' => $row['name'],
                'order_by' => (int) $row['order_by'],
            ]);
        }

        Flux::toast('Expected upload files saved.');
    }

    public function removeUploadFile(int $id): void
    {
        VersionUploadFile::where('id', $id)->where('version_id', $this->version->id)->delete();

        unset($this->upload_files[$id]);

        Flux::toast('Upload file removed.');
    }

    public function uploadFileOrderColor(int $orderBy): string
    {
        $index = min(max($orderBy, 1), count(self::UPLOAD_FILE_ORDER_COLORS)) - 1;

        return self::UPLOAD_FILE_ORDER_COLORS[$index];
    }

    public function assignRole(VersionRoleAssignmentService $service, VersionReadiness $readiness): void
    {
        $validated = $this->validate([
            'assign_user_id' => ['required', 'integer', 'exists:users,id'],
            'assign_role' => ['required', 'string', 'in:'.implode(',', $service->assignableRoleNames())],
        ]);

        $targetUser = User::findOrFail($validated['assign_user_id']);

        if ($validated['assign_role'] === 'Registration Manager' && $service->hasRegistrationManager($this->version, exceptUserId: $targetUser->id)) {
            $this->addError('assign_role', 'A Registration Manager is already assigned to this Version — remove them first.');

            return;
        }

        if ($validated['assign_role'] === 'Rehearsal Manager') {
            if (! $this->hasMultipleEnsembles()) {
                $ensembleIds = null;
            } elseif ($this->assign_rehearsal_all) {
                $ensembleIds = null;
            } else {
                $ensembleIds = $this->validatedEnsembleIds($this->assign_rehearsal_ensemble_ids, 'assign_rehearsal_ensemble_ids');

                if ($ensembleIds === null) {
                    return;
                }
            }

            $service->assignRehearsalManager(Auth::user(), $this->version, $targetUser, $ensembleIds);
        } else {
            $service->assignRole(Auth::user(), $this->version, $targetUser, $validated['assign_role']);
        }

        $readiness->markSectionReviewed($this->version, 'roles', Auth::user());

        $this->assign_search = '';
        $this->assign_user_id = null;
        $this->assign_role = '';
        $this->assign_rehearsal_all = false;
        $this->assign_rehearsal_ensemble_ids = [];
        $this->resetValidation();

        Flux::toast("{$targetUser->name} assigned as {$validated['assign_role']}.");
    }

    public function selectAssignUser(int $userId): void
    {
        $user = User::findOrFail($userId);

        $this->assign_user_id = $user->id;
        $this->assign_search = $user->name;
    }

    public function clearAssignSelection(): void
    {
        $this->assign_user_id = null;
        $this->assign_search = '';
    }

    /**
     * @return Collection<int, User>
     */
    private function assignSearchResults(): Collection
    {
        $term = trim($this->assign_search);

        if ($term === '' || $this->assign_user_id !== null) {
            return collect();
        }

        return User::query()
            ->where('name', 'like', "%{$term}%")
            ->orderBy('name')
            ->limit(8)
            ->get();
    }

    public function revokeRole(VersionRoleAssignmentService $service, int $userId, string $role): void
    {
        $targetUser = User::findOrFail($userId);

        $service->revokeRole(Auth::user(), $this->version, $targetUser, $role);

        Flux::toast("{$targetUser->name} removed as {$role}.");
    }

    /**
     * Opens the Edit ensembles modal for Rehearsal Manager $userId,
     * pre-filled with the Ensembles they cover now.
     */
    public function editRehearsalEnsembles(VersionRoleAssignmentService $service, int $userId): void
    {
        abort_unless($service->canManageVersionRoles(Auth::user(), $this->version), 403);

        $targetUser = User::findOrFail($userId);
        $current = $service->rehearsalManagerEnsembleIds($targetUser, $this->version);

        $this->rehearsal_user_id = $targetUser->id;
        $this->rehearsal_user_name = $targetUser->name;
        $this->rehearsal_all = $current === null;
        $this->rehearsal_ensemble_ids = array_map(strval(...), $current ?? []);
        $this->resetErrorBag();
    }

    public function saveRehearsalEnsembles(VersionRoleAssignmentService $service): void
    {
        abort_unless($service->canManageVersionRoles(Auth::user(), $this->version), 403);
        abort_if($this->rehearsal_user_id === null, 400);

        $ensembleIds = null;

        if (! $this->rehearsal_all) {
            $ensembleIds = $this->validatedEnsembleIds($this->rehearsal_ensemble_ids, 'rehearsal_ensemble_ids');

            if ($ensembleIds === null) {
                return;
            }
        }

        $targetUser = User::findOrFail($this->rehearsal_user_id);
        $service->updateRehearsalManagerEnsembles(Auth::user(), $this->version, $targetUser, $ensembleIds);

        $this->modal('rehearsal-ensembles-form')->close();
        $this->rehearsal_user_id = null;

        Flux::toast("{$targetUser->name}'s ensembles updated.", variant: 'success');
    }

    private function hasMultipleEnsembles(): bool
    {
        return $this->version->event->ensembles()->count() > 1;
    }

    /**
     * The checked ensemble ids, if at least one is checked and all belong to
     * this Event; otherwise adds an error on $field and returns null.
     *
     * @param  list<int|string>  $checked
     * @return list<int>|null
     */
    private function validatedEnsembleIds(array $checked, string $field): ?array
    {
        $ids = array_values(array_unique(array_map(intval(...), $checked)));
        $eventEnsembleIds = $this->version->event->ensembles()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($ids === [] || array_diff($ids, $eventEnsembleIds) !== []) {
            $this->addError($field, 'Choose All ensembles or at least one ensemble.');

            return null;
        }

        return $ids;
    }

    /**
     * Opens the mail-to address modal for the Registration Manager
     * $userId — pre-filled from any existing version_mail_to_addresses row,
     * or defaulted (recipient name = the user's own name, everything else
     * blank) if none exists yet. See §5.12.
     */
    public function editMailToAddress(int $userId): void
    {
        $targetUser = User::findOrFail($userId);
        $existing = VersionMailToAddress::where('version_id', $this->version->id)
            ->where('user_id', $userId)
            ->first();

        $this->mailto_user_id = $userId;

        if ($existing !== null) {
            $this->mailto_recipient_name = $existing->recipient_name;
            $this->mailto_organization_line = $existing->organization_line ?? '';
            $this->mailto_address_line1 = $existing->address_line1;
            $this->mailto_address_line2 = $existing->address_line2 ?? '';
            $this->mailto_city = $existing->city;
            $this->mailto_geostate_id = $existing->geostate_id;
            $this->mailto_zip = $existing->zip;
        } else {
            $this->mailto_recipient_name = $targetUser->name;
            $this->mailto_organization_line = '';
            $this->mailto_address_line1 = '';
            $this->mailto_address_line2 = '';
            $this->mailto_city = '';
            $this->mailto_geostate_id = null;
            $this->mailto_zip = '';
        }

        $this->resetErrorBag();
    }

    public function saveMailToAddress(VersionRoleAssignmentService $service, VersionReadiness $readiness): void
    {
        abort_unless($service->canManageVersionRoles(Auth::user(), $this->version), 403);
        abort_if($this->mailto_user_id === null, 400);

        $validated = $this->validate([
            'mailto_recipient_name' => ['required', 'string', 'max:255'],
            'mailto_organization_line' => ['nullable', 'string', 'max:255'],
            'mailto_address_line1' => ['required', 'string', 'max:255'],
            'mailto_address_line2' => ['nullable', 'string', 'max:255'],
            'mailto_city' => ['required', 'string', 'max:255'],
            'mailto_geostate_id' => ['required', 'integer', 'exists:geostates,id'],
            'mailto_zip' => ['required', 'string', 'max:20'],
        ]);

        VersionMailToAddress::updateOrCreate(
            ['version_id' => $this->version->id, 'user_id' => $this->mailto_user_id],
            [
                'recipient_name' => $validated['mailto_recipient_name'],
                'organization_line' => $validated['mailto_organization_line'] !== '' ? $validated['mailto_organization_line'] : null,
                'address_line1' => $validated['mailto_address_line1'],
                'address_line2' => $validated['mailto_address_line2'] !== '' ? $validated['mailto_address_line2'] : null,
                'city' => $validated['mailto_city'],
                'geostate_id' => $validated['mailto_geostate_id'],
                'zip' => $validated['mailto_zip'],
            ],
        );

        $this->mailto_user_id = null;
        $this->modal('mailto-address-form')->close();

        $readiness->markSectionReviewed($this->version, 'roles', Auth::user());

        Flux::toast('Mail-to address saved.', variant: 'success');
    }

    public function render(VersionRoleAssignmentService $service, VersionReadiness $readiness): View
    {
        $applicationPreviewData = CandidateApplicationData::placeholder($this->version);

        return view('livewire.events.version-edit', [
            // fresh(): $this->version carries relations loaded at mount, which
            // a save earlier in this request may have made stale.
            'readinessSummary' => $readiness->summary($readiness->evaluate($this->version->fresh())),
            'statuses' => EventStatus::cases(),
            'auditionTypes' => AuditionType::cases(),
            'applicationTypes' => ApplicationType::cases(),
            'uploadTypes' => UploadType::cases(),
            'scoreOrders' => ScoreOrder::cases(),
            'cutoffStrategies' => CutoffStrategy::cases(),
            'pitchVisibilities' => PitchFileVisibility::cases(),
            'dateTypes' => VersionDateType::cases(),
            'gradeOptions' => range(4, 12),
            'counties' => County::orderBy('name')->get(),
            'geostates' => Geostate::orderBy('name')->get(),
            'eventEnsembles' => $this->version->event->ensembles()->orderBy('name')->get()
                ->sortBy(fn ($ensemble) => $this->ensemble_order[$ensemble->id] ?? PHP_INT_MAX)
                ->values(),
            'roleAssignments' => $service->assignmentsForVersion($this->version),
            'rehearsalScopes' => $service->rehearsalManagerScopes($this->version),
            'canManageRoles' => $service->canManageVersionRoles(Auth::user(), $this->version),
            'assignableRoles' => $service->assignableRoleNames(),
            'assignSearchResults' => $this->assignSearchResults(),
            'obligationPreviewBody' => VersionObligation::mergeTokens($this->obligation_body, $this->version),
            'applicationPreviewData' => $applicationPreviewData,
            'applicationPreviewStudentBody' => VersionApplication::mergeTokens($this->student_endorsement_body, $applicationPreviewData),
            'applicationPreviewParentBody' => VersionApplication::mergeTokens($this->parent_endorsement_body, $applicationPreviewData),
            'applicationPreviewTeacherBody' => $this->teacher_principal_endorsement_body !== ''
                ? VersionApplication::mergeTokens($this->teacher_principal_endorsement_body, $applicationPreviewData)
                : null,
            'applicationPreviewScheduleBody' => $this->schedule_body !== ''
                ? VersionApplication::mergeTokens($this->schedule_body, $applicationPreviewData)
                : null,
            'applicationPreviewPoliciesBody' => $this->policies_body !== ''
                ? VersionApplication::mergeTokens($this->policies_body, $applicationPreviewData)
                : null,
        ]);
    }
}
