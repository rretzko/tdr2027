<?php

declare(strict_types=1);

namespace App\Livewire\Registrations;

use App\Concerns\GuardsAcceptedObligations;
use App\Concerns\HasCandidateChecklist;
use App\Enums\ApplicationType;
use App\Enums\AuditionType;
use App\Enums\CandidateStatus;
use App\Enums\CandidateUploadStatus;
use App\Enums\EmergencyContactRelationship;
use App\Enums\FeeType;
use App\Enums\PaymentType;
use App\Enums\PitchFileVisibility;
use App\Enums\UploadType;
use App\Enums\VoicePartRecordingDecision;
use App\Exceptions\VoicePartChangeRefusedException;
use App\Models\Candidate;
use App\Models\CandidateUploadFile;
use App\Models\EmergencyContact;
use App\Models\PaymentTransaction;
use App\Models\Recording;
use App\Models\Teacher;
use App\Models\TeacherFeeCollection;
use App\Models\Version;
use App\Models\VersionApplication;
use App\Models\VersionInvitation;
use App\Models\VersionPitchFile;
use App\Models\VersionUploadFile;
use App\Models\VoicePart;
use App\Services\AuditionCapService;
use App\Services\CandidateFeeCalculator;
use App\Services\CandidateFeeLedger;
use App\Services\CandidateService;
use App\Services\CoTeacherAccessService;
use App\Services\Payments\CheckoutInProgressGuard;
use App\Services\Payments\PaymentGatewayFactory;
use App\Services\Payments\PendingCheckoutConfirmer;
use App\Services\RecordingReviewService;
use App\Services\VoicePartChangeService;
use App\Support\CandidateApplicationData;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.layouts.app')]
class CandidateDetail extends Component
{
    use GuardsAcceptedObligations;
    use HasCandidateChecklist;
    use WithFileUploads;

    public Version $version;

    public Candidate $candidate;

    // Program name
    public string $program_name = '';

    // Student form
    public string $edit_first_name = '';

    public string $edit_last_name = '';

    public string $edit_voice_part_id = '';

    /**
     * The Candidate's stored voice part name when it isn't one the
     * student's grade is offered (e.g. legacy "Soprano" on a 10th grader) —
     * the select can't display it, so the modal names it in a callout.
     */
    public ?string $edit_voice_part_invalid_name = null;

    public string $edit_birthday = '';

    public string $edit_height = '';

    // Home address form
    public string $edit_home_address1 = '';

    public string $edit_home_address2 = '';

    public string $edit_home_city = '';

    public string $edit_home_geo_state = '';

    public string $edit_home_zip_code = '';

    // Emergency contact form
    public ?int $editingEmergencyContactId = null;

    public string $ec_name = '';

    public string $ec_relationship = '';

    public string $ec_cell_phone = '';

    public string $ec_home_phone = '';

    public string $ec_email = '';

    // Recording upload form
    public ?int $uploadingVersionUploadFileId = null;

    public $newRecordingFile = null;

    /** The part named in the open upload modal; a change since then refuses the save. */
    #[Locked]
    public ?int $uploadVoicePartId = null;

    public bool $recording_part_attested = false;

    // The answer to "do the recordings match the new voice part?"
    public string $recording_decision = '';

    // Recording approval modal — what the teacher was shown, so approval
    // can't land on a part or file that changed since.
    #[Locked]
    public ?int $reviewingUploadId = null;

    #[Locked]
    public ?int $reviewVoicePartId = null;

    #[Locked]
    public ?string $reviewUrl = null;

    // Payment form
    public string $payment_fee_type = 'registration';

    public string $payment_type = '';

    public string $payment_amount = '';

    public string $payment_reference_number = '';

    public string $payment_comments = '';

    public string $payment_paid_at = '';

    public function mount(Version $version, Candidate $candidate, CoTeacherAccessService $coTeacherAccess): void
    {
        abort_if($candidate->version_id !== $version->id, 404);
        abort_unless($coTeacherAccess->canAccessCandidate($this->teacher(), $candidate), 403);

        // Obligations standing belongs to the candidate's own recorded
        // teacher (candidate->teacher_id), not the viewer — a co-teacher
        // granted access here may hold no VersionInvitation of their own for
        // this Version at all (docs/plans/co-teacher-definition.md §3).
        $invitation = VersionInvitation::where('version_id', $version->id)
            ->where('teacher_id', $candidate->teacher_id)
            ->first();

        if ($this->redirectUnlessObligationsAccepted($version, $invitation)) {
            return;
        }

        $this->version = $version;
        $this->candidate = $candidate->load([
            'student.user',
            'student.homeAddress',
            'student.emergencyContacts',
            'voicePart',
        ]);

        $this->program_name = $candidate->program_name;
    }

    public function editProgramName(): void
    {
        $this->program_name = $this->candidate->program_name;
        $this->resetErrorBag('program_name');
        $this->modal('edit-program-name')->show();
    }

    public function saveProgramName(CandidateService $candidates): void
    {
        $this->validate(['program_name' => ['required', 'string', 'max:255']]);

        $this->candidate->update(['program_name' => $this->program_name]);
        $candidates->recalculateStatus(
            $this->candidate->refresh(),
            $this->checklistDefs($this->version),
        );

        $this->modal('edit-program-name')->close();

        Flux::toast('Program name saved.');
    }

