<?php

declare(strict_types=1);

namespace App\Livewire\Events\TabRoom;

use App\Enums\AuditionType;
use App\Enums\CandidateStatus;
use App\Enums\CandidateUploadStatus;
use App\Enums\UploadType;
use App\Enums\VoicePartRecordingDecision;
use App\Models\Candidate;
use App\Models\CandidateUploadFile;
use App\Models\RoomJudge;
use App\Models\ScoreCategory;
use App\Models\User;
use App\Models\Version;
use App\Models\VoicePart;
use App\Services\AdjudicationService;
use App\Services\RecordingReplacementService;
use App\Services\RecordingReviewService;
use App\Services\VersionRoleAssignmentService;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Tab Room Manager's Add/Edit Scores sub-module (Tab Room Module.docx):
 * search a Candidate by id or last name, then create/update any judge's
 * scores on that Candidate's behalf. Structurally mirrors Adjudicate.php,
 * but candidate/room/judge are all manager-selected rather than implied by
 * the logged-in judge's own RoomJudge row.
 *
 * Any Candidate status is findable and viewable. Editing (save() and
 * changeVoicePart()) is blocked only once the Version is Closed — the
 * manager must reopen it via CloseAudition first. A Candidate already
 * resolved by Ensemble Cut-offs stays editable, with a warning that the
 * cut-offs need re-evaluating.
 */
#[Layout('components.layouts.app')]
class AddEditScores extends Component
{
    use WithFileUploads;

    public Version $version;

    public string $candidateIdSearch = '';

    public string $lastNameSearch = '';

    /**
     * @var list<array{id: int, name: string, voicePart: string}>
     */
    public array $matches = [];

    /**
     * Comes from the URL, so it's client-controlled: always resolved through
     * currentCandidate(), which limits it to this Version.
     */
    #[Url]
    public ?int $selectedCandidateId = null;

    /** Set only by selectRoom()/loadCandidate(), never from the browser. */
    #[Locked]
    public ?int $selectedRoomId = null;

    /** Set only by selectRoom()/selectJudge(), never from the browser. */
    #[Locked]
    public ?int $selectedJudgeId = null;

    public string $newVoicePartId = '';

    public string $recording_decision = '';

    /**
     * Change Recordings modal: [candidate_upload_file_id => new file]. Only
     * the candidate's approved uploads can be replaced.
     *
     * @var array<int|string, mixed>
     */
    public array $replacementFiles = [];

    /**
     * Filename/duration warnings for the chosen files, keyed like
     * $replacementFiles. Warnings never block the upload.
     *
     * @var array<int|string, string>
     */
    public array $replacementWarnings = [];

    public bool $caveatsAcknowledged = false;

    /** The voice part when the Change Recordings modal opened; a change since then refuses the save. */
    public ?int $replaceVoicePartId = null;

    /**
     * [score_factor_id => score] — only ever populated for factors the
     * selected judge has explicitly chosen or previously saved.
     *
     * @var array<int, int|string>
     */
    public array $scores = [];

    public function mount(Version $version, VersionRoleAssignmentService $roles, AdjudicationService $adjudication): void
    {
        abort_unless($roles->canManageTabRoom(Auth::user(), $version), 403);

        $this->version = $version;

        if ($this->selectedCandidateId !== null) {
            $this->loadCandidate($this->selectedCandidateId, $adjudication);
        }
    }

    public function search(AdjudicationService $adjudication): void
    {
        $result = $adjudication->findCandidate(
            $this->version,
            $this->candidateIdSearch !== '' ? $this->candidateIdSearch : null,
            $this->lastNameSearch !== '' ? $this->lastNameSearch : null,
        );

        if ($result['candidate'] !== null) {
            $this->loadCandidate($result['candidate']->id, $adjudication);

            return;
        }

        if ($result['matches']->isNotEmpty()) {
            $this->selectedCandidateId = null;
            $this->matches = $result['matches']->map(fn (Candidate $candidate): array => [
                'id' => $candidate->id,
                'name' => $candidate->student->user->name,
                'voicePart' => $candidate->voicePart->name,
            ])->values()->all();

            return;
        }

        $this->selectedCandidateId = null;
        $this->matches = [];

        Flux::toast(text: 'No candidate in this version matched that search.', variant: 'danger');
    }

    public function selectCandidate(int $candidateId, AdjudicationService $adjudication): void
    {
        $this->loadCandidate($candidateId, $adjudication);
    }

    public function selectRoom(int $roomId, AdjudicationService $adjudication): void
    {
        // Only a Room this Version's selected Candidate is adjudicated in.
        $candidate = $this->currentCandidate();
        abort_if($candidate === null, 404);

        $room = $adjudication->roomsForCandidate($candidate)->firstWhere('id', $roomId);
        abort_if($room === null, 404);

        $this->selectedRoomId = $room->id;

        $defaultJudge = $adjudication->roomJudgesOrdered($room)->first();
        $this->selectedJudgeId = $defaultJudge?->id;

        $this->loadScores($adjudication);
    }