    public function editStudent(): void
    {
        $student = $this->candidate->student;
        $this->edit_first_name = $student->user->first_name;
        $this->edit_last_name = $student->user->last_name;
        // Sourced from the Candidate, not the Student — this is this
        // registration's voice part, which can differ from whatever the
        // Student's general profile has on file.
        // A voice part the grade isn't offered has no option in the select,
        // so the browser would display (and Save would submit) the first
        // option instead. Clear it so the teacher must choose deliberately.
        $isOffered = $this->version->availableVoicePartsForGrade($student->grade)
            ->contains('id', $this->candidate->voice_part_id);
        $this->edit_voice_part_id = $isOffered ? (string) $this->candidate->voice_part_id : '';
        $this->edit_voice_part_invalid_name = $isOffered ? null : ($this->candidate->voicePart->name ?? 'None');
        $this->recording_decision = '';
        $this->resetErrorBag('recording_decision');
        $this->modal('confirm-voice-part')->close();
        $this->edit_birthday = (string) $student->getRawOriginal('birthday');
        $this->edit_height = $student->height !== null ? (string) $student->height : '';
        $this->resetErrorBag(['edit_first_name', 'edit_last_name', 'edit_voice_part_id', 'edit_birthday', 'edit_height']);
        $this->modal('edit-student')->show();
    }

    public function confirmVoicePart(int $voicePartId): void
    {
        abort_if($this->version->registrationClosedToTeachers(), 403);
        abort_if($this->candidate->voice_part_id !== $voicePartId, 409, 'The voice part has changed. Please reload the page.');
        abort_unless($this->version->availableVoicePartsForGrade($this->candidate->student->grade)->contains('id', $voicePartId), 422);

        $this->candidate->update(['voice_part_confirmed_at' => now()]);
        $this->modal('confirm-voice-part')->close();

        Flux::toast("Voice part confirmed: {$this->candidate->voicePart->name}.", variant: 'success');
    }

    public function saveStudent(CandidateService $candidates, VoicePartChangeService $changes): void
    {
        // Past the teacher cut-off the voice part is read-only: changing it
        // moves the candidate to another Room's roster. Event Managers fix
        // voice parts through Voice Part Audit or Tab Room instead.
        $voicePartLocked = $this->version->registrationClosedToTeachers();

        $partChanged = ! $voicePartLocked && (int) $this->edit_voice_part_id !== $this->candidate->voice_part_id;

        $this->validate([
            'edit_first_name' => ['required', 'string', 'max:255', "regex:/^[\pL\s'-]+$/u"],
            'edit_last_name' => ['required', 'string', 'max:255', "regex:/^[\pL\s'-]+$/u"],
            ...($voicePartLocked ? [] : [
                'edit_voice_part_id' => ['required', 'integer', Rule::in($this->version->availableVoicePartsForGrade($this->candidate->student->grade)->pluck('id')->all())],
            ]),
            'recording_decision' => $partChanged && $this->candidate->hasRecordings()
                ? ['required', Rule::in(VoicePartRecordingDecision::answers())]
                : ['nullable'],
            'edit_birthday' => [
                'nullable', 'date',
                'before_or_equal:'.now()->subYears(9)->format('Y-m-d'),
                'after:'.now()->subYears(20)->format('Y-m-d'),
            ],
            'edit_height' => ['nullable', 'integer', 'min:30', 'max:84'],
        ], [
            'recording_decision.required' => 'Please say whether the recordings match the new voice part.',
        ]);

        if ($partChanged) {
            try {
                $changes->change(
                    $this->candidate,
                    VoicePart::findOrFail((int) $this->edit_voice_part_id),
                    VoicePartRecordingDecision::tryFrom($this->recording_decision) ?? VoicePartRecordingDecision::Match,
                    (int) Auth::id(),
                );
            } catch (VoicePartChangeRefusedException $e) {
                $this->addError('edit_voice_part_id', $e->getMessage());

                return;
            }
        }

        $this->candidate->student->user->update([
            'first_name' => $this->edit_first_name,
            'last_name' => $this->edit_last_name,
        ]);

        $this->candidate->student->update([
            'birthday' => $this->edit_birthday !== '' ? $this->edit_birthday : null,
            'height' => $this->edit_height !== '' ? (int) $this->edit_height : null,
        ]);

        $candidates->recalculateStatus(
            $this->candidate->refresh(),
            $this->checklistDefs($this->version),
        );

        $this->modal('edit-student')->close();

        Flux::toast('Student info saved.');
    }

    public function editHomeAddress(): void
    {
        $homeAddress = $this->candidate->student->homeAddress;
        $this->edit_home_address1 = $homeAddress !== null ? $homeAddress->address1 : '';
        $this->edit_home_address2 = $homeAddress !== null ? ($homeAddress->address2 ?? '') : '';
        $this->edit_home_city = $homeAddress !== null ? $homeAddress->city : '';
        $this->edit_home_geo_state = $homeAddress !== null ? $homeAddress->geo_state : '';
        $this->edit_home_zip_code = $homeAddress !== null ? $homeAddress->zip_code : '';
        $this->resetErrorBag(['edit_home_address1', 'edit_home_address2', 'edit_home_city', 'edit_home_geo_state', 'edit_home_zip_code']);
        $this->modal('edit-home-address')->show();
    }

    public function saveHomeAddress(CandidateService $candidates): void
    {
        $this->validate([
            'edit_home_address1' => ['required', 'string', 'max:255'],
            'edit_home_address2' => ['nullable', 'string', 'max:255'],
            'edit_home_city' => ['required', 'string', 'max:255'],
            'edit_home_geo_state' => ['required', 'string', 'max:2'],
            'edit_home_zip_code' => ['required', 'string', 'max:10'],
        ]);

        $this->candidate->student->homeAddress()->updateOrCreate([], [
            'address1' => $this->edit_home_address1,
            'address2' => $this->edit_home_address2 !== '' ? $this->edit_home_address2 : null,
            'city' => $this->edit_home_city,
            'geo_state' => $this->edit_home_geo_state,
            'zip_code' => $this->edit_home_zip_code,
        ]);

        $candidates->recalculateStatus(
            $this->candidate->load('student.homeAddress')->refresh(),
            $this->checklistDefs($this->version),
        );

        $this->modal('edit-home-address')->close();

        Flux::toast('Home address saved.');
    }

    public function addEmergencyContact(): void
    {
        $this->editingEmergencyContactId = null;
        $this->ec_name = '';
        $this->ec_relationship = '';
        $this->ec_cell_phone = '';
        $this->ec_home_phone = '';
        $this->ec_email = '';
        $this->resetErrorBag(['ec_name', 'ec_relationship', 'ec_cell_phone', 'ec_home_phone', 'ec_email']);
        $this->modal('add-emergency-contact')->show();
    }

    public function editEmergencyContact(int $emergencyContactId): void
    {
        $ec = EmergencyContact::where('id', $emergencyContactId)
            ->where('student_id', $this->candidate->student_id)
            ->first();

        abort_if($ec === null, 404);

        $this->editingEmergencyContactId = $ec->id;
        $this->ec_name = $ec->name;
        $this->ec_relationship = (string) $ec->getRawOriginal('relationship');
        $this->ec_cell_phone = $ec->cell_phone ?? '';
        $this->ec_home_phone = $ec->home_phone ?? '';
        $this->ec_email = $ec->email ?? '';
        $this->resetErrorBag(['ec_name', 'ec_relationship', 'ec_cell_phone', 'ec_home_phone', 'ec_email']);
        $this->modal('add-emergency-contact')->show();
    }

    public function saveEmergencyContact(CandidateService $candidates): void
    {
        $this->validate([
            'ec_name' => ['required', 'string', 'max:255'],
            'ec_relationship' => ['required', 'string', 'in:'.implode(',', array_column(EmergencyContactRelationship::cases(), 'value'))],
            // Cell/email are only mandatory when this Version's config
            // requires them (versions.emergency_contact_cell/email) — the
            // rest of the app (HasCandidateChecklist) is conditional on the
            // same two flags, and emergency_contacts.cell_phone/email are
            // nullable columns precisely because most Versions don't require
            // both.
            'ec_cell_phone' => [(bool) $this->version->emergency_contact_cell ? 'required' : 'nullable', 'string', 'max:30'],
            'ec_home_phone' => ['nullable', 'string', 'max:30'],
            'ec_email' => [(bool) $this->version->emergency_contact_email ? 'required' : 'nullable', 'email', 'max:255'],
        ]);

        $attributes = [
            'name' => $this->ec_name,
            'relationship' => $this->ec_relationship,
            'cell_phone' => $this->ec_cell_phone ?: null,
            'home_phone' => $this->ec_home_phone ?: null,
            'email' => $this->ec_email ?: null,
        ];

        if ($this->editingEmergencyContactId !== null) {
            $ec = EmergencyContact::where('id', $this->editingEmergencyContactId)
                ->where('student_id', $this->candidate->student_id)
                ->first();

            abort_if($ec === null, 404);

            $ec->update($attributes);
        } else {
            // EmergencyContactObserver::created() links it to this (and any
            // other unlinked) candidate of the student.
            $ec = EmergencyContact::create(['student_id' => $this->candidate->student_id, ...$attributes]);
        }

        $this->editingEmergencyContactId = null;
        $this->ec_name = '';
        $this->ec_relationship = '';
        $this->ec_cell_phone = '';
        $this->ec_home_phone = '';
        $this->ec_email = '';
        $this->resetValidation(['ec_name', 'ec_relationship', 'ec_cell_phone', 'ec_home_phone', 'ec_email']);

        $candidates->recalculateStatus(
            $this->candidate->load('student.emergencyContacts')->refresh(),
            $this->checklistDefs($this->version),
        );

        $this->modal('add-emergency-contact')->close();

        Flux::toast("{$ec->name} saved as emergency contact.");
    }

    public function viewApplication(): void
    {
        $this->modal('view-application')->show();
    }

    public function toggleApplicationCertified(CandidateService $candidates): void
    {
        if ($this->version->getRawOriginal('application_type') !== ApplicationType::Pdf->value) {
            return;
        }

        if ($this->candidate->application_certified_at === null) {
            $this->candidate->update([
                'application_certified_at' => now(),
                'application_certified_by_user_id' => Auth::id(),
            ]);
        } else {
            $this->candidate->update([
                'application_certified_at' => null,
                'application_certified_by_user_id' => null,
            ]);
        }

        $candidates->recalculateStatus($this->candidate->refresh(), $this->checklistDefs($this->version));

        Flux::toast('Application certification updated.');
    }

    public function toggleApplicationCandidateSigned(CandidateService $candidates): void
    {
        if ($this->version->getRawOriginal('application_type') !== ApplicationType::EApplication->value) {
            return;
        }

        $this->candidate->update([
            'application_candidate_signed_at' => $this->candidate->application_candidate_signed_at === null ? now() : null,
        ]);

        $candidates->recalculateStatus($this->candidate->refresh(), $this->checklistDefs($this->version));

        Flux::toast('Candidate signature status updated.');
    }