    public function selectJudge(int $judgeId, AdjudicationService $adjudication): void
    {
        // Only a judge seated in the selected Room of this Version.
        abort_unless(
            $this->selectedRoomId !== null
                && RoomJudge::where('version_id', $this->version->id)->where('room_id', $this->selectedRoomId)->whereKey($judgeId)->exists(),
            404,
        );

        $this->selectedJudgeId = $judgeId;
        $this->loadScores($adjudication);
    }

    public function changeVoicePart(AdjudicationService $adjudication): void
    {
        abort_if($this->version->isClosed(), 422);

        $candidate = Candidate::where('version_id', $this->version->id)->findOrFail($this->selectedCandidateId);

        $validated = $this->validate([
            'newVoicePartId' => ['required', 'integer', Rule::in($this->version->availableVoiceParts()->pluck('id')->all())],
            'recording_decision' => $candidate->hasRecordings()
                ? ['required', Rule::in(VoicePartRecordingDecision::answers())]
                : ['nullable'],
        ], [
            'newVoicePartId.required' => 'Please select a voice part.',
            'recording_decision.required' => 'Please say whether the recordings match the new voice part.',
        ]);

        $newVoicePart = VoicePart::findOrFail($validated['newVoicePartId']);

        if ($newVoicePart->id === $candidate->voice_part_id) {
            $this->addError('newVoicePartId', "The candidate is already {$newVoicePart->name}.");

            return;
        }

        $decision = VoicePartRecordingDecision::tryFrom($this->recording_decision) ?? VoicePartRecordingDecision::Match;
        $adjudication->changeVoicePart($candidate, $newVoicePart, $decision);

        $this->newVoicePartId = '';
        $this->recording_decision = '';
        // Flux's <flux:modal> Alpine component listens for a document-level
        // "modal-close" event carrying {name}, not "close-modal" — see
        // handleClose() in vendor/livewire/flux-pro/dist/flux.js.
        $this->dispatch('modal-close', name: 'change-voice-part');
        Flux::toast(text: "Voice part changed to {$newVoicePart->name}. All previously entered scores were removed.".($decision === VoicePartRecordingDecision::Remove ? ' The recordings were removed too.' : ''), variant: 'warning');

        $this->loadCandidate($candidate->id, $adjudication);
    }

    public function openChangeRecordings(): void
    {
        abort_if($this->version->isClosed(), 422);
        abort_unless($this->recordingsCanBeChanged(), 403);

        $candidate = Candidate::where('version_id', $this->version->id)->findOrFail($this->selectedCandidateId);

        $this->reset('replacementFiles', 'replacementWarnings', 'caveatsAcknowledged');
        $this->resetValidation();
        $this->replaceVoicePartId = $candidate->voice_part_id;

        $this->modal('change-recordings')->show();
    }

    /**
     * Runs the same filename/duration checks a teacher upload gets, so any
     * warning shows in the modal before the upload is saved.
     */
    public function updatedReplacementFiles(mixed $value, int|string $key): void
    {
        unset($this->replacementWarnings[$key]);

        if (! $value instanceof UploadedFile || $this->selectedCandidateId === null) {
            return;
        }

        $upload = $this->replaceableUploads()->firstWhere('id', (int) $key);

        if ($upload === null) {
            return;
        }

        $reason = app(RecordingReviewService::class)->evaluate($value, $upload->versionUploadFile, $this->version->uploadFiles)['flag_reason'];

        if ($reason !== null) {
            $this->replacementWarnings[$key] = $reason;
        }
    }