    public function toggleApplicationParentSigned(CandidateService $candidates): void
    {
        if ($this->version->getRawOriginal('application_type') !== ApplicationType::EApplication->value) {
            return;
        }

        $this->candidate->update([
            'application_parent_signed_at' => $this->candidate->application_parent_signed_at === null ? now() : null,
        ]);

        $candidates->recalculateStatus($this->candidate->refresh(), $this->checklistDefs($this->version));

        Flux::toast('Parent signature status updated.');
    }

    public function uploadRecording(int $versionUploadFileId): void
    {
        // Past the teacher cut-off recordings are read-only, same as the
        // voice part: changing them changes what judges hear and can drop a
        // Registered candidate to Pending with no way back.
        abort_if($this->version->registrationClosedToTeachers(), 403);

        if ($this->candidate->needsVoicePartConfirmation()) {
            $this->modal('confirm-voice-part')->show();

            return;
        }

        $this->uploadVoicePartId = $this->candidate->voice_part_id;
        $this->recording_part_attested = false;
        $this->resetErrorBag('recording_part_attested');
        $this->uploadingVersionUploadFileId = $versionUploadFileId;
        $this->newRecordingFile = null;
        $this->resetErrorBag('newRecordingFile');
        $this->modal('upload-recording')->show();
    }

    public function saveRecording(CandidateService $candidates, RecordingReviewService $review): void
    {
        abort_if($this->candidate->needsVoicePartConfirmation(), 403);
        // Past the teacher cut-off recordings are read-only, same as the
        // voice part: changing them changes what judges hear and can drop a
        // Registered candidate to Pending with no way back.
        abort_if($this->version->registrationClosedToTeachers(), 403);

        $this->validate([
            // extensions:, not mimes: — a real .m4a file's detected MIME
            // type is frequently video/mp4 (it shares the ISO-BMFF/MP4
            // container with video), which mimes:'s MIME-to-extension
            // round-trip rejects even though the extension is legitimate.
            // extensions: checks the file's actual extension directly,
            // per Laravel's own docs recommendation for exactly this case.
            'newRecordingFile' => ['required', 'file', 'extensions:'.$this->allowedRecordingExtensions(), 'max:51200'],
            'recording_part_attested' => ['accepted'],
        ], [
            'recording_part_attested.accepted' => 'Please confirm which voice part this recording is.',
        ]);

        if ($this->uploadVoicePartId !== $this->candidate->voice_part_id) {
            $this->addError('newRecordingFile', 'The voice part changed while this was open. Please close this window and upload again.');

            return;
        }

        $slot = VersionUploadFile::where('id', $this->uploadingVersionUploadFileId)
            ->where('version_id', $this->version->id)
            ->firstOrFail();

        // Read/analyze the file before ->store() moves it, and independent
        // of anything actually landing in S3 — a rudimentary, non-blocking
        // assist (filename-vs-slot mismatch + a per-slot duration outlier
        // check), never an automatic reject.
        $reviewResult = $review->evaluate($this->newRecordingFile, $slot, $this->version->uploadFiles);

        $existing = CandidateUploadFile::where('candidate_id', $this->candidate->id)
            ->where('version_upload_file_id', $this->uploadingVersionUploadFileId)
            ->first();

        $path = $this->newRecordingFile->store("candidateUploads/{$this->candidate->id}", 's3');

        if ($existing !== null) {
            // A previously-approved file being replaced has a synced
            // `recordings` row pointing at the now-superseded audio — it
            // must go too, or a judge could score against stale content.
            if ($existing->getRawOriginal('status') === CandidateUploadStatus::Approved->value) {
                $this->removeSyncedRecording($existing);
            }

            $previousUrl = $existing->url;
            $existing->update([
                'url' => $path,
                'voice_part_id' => $this->uploadVoicePartId,
                'uploaded_by_user_id' => Auth::id(),
                ...$reviewResult,
                // A re-upload (including replacing an already-approved file)
                // reverts to pending — the prior decision no longer applies
                // to different content.
                'status' => CandidateUploadStatus::Pending->value,
                'uploaded_at' => now(),
                'decided_at' => null,
                'decided_by_user_id' => null,
            ]);
            Storage::disk('s3')->delete($previousUrl);
        } else {
            CandidateUploadFile::create([
                'candidate_id' => $this->candidate->id,
                'version_upload_file_id' => $this->uploadingVersionUploadFileId,
                'voice_part_id' => $this->uploadVoicePartId,
                'uploaded_by_user_id' => Auth::id(),
                'url' => $path,
                ...$reviewResult,
                'status' => CandidateUploadStatus::Pending->value,
                'uploaded_at' => now(),
            ]);
        }

        $this->uploadingVersionUploadFileId = null;
        $this->newRecordingFile = null;

        $candidates->recalculateStatus(
            $this->candidate->load('uploadFiles')->refresh(),
            $this->checklistDefs($this->version),
        );

        $this->modal('upload-recording')->close();

        Flux::toast(
            $reviewResult['flagged_at'] !== null
                ? 'Recording uploaded — flagged for your review, see below.'
                : 'Recording uploaded.',
            variant: $reviewResult['flagged_at'] !== null ? 'warning' : 'success',
        );
    }

    /**
     * Opens the approval modal: the recording beside the pitch files for
     * the candidate's voice part.
     */
    public function reviewRecording(int $candidateUploadFileId): void
    {
        abort_if($this->version->registrationClosedToTeachers(), 403);

        $upload = CandidateUploadFile::where('id', $candidateUploadFileId)
            ->where('candidate_id', $this->candidate->id)
            ->firstOrFail();

        $this->reviewingUploadId = $upload->id;
        $this->reviewVoicePartId = $this->candidate->voice_part_id;
        $this->reviewUrl = $upload->url;
        $this->modal('review-recording')->show();
    }

    /**
     * The candidate's pitch files for the recording being reviewed: those
     * named for its slot when there are any, otherwise all of them.
     *
     * @return Collection<int, VersionPitchFile>
     */
    private function reviewPitchFiles(?CandidateUploadFile $upload): Collection
    {
        $visible = in_array(
            $this->version->getRawOriginal('pitch_file_visibility'),
            [PitchFileVisibility::Both->value, PitchFileVisibility::Teacher->value],
            true,
        );

        if ($upload === null || ! $visible) {
            return new Collection;
        }

        $pitchFiles = $this->version->pitchFilesForVoicePart($this->candidate->voice_part_id)->toBase();
        $slotName = mb_strtolower(trim($upload->versionUploadFile->name));
        $forSlot = $pitchFiles->filter(fn (VersionPitchFile $file): bool => mb_strtolower(trim($file->name)) === $slotName);

        return ($forSlot->isNotEmpty() ? $forSlot : $pitchFiles)->values();
    }

    public function approveRecording(int $candidateUploadFileId, CandidateService $candidates): void
    {
        // Past the teacher cut-off recordings are read-only, same as the
        // voice part: changing them changes what judges hear and can drop a
        // Registered candidate to Pending with no way back.
        abort_if($this->version->registrationClosedToTeachers(), 403);

        $upload = CandidateUploadFile::where('id', $candidateUploadFileId)
            ->where('candidate_id', $this->candidate->id)
            ->first();

        abort_if($upload === null, 404);

        if ($this->reviewingUploadId === $upload->id
            && ($this->reviewVoicePartId !== $this->candidate->voice_part_id || $this->reviewUrl !== $upload->url)) {
            $this->modal('review-recording')->close();
            Flux::toast('The voice part or the recording changed while this was open. Please review it again.', variant: 'warning');

            return;
        }

        $decidedAt = now();
        $upload->update([
            'status' => CandidateUploadStatus::Approved->value,
            // Approving states that the recording is of this voice part.
            'voice_part_id' => $this->candidate->voice_part_id,
            'decided_at' => $decidedAt,
            'decided_by_user_id' => Auth::id(),
        ]);

        // Sync into `recordings` — the only table the Adjudication/judging
        // workflow ever reads from — so an approved upload is actually
        // visible to a judge scoring this Candidate. Only approved uploads
        // are synced; file_type is matched against score_categories.description
        // case-insensitively by AdjudicationService::recordingsForCandidate().
        Recording::updateOrCreate(
            [
                'version_id' => $this->candidate->version_id,
                'candidate_id' => $this->candidate->id,
                'file_type' => $upload->versionUploadFile->name,
            ],
            [
                'uploaded_by' => $upload->uploaded_by_user_id,
                'voice_part_id' => $this->candidate->voice_part_id,
                'approved_at' => $decidedAt,
                'approved_by' => Auth::id(),
                'url' => $upload->url,
            ],
        );

        $candidates->recalculateStatus(
            $this->candidate->load('uploadFiles')->refresh(),
            $this->checklistDefs($this->version),
        );

        $this->reviewingUploadId = null;
        $this->modal('review-recording')->close();

        Flux::toast("Recording approved as {$this->candidate->voicePart->name}.", variant: 'success');
    }

    public function rejectRecording(int $candidateUploadFileId, CandidateService $candidates): void
    {
        // Past the teacher cut-off recordings are read-only, same as the
        // voice part: changing them changes what judges hear and can drop a
        // Registered candidate to Pending with no way back.
        abort_if($this->version->registrationClosedToTeachers(), 403);

        $upload = CandidateUploadFile::where('id', $candidateUploadFileId)
            ->where('candidate_id', $this->candidate->id)
            ->first();

        abort_if($upload === null, 404);

        // Covers both "reject a pending upload" and "remove a previously
        // approved one" — either way, any synced `recordings` row for this
        // slot must go too.
        $this->removeSyncedRecording($upload);

        // Rejecting deletes the file outright and re-opens the slot for
        // another upload — it is never a stored third status.
        Storage::disk('s3')->delete($upload->url);
        $upload->delete();

        $candidates->recalculateStatus(
            $this->candidate->load('uploadFiles')->refresh(),
            $this->checklistDefs($this->version),
        );

        Flux::toast('Recording rejected and removed.');
    }

    private function removeSyncedRecording(CandidateUploadFile $upload): void
    {
        Recording::where('version_id', $this->candidate->version_id)
            ->where('candidate_id', $this->candidate->id)
            ->where('file_type', $upload->versionUploadFile->name)
            ->delete();
    }

    private function allowedRecordingExtensions(): string
    {
        return match ($this->version->getRawOriginal('upload_type')) {
            UploadType::Video->value => 'mp4,mov',
            default => 'mp3,wav,m4a',
        };
    }