    public function replaceRecordings(RecordingReplacementService $replacements, AdjudicationService $adjudication): void
    {
        abort_if($this->version->isClosed(), 422);
        abort_unless($this->recordingsCanBeChanged(), 403);

        $candidate = Candidate::where('version_id', $this->version->id)->findOrFail($this->selectedCandidateId);
        $uploads = $this->replaceableUploads()->keyBy('id');

        $this->replacementFiles = array_filter(
            $this->replacementFiles,
            fn (mixed $file, int|string $key): bool => $file !== null && $file !== '' && $uploads->has((int) $key),
            ARRAY_FILTER_USE_BOTH,
        );

        $this->validate([
            'caveatsAcknowledged' => ['accepted'],
            'replacementFiles' => ['required', 'array'],
            // extensions:, not mimes: — see CandidateDetail::saveRecording().
            'replacementFiles.*' => ['file', 'extensions:'.$this->allowedRecordingExtensions(), 'max:51200'],
        ], [
            'caveatsAcknowledged.accepted' => 'Please confirm you have read the caveats.',
            'replacementFiles.required' => 'Choose at least one replacement recording.',
            'replacementFiles.*.extensions' => 'Recordings must be one of: '.$this->allowedRecordingExtensions().'.',
            'replacementFiles.*.max' => 'Recordings must be 50 MB or smaller.',
        ]);

        if ($this->replaceVoicePartId !== $candidate->voice_part_id) {
            $this->addError('replacementFiles', 'The voice part changed while this was open. Please close this window and try again.');

            return;
        }

        /** @var User $actor */
        $actor = Auth::user();
        $replaced = [];
        $scoresRemoved = 0;

        foreach ($this->replacementFiles as $key => $file) {
            /** @var UploadedFile $file */
            $result = $replacements->replace($candidate, $uploads[(int) $key], $file, $actor);
            $replaced[] = $result['replacement']->file_type;
            $scoresRemoved += $result['replacement']->scores_removed;
        }

        $this->reset('replacementFiles', 'replacementWarnings', 'caveatsAcknowledged');
        $this->modal('change-recordings')->close();

        $name = $candidate->student->user->name;
        $list = implode(', ', $replaced);
        Flux::toast(
            text: "Replaced {$name}'s {$list} recording".(count($replaced) > 1 ? 's' : '').'.'
                .($scoresRemoved > 0 ? " {$scoresRemoved} score".($scoresRemoved > 1 ? 's were' : ' was').' removed.' : ''),
            variant: 'success',
        );

        $this->loadCandidate($candidate->id, $adjudication);
    }

    public function save(AdjudicationService $adjudication): void
    {
        abort_if($this->version->isClosed(), 422);

        $candidate = $this->currentCandidate();
        abort_if($candidate === null, 404);
        $judge = $this->selectedJudgeFor($candidate, $adjudication);
        abort_if($judge === null, 404);

        $factors = $adjudication->roomRubric($judge->room)
            ->flatMap(fn (ScoreCategory $category) => $category->scoreFactors);

        $rules = [];
        foreach ($factors as $factor) {
            $rules["scores.{$factor->id}"] = ['required', Rule::in($adjudication->optionsForFactor($factor))];
        }

        $this->validate($rules, [
            'scores.*.required' => 'Select a score for every factor before saving.',
            'scores.*.in' => 'Select a valid score for every factor before saving.',
        ]);

        $adjudication->saveScores($judge, $candidate, $this->version, $this->scores, overriddenByUserId: Auth::id());

        Flux::toast(text: "Scores saved for candidate #{$candidate->id}.", variant: 'success');
    }

    public function render(AdjudicationService $adjudication): View
    {
        $candidate = $this->currentCandidate();

        $rooms = $candidate !== null ? $adjudication->roomsForCandidate($candidate) : collect();
        $selectedRoom = $this->selectedRoomId !== null ? $rooms->firstWhere('id', $this->selectedRoomId) : null;
        $selectedJudge = $candidate !== null ? $this->selectedJudgeFor($candidate, $adjudication) : null;

        $rubric = $selectedRoom !== null ? $adjudication->roomRubric($selectedRoom) : collect();
        $factorOptions = $rubric
            ->flatMap(fn (ScoreCategory $category) => $category->scoreFactors)
            ->mapWithKeys(fn ($factor) => [$factor->id => $adjudication->optionsForFactor($factor)]);

        $judgeSummary = ($selectedRoom !== null && $candidate !== null)
            ? $adjudication->judgeScoreSummaryForCandidate($selectedRoom, $candidate)
            : collect();

        $roomScores = ($selectedRoom !== null && $candidate !== null)
            ? $adjudication->scoresForCandidate($selectedRoom, $candidate)
            : collect();

        // Same recordings a judge in the selected Room hears (Adjudicate.php),
        // but play-only: no trackRecording/recordDuration, so a manager
        // listening never shows up in the judge playback analytics.
        $showRecordings = $this->version->getRawOriginal('audition_type') === AuditionType::Remote->value;

        $recordings = ($showRecordings && $selectedRoom !== null && $candidate !== null)
            ? $adjudication->recordingsForCandidate($selectedRoom, $candidate)
            : collect();

        // Live, not cached — reflects whatever was just saved, since
        // candidateTolerances() is a fresh aggregate query every call (same
        // convention as Adjudicate.php's Room Scoring table).
        $inTolerance = ($selectedRoom !== null && $candidate !== null)
            ? $adjudication->candidateTolerances($selectedRoom, collect([$candidate])->pluck('id'))[$candidate->id] ?? true
            : true;

        return view('livewire.events.tab-room.add-edit-scores', [
            'candidate' => $candidate,
            'rooms' => $rooms,
            'selectedRoom' => $selectedRoom,
            'selectedJudge' => $selectedJudge,
            'roomJudgesOrdered' => $selectedRoom !== null ? $adjudication->roomJudgesOrdered($selectedRoom) : collect(),
            'rubric' => $rubric,
            'factorOptions' => $factorOptions,
            'judgeSummary' => $judgeSummary,
            'roomScores' => $roomScores,
            'showRecordings' => $showRecordings,
            'recordings' => $recordings,
            'mediaTag' => $this->version->getRawOriginal('upload_type') === UploadType::Video->value ? 'video' : 'audio',
            'inTolerance' => $inTolerance,
            'availableVoiceParts' => $this->version->availableVoiceParts(),
            'candidateHasRecordings' => $candidate?->hasRecordings() ?? false,
            'versionIsClosed' => $this->version->isClosed(),
            'recordingsCanBeChanged' => $this->recordingsCanBeChanged(),
            'replaceableUploads' => $candidate !== null && $this->recordingsCanBeChanged() ? $this->replaceableUploads() : collect(),
            'recordingExtensions' => $this->allowedRecordingExtensions(),
            // getRawOriginal(), not the enum cast — Larastan can't infer it
            // through the method-based casts() (see PHPStan-quirks memory).
            'candidateStatus' => $candidate !== null ? CandidateStatus::from((string) $candidate->getRawOriginal('status')) : null,
        ]);
    }