    /**
     * Redirects to the vendor's hosted checkout for this one Candidate — see
     * epayment-integration.md §2.1/§3. Gated on epayment_teacher and a real
     * vendor being configured on this Version's Event, plus the requested
     * FeeType's own timing/eligibility gate — registration and participation
     * are never combined into one checkout amount.
     */
    public function payNow(PaymentGatewayFactory $factory, CheckoutInProgressGuard $guard, string $feeType): void
    {
        $feeType = FeeType::from($feeType);

        abort_unless($this->version->epaymentTeacherReady(), 403);
        abort_unless(match ($feeType) {
            FeeType::Registration => $this->version->registrationFeePayableByTeacher(),
            FeeType::Participation => $this->version->participationFeePayableOnline(),
            FeeType::Housing => $this->version->housingFeePayable(),
        }, 403);

        $eligibleStates = $this->version->feePayableStates($feeType);
        // getRawOriginal(), not the magic-cast property — Larastan can't
        // infer the enum cast through this method-based casts() return here
        // (cataloged Larastan quirk; see PHPStan-quirks memory).
        $candidateStatus = CandidateStatus::from((string) $this->candidate->getRawOriginal('status'));
        abort_unless(in_array($candidateStatus, $eligibleStates, true), 422);

        // A waived fee is never charged (docs/plans/student-fee-waivers.md) —
        // render() already hides the button; this is the server-side guard.
        abort_if($this->candidate->hasFeeWaived($feeType), 422, 'This fee has been waived by the event.');

        // A stale page or second tab can still post here after the fee is
        // paid; the same balance render() hides the button on is the guard.
        $due = $this->feeDueFlags();
        if (! match ($feeType) {
            FeeType::Registration => $due['registrationFeeDue'],
            FeeType::Participation => $due['participationFeeDue'],
            FeeType::Housing => $due['housingFeeDue'],
        }) {
            Flux::toast("Nothing is due for the {$feeType->label()}.");

            return;
        }

        // A checkout that's paid but not yet confirmed by the vendor's
        // webhook — see CheckoutInProgressGuard.
        $pending = $guard->forCandidate($this->candidate, $feeType);
        if ($pending !== null) {
            Flux::toast(
                "This payment is still being confirmed. If the payment page was closed without paying, you can try again after {$guard->retryAfter($pending)->forDisplay()->format('g:i A')}.",
                variant: 'warning',
            );

            return;
        }

        $gateway = $factory->make($this->version);
        $session = $gateway->createCheckoutSession($this->version, collect([$this->candidate]), $this->teacher(), $feeType);

        $this->redirect($session->redirectUrl, navigate: false);
    }

    /**
     * Which fees this Candidate's Pay buttons are offered for, and any
     * overpayment — shared by render() and payNow()'s server-side guard.
     *
     * @return array{registrationFeeDue: bool, participationFeeDue: bool, housingFeeDue: bool, overpaymentCents: int}
     */
    private function feeDueFlags(): array
    {
        $epaymentTeacherReady = $this->version->epaymentTeacherReady();

        // getRawOriginal(), not the magic-cast property — Larastan can't
        // infer the enum cast through this method-based casts() return here
        // (cataloged Larastan quirk; see PHPStan-quirks memory).
        $candidateStatus = CandidateStatus::from((string) $this->candidate->getRawOriginal('status'));

        // Each fee has its own balance (CandidateFeeLedger); a fully paid or
        // overpaid fee suppresses its own button only.
        $ledger = app(CandidateFeeLedger::class);
        $owed = fn (FeeType $type): bool => $epaymentTeacherReady
            && in_array($candidateStatus, $this->version->feePayableStates($type), true)
            && $ledger->balanceCents($this->version, $this->candidate, $type) > 0;

        $registrationFeeDue = $this->version->registrationFeePayableByTeacher() && $owed(FeeType::Registration);
        $participationFeeDue = $this->version->participationFeePayableOnline() && $owed(FeeType::Participation);
        $housingFeeDue = $this->version->housingFeePayable() && $owed(FeeType::Housing);
        $overpaymentCents = $ledger->overpaymentCents($this->version, $this->candidate);

        return [
            'registrationFeeDue' => $registrationFeeDue,
            'participationFeeDue' => $participationFeeDue,
            'housingFeeDue' => $housingFeeDue,
            'overpaymentCents' => $overpaymentCents,
        ];
    }

    /**
     * Called when the page loads and every 10 seconds while a checkout is
     * being confirmed: asks the vendor directly rather than waiting for its
     * webhook (PendingCheckoutConfirmer).
     */
    public function confirmPendingPayments(CheckoutInProgressGuard $guard, PendingCheckoutConfirmer $confirmer): void
    {
        foreach (FeeType::cases() as $feeType) {
            $pending = $guard->forCandidate($this->candidate, $feeType);

            if ($pending !== null && $confirmer->confirm($pending)) {
                Flux::toast("{$feeType->label()} payment confirmed.", variant: 'success');
            }
        }
    }

    private function defaultPaymentFeeType(): FeeType
    {
        return $this->version->isClosed()
            && $this->candidate->getRawOriginal('status') === CandidateStatus::Accepted->value
            && (int) $this->version->fees?->participation > 0
                ? FeeType::Participation
                : FeeType::Registration;
    }

    public function recordPayment(): void
    {
        $this->payment_fee_type = $this->defaultPaymentFeeType()->value;
        $this->payment_type = '';
        $this->payment_amount = '';
        $this->payment_reference_number = '';
        $this->payment_comments = '';
        $this->payment_paid_at = now()->format('Y-m-d');
        $this->resetErrorBag(['payment_fee_type', 'payment_type', 'payment_amount', 'payment_reference_number', 'payment_comments', 'payment_paid_at']);
        $this->modal('record-payment')->show();
    }

    /**
     * The teacher's own record of fee money a student handed them (check,
     * cash, other) or that they handed back (refund). Internal only: it is
     * NOT money the Version received, so it never touches payment_transactions
     * or any Version balance. It only counts toward what the student still
     * owes (docs/plans/teacher-fee-collections.md). Money the Version received
     * is recorded on Event Manager pages, or arrives through Pay Now.
     */
    public function savePayment(): void
    {
        $validated = $this->validate([
            'payment_fee_type' => ['required', Rule::enum(FeeType::class)],
            'payment_type' => ['required', 'string', Rule::in(array_map(fn (PaymentType $type): string => $type->value, TeacherFeeCollection::PAYMENT_TYPES))],
            'payment_amount' => ['required', 'numeric', 'min:0.01', 'max:99999.99'],
            'payment_reference_number' => ['nullable', 'string', 'max:255'],
            'payment_comments' => ['nullable', 'string', 'max:1000'],
            'payment_paid_at' => ['required', 'date', 'before_or_equal:today'],
        ]);

        // The form always collects a positive amount; a refund is stored
        // negative so it nets against what was collected.
        $amountCents = (int) round(((float) $this->payment_amount) * 100);
        if ($validated['payment_type'] === PaymentType::Refund->value) {
            $amountCents = -$amountCents;
        }

        TeacherFeeCollection::create([
            'candidate_id' => $this->candidate->id,
            'teacher_id' => $this->teacher()->id,
            'fee_type' => $validated['payment_fee_type'],
            'payment_type' => $validated['payment_type'],
            'amount' => $amountCents,
            'reference_number' => $this->payment_reference_number !== '' ? $this->payment_reference_number : null,
            'comments' => $this->payment_comments !== '' ? $this->payment_comments : null,
            'paid_at' => $this->payment_paid_at,
            'recorded_by_user_id' => Auth::id(),
        ]);

        $this->modal('record-payment')->close();

        $type = PaymentType::from($validated['payment_type']);
        $amount = '$'.number_format(abs($amountCents) / 100, 2);
        $name = $this->candidate->student->user->first_name;

        Flux::toast(
            $type === PaymentType::Refund
                ? "Recorded a {$amount} refund to {$name}."
                : "Recorded {$name}'s {$amount} ".mb_strtolower($type->label()).'.',
            variant: 'success',
        );
    }

    /**
     * Removes a collection the acting teacher recorded by mistake. Always
     * offered; a co-teacher's entry is refused with an explanation rather
     * than hidden.
     */
    public function deleteCollection(int $collectionId): void
    {
        $collection = TeacherFeeCollection::where('candidate_id', $this->candidate->id)->find($collectionId);

        if ($collection === null) {
            return;
        }

        if ($collection->teacher_id !== $this->teacher()->id) {
            Flux::toast('Only the teacher who recorded this entry can remove it.', variant: 'danger');

            return;
        }

        $collection->delete();

        Flux::toast('Entry removed.', variant: 'success');
    }

    public function refreshStatus(CandidateService $candidates): void
    {
        $candidates->recalculateStatus(
            $this->candidate->load(['student.homeAddress', 'student.emergencyContacts', 'uploadFiles'])->refresh(),
            $this->checklistDefs($this->version),
        );

        Flux::toast('Status refreshed.');
    }