    private function loadCandidate(int $candidateId, AdjudicationService $adjudication): void
    {
        $candidate = $this->versionCandidates()->find($candidateId);

        if ($candidate === null) {
            $this->selectedCandidateId = null;
            $this->selectedRoomId = null;
            $this->selectedJudgeId = null;
            $this->scores = [];
            $this->matches = [];

            return;
        }

        $this->selectedCandidateId = $candidateId;
        $this->recording_decision = '';
        $this->matches = [];
        $this->resetValidation();

        $rooms = $adjudication->roomsForCandidate($candidate);
        $firstRoom = $rooms->first();

        if ($firstRoom !== null) {
            $this->selectRoom($firstRoom->id, $adjudication);
        } else {
            $this->selectedRoomId = null;
            $this->selectedJudgeId = null;
            $this->scores = [];
        }
    }

    private function loadScores(AdjudicationService $adjudication): void
    {
        if ($this->selectedCandidateId === null || $this->selectedJudgeId === null) {
            $this->scores = [];

            return;
        }

        $candidate = $this->currentCandidate();
        $judge = $candidate !== null ? $this->selectedJudgeFor($candidate, $adjudication) : null;

        $this->resetValidation();
        $this->scores = ($candidate !== null && $judge !== null) ? $adjudication->existingScoresFor($judge, $candidate) : [];
    }

    /**
     * Candidates of this Version only — the page's single gate against
     * reading or scoring another Version's (or Event's) candidates through
     * a tampered ?selectedCandidateId= or selectCandidate() call.
     *
     * @return Builder<Candidate>
     */
    private function versionCandidates(): Builder
    {
        return Candidate::with(['student.user', 'voicePart', 'school', 'teacher.user'])
            ->where('version_id', $this->version->id);
    }

    private function currentCandidate(): ?Candidate
    {
        return $this->selectedCandidateId !== null
            ? $this->versionCandidates()->find($this->selectedCandidateId)
            : null;
    }

    /**
     * The selected judge, only if they sit in the selected Room, that Room
     * is one $candidate is adjudicated in, and both belong to this Version.
     */
    private function selectedJudgeFor(Candidate $candidate, AdjudicationService $adjudication): ?RoomJudge
    {
        if ($this->selectedRoomId === null || $this->selectedJudgeId === null) {
            return null;
        }

        if (! $adjudication->roomsForCandidate($candidate)->contains('id', $this->selectedRoomId)) {
            return null;
        }

        return RoomJudge::where('version_id', $this->version->id)
            ->where('room_id', $this->selectedRoomId)
            ->find($this->selectedJudgeId);
    }

    /** Change Recordings is for Remote auditions only. */
    private function recordingsCanBeChanged(): bool
    {
        return $this->version->getRawOriginal('audition_type') === AuditionType::Remote->value;
    }

    /**
     * The selected candidate's teacher-approved uploads, in slot order.
     *
     * @return EloquentCollection<int, CandidateUploadFile>
     */
    private function replaceableUploads(): EloquentCollection
    {
        return CandidateUploadFile::query()
            ->where('candidate_id', $this->selectedCandidateId)
            ->where('status', CandidateUploadStatus::Approved->value)
            ->with('versionUploadFile')
            ->get()
            ->sortBy(fn (CandidateUploadFile $upload): int => (int) $upload->versionUploadFile->order_by)
            ->values();
    }

    private function allowedRecordingExtensions(): string
    {
        return match ($this->version->getRawOriginal('upload_type')) {
            UploadType::Video->value => 'mp4,mov',
            default => 'mp3,wav,m4a',
        };
    }
}