    public function render(): View
    {
        $this->candidate->load([
            'student.user',
            'student.homeAddress',
            'student.emergencyContacts',
            'voicePart',
            'uploadFiles',
        ]);

        $checklistDefs = $this->checklistDefs($this->version);
        $reviewingUpload = $this->reviewingUploadId !== null
            ? CandidateUploadFile::where('candidate_id', $this->candidate->id)->find($this->reviewingUploadId)
            : null;

        // Checklist-complete but held below Registered by the school's
        // audition-group cap (Version::audition_cap_per_school) — see
        // AuditionCapService and CandidateService::recalculateStatus().
        $checklistComplete = collect($checklistDefs)->every(fn (array $item): bool => ($item['check'])($this->candidate));
        $overAuditionCap = $checklistComplete && ! app(AuditionCapService::class)->isWithinCap($this->candidate);
        $auditionCapEnsembleNames = $overAuditionCap
            ? app(AuditionCapService::class)->auditionGroupEnsembleNames($this->version, $this->candidate->voicePart)
            : collect();

        // Past the teacher cut-off an Eligible or Pending candidate can't
        // become Registered — see CandidateService::recalculateStatus().
        $registrationClosed = in_array($this->candidate->getRawOriginal('status'), [CandidateStatus::Eligible->value, CandidateStatus::Pending->value], true)
            && $this->version->registrationClosedToTeachers();

        ['registrationFeeDue' => $registrationFeeDue, 'participationFeeDue' => $participationFeeDue, 'housingFeeDue' => $housingFeeDue, 'overpaymentCents' => $overpaymentCents] = $this->feeDueFlags();
        $feeCalculator = app(CandidateFeeCalculator::class);

        // A due fee whose checkout is paid but not yet confirmed shows
        // "being confirmed" instead of its Pay button (CheckoutInProgressGuard).
        $guard = app(CheckoutInProgressGuard::class);
        $confirmingFeeTypes = [];
        foreach ([FeeType::Registration->value => $registrationFeeDue, FeeType::Participation->value => $participationFeeDue, FeeType::Housing->value => $housingFeeDue] as $type => $due) {
            if ($due && $guard->forCandidate($this->candidate, FeeType::from($type)) !== null) {
                $confirmingFeeTypes[] = $type;
            }
        }

        return view('livewire.registrations.candidate-detail', [
            'checklistDefs' => $checklistDefs,
            'overAuditionCap' => $overAuditionCap,
            'registrationClosed' => $registrationClosed,
            'teacherChangesClosed' => $this->version->registrationClosedToTeachers(),
            'registrationCutoff' => $registrationClosed ? $this->version->teacherChangesCutoff()?->forDisplay() : null,
            'checklistComplete' => $checklistComplete,
            'auditionCapEnsembleNames' => $auditionCapEnsembleNames,
            'relationships' => EmergencyContactRelationship::cases(),
            'voiceParts' => $this->version->availableVoicePartsForGrade($this->candidate->student->grade),
            'uploadSlots' => $this->version->getRawOriginal('audition_type') === AuditionType::Remote->value
                ? $this->version->uploadFiles
                : collect(),
            'confirmationRequired' => ! $this->version->registrationClosedToTeachers() && $this->candidate->needsVoicePartConfirmation(),
            'candidateHasRecordings' => $this->candidate->hasRecordings(),
            'reviewingUpload' => $reviewingUpload,
            'reviewPitchFiles' => $this->reviewPitchFiles($reviewingUpload),
            'candidateUploads' => $this->candidate->uploadFiles->keyBy('version_upload_file_id'),
            'registrationFeeDue' => $registrationFeeDue,
            'participationFeeDue' => $participationFeeDue,
            'housingFeeDue' => $housingFeeDue,
            'confirmingFeeTypes' => $confirmingFeeTypes,
            'overpaymentCents' => $overpaymentCents,
            // Waived fees the Version actually charges (docs/plans/
            // student-fee-waivers.md). The reason stays EM/RM-only.
            'waivedFeeLabels' => array_values(array_map(
                fn (FeeType $type): string => $type->label(),
                array_filter(
                    FeeType::cases(),
                    fn (FeeType $type): bool => $this->candidate->hasFeeWaived($type)
                        && $feeCalculator->configuredFeeCents($this->version, $type) > 0,
                ),
            )),
            'candidateCollections' => TeacherFeeCollection::where('candidate_id', $this->candidate->id)
                ->with('teacher.user')
                ->orderByDesc('paid_at')
                ->orderByDesc('id')
                ->get(),
            'candidatePayments' => PaymentTransaction::whereHas(
                'allocations',
                fn ($q) => $q->where('candidate_id', $this->candidate->id),
            )->with(['allocations' => fn ($q) => $q->where('candidate_id', $this->candidate->id)])
                ->orderByDesc('paid_at')
                ->orderByDesc('created_at')
                ->get(),
            ...$this->applicationDocumentView(),
        ]);
    }

    /**
     * Same merge-token computation as CandidateApplicationPdfController, so
     * the in-modal preview and the actual PDF download can never drift —
     * both render the identical shared partial (candidate-application.document).
     *
     * @return array{application: VersionApplication|null, applicationDoc: array{data: CandidateApplicationData, studentBody: string, parentBody: string, teacherBody: ?string, scheduleBody: ?string, policiesBody: ?string, showTeacherSection: bool, candidateSignedAt: ?Carbon, parentSignedAt: ?Carbon}|null}
     */
    private function applicationDocumentView(): array
    {
        $application = $this->version->candidateApplication;

        if ($application === null || ! $application->isPublished()) {
            return ['application' => null, 'applicationDoc' => null];
        }

        $data = CandidateApplicationData::fromCandidate($this->candidate->load([
            'student.user.pronoun', 'student.emergencyContacts', 'teacher.user', 'school', 'voicePart', 'version.fees', 'version.dates', 'version.event.organization',
        ]));

        return [
            'application' => $application,
            'applicationDoc' => [
                'data' => $data,
                'studentBody' => VersionApplication::mergeTokens($application->student_endorsement_body, $data),
                'parentBody' => VersionApplication::mergeTokens($application->parent_endorsement_body, $data),
                'teacherBody' => $application->teacher_principal_endorsement_body !== null
                    ? VersionApplication::mergeTokens($application->teacher_principal_endorsement_body, $data)
                    : null,
                'scheduleBody' => $application->schedule_body !== null
                    ? VersionApplication::mergeTokens($application->schedule_body, $data)
                    : null,
                'policiesBody' => $application->policies_body !== null
                    ? VersionApplication::mergeTokens($application->policies_body, $data)
                    : null,
                'showTeacherSection' => $this->version->getRawOriginal('application_type') === ApplicationType::Pdf->value,
                // Rendered as a simulated signature in the shared document
                // partial (product-owner direction, 2026-08-18) — reflects
                // the student's own self-attestation regardless of which
                // role (teacher or student) is viewing this document.
                // Carbon::make(), not the magic-cast property directly —
                // Larastan infers this model's datetime casts as plain
                // string|null through its method-based casts() return
                // (cataloged PHPStan-quirks memory); Carbon::make() is a
                // no-op at runtime (the value is already a Carbon instance)
                // but gives the type checker what it needs.
                'candidateSignedAt' => Carbon::make($this->candidate->application_candidate_signed_at),
                'parentSignedAt' => Carbon::make($this->candidate->application_parent_signed_at),
            ],
        ];
    }

    private function teacher(): Teacher
    {
        return Auth::user()->teacher;
    }
}
