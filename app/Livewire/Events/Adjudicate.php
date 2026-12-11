<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Enums\AdjudicationEventType;
use App\Enums\AuditionType;
use App\Enums\JudgeSurvey\JudgeAgain;
use App\Enums\JudgeSurvey\JudgeCheckpoint;
use App\Enums\JudgeSurvey\JudgeDeviceType;
use App\Enums\JudgeSurvey\JudgeFocus;
use App\Enums\JudgeSurvey\JudgeObstacle;
use App\Enums\JudgeSurvey\ListeningDevice;
use App\Enums\UploadType;
use App\Enums\VersionDateType;
use App\Models\AdjudicationEvent;
use App\Models\Candidate;
use App\Models\JudgeSurveyResponse;
use App\Models\Recording;
use App\Models\RoomJudge;
use App\Models\ScoreCategory;
use App\Models\Version;
use App\Models\VersionDate;
use App\Models\VoicePart;
use App\Services\AdjudicationService;
use App\Services\VersionRoleAssignmentService;
use Flux\Flux;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
class Adjudicate extends Component
{
    public const MODE_STUDENT = 'student';

    public const MODE_CATEGORY = 'category';

    public Version $version;

    public RoomJudge $roomJudge;

    #[Url]
    public ?int $selectedCandidateId = null;

    /**
     * 'student' (every category for one candidate, then the next — the
     * default) or 'category' (one category for every candidate in a voice
     * part, then the next segment). The judge's choice, kept in the URL so
     * a reload keeps their place. Scores are stored per factor, so switching
     * partway through is safe.
     */
    #[Url]
    public string $mode = self::MODE_STUDENT;

    /** Category mode: the active segment's score category. */
    #[Url]
    public ?int $categoryId = null;

    /** Category mode: the active segment's voice part. */
    #[Url]
    public ?int $voicePartId = null;

    /** Category mode: "Now Bass II: Solo", shown once after Next candidate crosses into a new segment. */
    public ?string $segmentNotice = null;

    /**
     * [score_factor_id => score]. Only ever populated for factors the judge
     * has explicitly chosen (or previously saved) — never defaulted.
     *
     * @var array<int, int|string>
     */
    public array $scores = [];

    /**
     * Detected once per page load by reportDevice(); stored on any
     * checkpoint row so the device mix is known without asking.
     */
    public ?string $deviceType = null;

    public ?int $screenWidth = null;

    /** The open checkpoint popup (a JudgeCheckpoint value), if any. */
    public ?string $checkpoint = null;

    public bool $showCheckpoint = false;

    public string $checkpointMessage = '';

    public string $checkpointTip = '';

    public ?string $focus = null;

    /** @var list<string> */
    public array $obstacles = [];

    public ?string $listeningDevice = null;

    public ?int $overallRating = null;

    public ?string $judgeAgain = null;

    public string $surveyComment = '';

    public function mount(Version $version, VersionRoleAssignmentService $roles, AdjudicationService $adjudication): void
    {
        abort_unless($roles->canAdjudicate(Auth::user(), $version), 403);

        $this->version = $version;
        $this->roomJudge = RoomJudge::where('version_id', $version->id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if (! in_array($this->mode, [self::MODE_STUDENT, self::MODE_CATEGORY], true)) {
            $this->mode = self::MODE_STUDENT;
        }

        $candidate = null;

        if ($this->selectedCandidateId !== null) {
            $candidate = $adjudication->candidatesForRoom($this->roomJudge->room)->firstWhere('id', $this->selectedCandidateId);

            if ($candidate === null) {
                $this->selectedCandidateId = null;
            }
        }

        if ($this->isCategoryMode()) {
            // A candidate in the URL decides the voice part, so the roster
            // on screen always includes them.
            if ($candidate !== null) {
                $this->voicePartId = $candidate->voice_part_id;
            }

            $this->resolveSegment($adjudication);
        } else {
            $this->categoryId = null;
            $this->voicePartId = null;
        }

        if ($candidate !== null) {
            $this->scores = $adjudication->existingScoresFor($this->roomJudge, $candidate);
            $this->logCandidateOpened($candidate, $adjudication);
        }
    }

    /**
     * Work by Student or by Category. The candidate on screen stays open;
     * in Category mode the segment follows their voice part.
     */
    public function setMode(string $mode, AdjudicationService $adjudication): void
    {
        if ($mode === $this->mode) {
            return;
        }

        $this->mode = $mode;
        $this->applyMode($adjudication);
    }

    /** The Work by switch is bound to $mode directly. */
    public function updatedMode(): void
    {
        $this->applyMode(app(AdjudicationService::class));
    }

    private function applyMode(AdjudicationService $adjudication): void
    {
        $mode = $this->mode;

        if (! in_array($mode, [self::MODE_STUDENT, self::MODE_CATEGORY], true)) {
            $this->mode = $mode = self::MODE_STUDENT;
        }

        $this->segmentNotice = null;
        $this->resetValidation();

        if ($mode === self::MODE_STUDENT) {
            $this->categoryId = null;
            $this->voicePartId = null;

            return;
        }

        $candidate = $this->selectedCandidateId !== null
            ? $adjudication->candidatesForRoom($this->roomJudge->room)->firstWhere('id', $this->selectedCandidateId)
            : null;

        $this->categoryId = null;
        $this->voicePartId = $candidate?->voice_part_id;
        $this->resolveSegment($adjudication);
    }

    /**
     * Category mode: make a segment active and open its first candidate this
     * judge hasn't scored for that category (or its first candidate, if the
     * segment is finished).
     */
    public function selectSegment(int $categoryId, int $voicePartId, AdjudicationService $adjudication): void
    {
        if (! $this->isCategoryMode()) {
            return;
        }

        $segment = collect($adjudication->categorySegments($this->roomJudge))
            ->first(fn (array $segment): bool => $segment['category']->id === $categoryId && $segment['voicePart']->id === $voicePartId);

        if ($segment === null) {
            return;
        }

        $this->categoryId = $categoryId;
        $this->voicePartId = $voicePartId;

        $completion = $adjudication->categoryCompletionFor($this->roomJudge, collect($segment['candidateIds']), $segment['category']);
        $next = collect($segment['candidateIds'])->first(fn (int $id): bool => ! ($completion[$id] ?? false)) ?? $segment['candidateIds'][0];

        $this->selectCandidate($next, $adjudication);
    }

    public function selectCandidate(int $candidateId, AdjudicationService $adjudication): void
    {
        $candidate = $adjudication->candidatesForRoom($this->roomJudge->room)->firstWhere('id', $candidateId);

        abort_unless($candidate !== null, 404);

        if ($this->isCategoryMode() && $candidate->voice_part_id !== $this->voicePartId) {
            $this->voicePartId = $candidate->voice_part_id;
            $this->resolveSegment($adjudication);
        }

        $this->selectedCandidateId = $candidateId;
        $this->segmentNotice = null;
        $this->resetValidation();
        $this->scores = $adjudication->existingScoresFor($this->roomJudge, $candidate);
        $this->logCandidateOpened($candidate, $adjudication);
    }

    public function save(AdjudicationService $adjudication, VersionRoleAssignmentService $roles): void
    {
        // Checked again here because the page may have been open since before
        // judging ended. The judge's choices stay on screen.
        if (! $roles->canAdjudicate(Auth::user(), $this->version)) {
            $this->resetValidation();
            $this->addError('judging_ended', 'Judging has ended, so these scores were not saved. Please contact your Event Manager.');

            return;
        }

        $candidate = $adjudication->candidatesForRoom($this->roomJudge->room)->firstWhere('id', $this->selectedCandidateId);

        abort_unless($candidate !== null, 404);

        $rubric = $adjudication->roomRubric($this->roomJudge->room);
        $category = $this->isCategoryMode() ? $this->resolveSegment($adjudication)['category'] ?? null : null;

        // Category mode validates and saves only the active category's
        // factors; the judge's other categories are left as they are.
        $factors = $category !== null
            ? $category->scoreFactors
            : $rubric->flatMap(fn (ScoreCategory $rubricCategory) => $rubricCategory->scoreFactors);

        if ($factors->isEmpty()) {
            Flux::toast(text: 'This room has no scoring rubric yet, so there is nothing to save.', variant: 'danger');

            return;
        }

        $rules = [];
        foreach ($factors as $factor) {
            $rules["scores.{$factor->id}"] = ['required', Rule::in($adjudication->optionsForFactor($factor))];
        }

        $this->validate($rules, [
            'scores.*.required' => 'Select a score for every factor before saving.',
            'scores.*.in' => 'Select a valid score for every factor before saving.',
        ]);

        $candidates = $adjudication->candidatesForRoom($this->roomJudge->room);
        [$doneBefore, $total] = $this->progress($adjudication, $candidates->pluck('id'));

        $scoresToSave = array_intersect_key($this->scores, $factors->pluck('id')->flip()->all());
        $adjudication->saveScores($this->roomJudge, $candidate, $this->version, $scoresToSave);

        [$doneAfter] = $this->progress($adjudication, $candidates->pluck('id'));

        // Re-saving something already scored (a correction) never moves the
        // count, so it's never a milestone.
        if ($doneAfter > $doneBefore) {
            if ($doneAfter === $total) {
                Flux::toast(
                    text: JudgeCheckpoint::fill(JudgeCheckpoint::completionMessage(), $this->messageValues($doneAfter, $total)),
                    heading: 'Scores saved.',
                    duration: 10000,
                    variant: 'success',
                );

                return;
            }

            if ($this->openCheckpoint($doneBefore, $doneAfter, $total)) {
                return;
            }
        }

        Flux::toast('Scores saved.');
    }

    /**
     * How far through their work this judge is, for the check-ins and the
     * completion thank-you: [done, total]. Student mode counts full score
     * sheets out of the roster. Category mode counts candidate-category
     * pairs (one save each) out of candidates × categories, so the
     * check-ins land at the same share of the work in either mode.
     *
     * @param  Collection<int, int>  $candidateIds
     * @return array{0: int, 1: int}
     */
    private function progress(AdjudicationService $adjudication, Collection $candidateIds): array
    {
        if (! $this->isCategoryMode()) {
            $completion = $adjudication->judgeCompletionFor($this->roomJudge, $candidateIds, $adjudication->factorCount($this->roomJudge->room));

            return [count(array_filter($completion)), $candidateIds->count()];
        }

        $segments = $adjudication->categorySegments($this->roomJudge);

        return [(int) array_sum(array_column($segments, 'done')), (int) array_sum(array_column($segments, 'total'))];
    }

    private function isCategoryMode(): bool
    {
        return $this->mode === self::MODE_CATEGORY;
    }

    /**
     * Category mode: the active segment, from $categoryId and $voicePartId.
     * A missing or invalid choice (an old link, a category removed from the
     * rubric) falls back to the first segment this judge hasn't finished,
     * keeping the voice part when it's still valid; and to the first segment
     * when everything is done. Null outside Category mode or when the Room
     * has no rubric or no candidates.
     *
     * @return ?array{key: string, category: ScoreCategory, voicePart: VoicePart, candidateIds: list<int>, done: int, total: int}
     */
    private function resolveSegment(AdjudicationService $adjudication): ?array
    {
        if (! $this->isCategoryMode()) {
            return null;
        }

        $segments = collect($adjudication->categorySegments($this->roomJudge));

        $segment = $segments->first(fn (array $segment): bool => $segment['category']->id === $this->categoryId && $segment['voicePart']->id === $this->voicePartId)
            ?? $segments->first(fn (array $segment): bool => $segment['voicePart']->id === $this->voicePartId && $segment['done'] < $segment['total'])
            ?? $segments->first(fn (array $segment): bool => $segment['done'] < $segment['total'])
            ?? $segments->first(fn (array $segment): bool => $segment['voicePart']->id === $this->voicePartId)
            ?? $segments->first();

        $this->categoryId = $segment !== null ? (int) $segment['category']->id : null;
        $this->voicePartId = $segment !== null ? (int) $segment['voicePart']->id : null;

        return $segment;
    }

    /**
     * The browser's screen, reported once on page load. Renderless: nothing
     * on screen depends on it.
     */
    #[Renderless]
    public function reportDevice(int $screenWidth, int $screenHeight, bool $coarsePointer): void
    {
        if ($screenWidth < 1 || $screenHeight < 1 || $screenWidth > 20000 || $screenHeight > 20000) {
            return;
        }

        $this->deviceType = JudgeDeviceType::detect($screenWidth, $screenHeight, $coarsePointer)->value;
        $this->screenWidth = $screenWidth;
    }

    public function submitCheckpoint(): void
    {
        $response = $this->openResponse();

        if ($response === null) {
            $this->closeCheckpoint();

            return;
        }

        /** @var array{focus: ?string, obstacles: list<string>, listeningDevice: ?string, overallRating: ?int, judgeAgain: ?string, surveyComment: ?string} $validated */
        $validated = $this->validate([
            'focus' => ['nullable', Rule::enum(JudgeFocus::class)],
            'obstacles' => ['array'],
            'obstacles.*' => [Rule::enum(JudgeObstacle::class)],
            'listeningDevice' => ['nullable', Rule::enum(ListeningDevice::class)],
            'overallRating' => ['nullable', 'integer', 'between:1,5'],
            'judgeAgain' => ['nullable', Rule::enum(JudgeAgain::class)],
            'surveyComment' => ['nullable', 'string', 'max:2000'],
        ]);

        $checkpoint = JudgeCheckpoint::from((string) $response->getRawOriginal('checkpoint'));
        $obstacles = array_values(array_unique($validated['obstacles']));
        $comment = trim((string) $validated['surveyComment']);

        // Each checkpoint asks its own question; anything else is ignored.
        $answers = [
            'focus' => $validated['focus'],
            'obstacles' => $checkpoint === JudgeCheckpoint::First && $obstacles !== [] ? $obstacles : null,
            'listening_device' => $checkpoint === JudgeCheckpoint::Second ? $validated['listeningDevice'] : null,
            'overall_rating' => $checkpoint === JudgeCheckpoint::Final ? $validated['overallRating'] : null,
            'judge_again' => $checkpoint === JudgeCheckpoint::Final ? $validated['judgeAgain'] : null,
            'comment' => $comment !== '' ? $comment : null,
        ];

        // Submitting a blank form is a dismissal, not a response.
        if (array_filter($answers, fn (mixed $answer): bool => $answer !== null) === []) {
            $this->dismissCheckpoint();

            return;
        }

        $response->update([...$answers, 'submitted_at' => now()]);

        $this->closeCheckpoint();
        Flux::toast('Thank you. Back to the music.');
    }

    /**
     * "No thanks", the close button or Escape. A dismissed checkpoint is
     * never shown again; an already-submitted one is left alone.
     */
    public function dismissCheckpoint(): void
    {
        $response = $this->openResponse();

        if ($response !== null && $response->submitted_at === null && $response->dismissed_at === null) {
            $response->update(['dismissed_at' => now()]);
        }

        $this->closeCheckpoint();
    }

    /**
     * Records the checkpoint as shown (so it's shown once, even if the
     * judge reloads or closes the tab) and opens the popup.
     */
    private function openCheckpoint(int $before, int $completed, int $total): bool
    {
        if (! $this->version->judge_survey) {
            return false;
        }

        $checkpoint = JudgeCheckpoint::crossedBetween($before, $completed, $total);

        if ($checkpoint === null) {
            return false;
        }

        $response = JudgeSurveyResponse::firstOrCreate(
            ['room_judge_id' => $this->roomJudge->id, 'checkpoint' => $checkpoint->value],
            [
                'version_id' => $this->version->id,
                'completed_count' => $completed,
                'roster_count' => $total,
                'device_type' => $this->deviceType,
                'screen_width' => $this->screenWidth,
            ],
        );

        if (! $response->wasRecentlyCreated) {
            return false;
        }

        $values = $this->messageValues($completed, $total);

        $this->reset('focus', 'obstacles', 'listeningDevice', 'overallRating', 'judgeAgain', 'surveyComment');
        $this->resetValidation();
        $this->checkpoint = $checkpoint->value;
        $this->checkpointMessage = JudgeCheckpoint::fill(Arr::random($checkpoint->messages()), $values);
        $this->checkpointTip = Arr::random($checkpoint->tips());
        $this->showCheckpoint = true;

        return true;
    }

    private function judgeFirstName(): string
    {
        $user = $this->roomJudge->user;
        $first = trim((string) $user->first_name);

        return $first !== '' ? $first : $user->name;
    }

    private function openResponse(): ?JudgeSurveyResponse
    {
        $checkpoint = $this->checkpoint !== null ? JudgeCheckpoint::tryFrom($this->checkpoint) : null;

        if ($checkpoint === null) {
            return null;
        }

        return JudgeSurveyResponse::where('room_judge_id', $this->roomJudge->id)
            ->where('checkpoint', $checkpoint->value)
            ->first();
    }

    private function closeCheckpoint(): void
    {
        $this->checkpoint = null;
        $this->showCheckpoint = false;
    }

    /**
     * @return array<string, string|int>
     */
    private function messageValues(int $completed, int $total): array
    {
        return [
            'name' => $this->judgeFirstName(),
            'done' => $completed,
            'total' => $total,
            'remaining' => $total - $completed,
            'room' => $this->roomJudge->room->name,
        ];
    }

    /**
     * Advances to the next candidate this judge hasn't fully scored yet.
     * Not part of the requirements doc — a low-cost convenience on top of
     * it, not required functionality.
     */
    public function nextCandidate(AdjudicationService $adjudication): void
    {
        if ($this->isCategoryMode()) {
            $this->nextInCategoryMode($adjudication);

            return;
        }

        $room = $this->roomJudge->room;
        $candidates = $adjudication->candidatesForRoom($room);
        $factorCount = $adjudication->factorCount($room);
        $completion = $adjudication->judgeCompletionFor($this->roomJudge, $candidates->pluck('id'), $factorCount);

        $currentIndex = $this->selectedCandidateId !== null
            ? $candidates->search(fn (Candidate $candidate): bool => $candidate->id === $this->selectedCandidateId)
            : -1;

        $startAt = $currentIndex === false ? 0 : $currentIndex + 1;

        for ($i = $startAt; $i < $candidates->count(); $i++) {
            $candidate = $candidates[$i];

            if (! ($completion[$candidate->id] ?? false)) {
                $this->selectCandidate($candidate->id, $adjudication);

                return;
            }
        }
    }

    /**
     * Category mode: the next candidate in the active segment this judge
     * hasn't scored for its category, then on through the later segments,
     * then round to any earlier one still unfinished. Crossing into another
     * segment says so ("Now Bass II: Solo"), since the pieces can differ by
     * voice part.
     */
    private function nextInCategoryMode(AdjudicationService $adjudication): void
    {
        $active = $this->resolveSegment($adjudication);

        if ($active === null) {
            return;
        }

        // One flat queue: [segment, candidate id] in segment order.
        $queue = [];
        foreach ($adjudication->categorySegments($this->roomJudge) as $segment) {
            foreach ($segment['candidateIds'] as $candidateId) {
                $queue[] = [$segment, $candidateId];
            }
        }

        $completionByCategory = [];
        $isDone = function (array $segment, int $candidateId) use (&$completionByCategory, $adjudication): bool {
            $categoryId = (int) $segment['category']->id;
            $completionByCategory[$categoryId] ??= $adjudication->categoryCompletionFor(
                $this->roomJudge,
                $adjudication->candidatesForRoom($this->roomJudge->room)->pluck('id'),
                $segment['category'],
            );

            return $completionByCategory[$categoryId][$candidateId] ?? false;
        };

        $current = null;
        foreach ($queue as $index => [$segment, $candidateId]) {
            if ($segment['key'] === $active['key'] && $candidateId === $this->selectedCandidateId) {
                $current = $index;
                break;
            }
        }

        // With nobody selected yet, start at the top of the active segment.
        if ($current === null) {
            foreach ($queue as $index => [$segment]) {
                if ($segment['key'] === $active['key']) {
                    $current = $index - 1;
                    break;
                }
            }
        }

        $count = count($queue);
        for ($step = 1; $step <= $count; $step++) {
            [$segment, $candidateId] = $queue[(($current ?? -1) + $step + $count) % $count];

            if ($isDone($segment, $candidateId)) {
                continue;
            }

            $changed = $segment['key'] !== $active['key'];
            $this->categoryId = (int) $segment['category']->id;
            $this->voicePartId = (int) $segment['voicePart']->id;
            $this->selectCandidate($candidateId, $adjudication);

            if ($changed) {
                $this->segmentNotice = "Now {$segment['voicePart']->name}: {$segment['category']->description}";
            }

            return;
        }

        Flux::toast('You have scored every category for every candidate.');
    }

    /**
     * Playback reported by the browser's <audio> element. Renderless: a
     * re-render here would only add load, and the page must not change
     * under a judge who is listening.
     */
    #[Renderless]
    public function trackRecording(int $recordingId, string $event, float $positionSeconds): void
    {
        $type = AdjudicationEventType::tryFrom($event);
        $recording = $this->selectedRecording($recordingId);

        if ($type === null || ! in_array($type, AdjudicationEventType::playbackEvents(), true) || $recording === null) {
            return;
        }

        AdjudicationEvent::create([
            'version_id' => $this->version->id,
            'room_judge_id' => $this->roomJudge->id,
            'candidate_id' => $recording->candidate_id,
            'recording_id' => $recording->id,
            'event' => $type,
            'position_seconds' => $this->wholeSeconds($positionSeconds),
        ]);
    }

    /**
     * The recording's length, as the judge's browser read it from the
     * file's metadata. Stored once; a recording doesn't change after upload.
     */
    #[Renderless]
    public function recordDuration(int $recordingId, float $durationSeconds): void
    {
        $recording = $this->selectedRecording($recordingId);
        $seconds = $this->wholeSeconds($durationSeconds);

        if ($recording === null || $recording->duration_seconds !== null || $seconds === null || $seconds === 0) {
            return;
        }

        $recording->update(['duration_seconds' => $seconds]);
    }

    /**
     * roster_position is the candidate's 1-based place in this judge's
     * roster (the same order every judge in the Room sees), so analytics can
     * tell working-in-order from jumping around. In Category mode it's the
     * place within the active segment's candidates (one voice part), the
     * list the judge is actually working down, and score_category_id is the
     * segment's category; in Student mode score_category_id is null.
     */
    private function logCandidateOpened(Candidate $candidate, AdjudicationService $adjudication): void
    {
        $segment = $this->resolveSegment($adjudication);

        if ($segment !== null) {
            $position = array_search($candidate->id, $segment['candidateIds'], true);
        } else {
            $position = $adjudication->candidatesForRoom($this->roomJudge->room)
                ->search(fn (Candidate $rosterCandidate): bool => $rosterCandidate->id === $candidate->id);
        }

        // score_category_id is written only when set, so Student mode keeps
        // working on a database still missing that column (it's added by a
        // migration run by hand in production).
        AdjudicationEvent::create(array_filter([
            'version_id' => $this->version->id,
            'room_judge_id' => $this->roomJudge->id,
            'candidate_id' => $candidate->id,
            'score_category_id' => $segment !== null ? $segment['category']->id : null,
            'event' => AdjudicationEventType::CandidateOpened,
            'roster_position' => $position === false ? null : $position + 1,
        ], fn (mixed $value, string $key): bool => $key !== 'score_category_id' || $value !== null, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Only an approved recording of the candidate on screen — the browser
     * can't log against anything else.
     */
    private function selectedRecording(int $recordingId): ?Recording
    {
        if ($this->selectedCandidateId === null) {
            return null;
        }

        return Recording::where('id', $recordingId)
            ->where('version_id', $this->version->id)
            ->where('candidate_id', $this->selectedCandidateId)
            ->whereNotNull('approved_at')
            ->first();
    }

    /**
     * Browsers report NaN/Infinity while a stream's length is unknown, and
     * nothing over three hours is an audition recording.
     */
    private function wholeSeconds(float $seconds): ?int
    {
        if (! is_finite($seconds) || $seconds < 0 || $seconds > 10800) {
            return null;
        }

        return (int) round($seconds);
    }

    public function render(AdjudicationService $adjudication): View
    {
        $room = $this->roomJudge->room;

        $candidates = $adjudication->candidatesForRoom($room);
        $candidateIds = $candidates->pluck('id');
        $factorCount = $adjudication->factorCount($room);

        $statuses = $adjudication->candidateStatuses($room, $candidateIds);
        $tolerances = $adjudication->candidateTolerances($room, $candidateIds);

        $segments = $this->isCategoryMode() ? $adjudication->categorySegments($this->roomJudge) : [];
        $activeSegment = $this->resolveSegment($adjudication);

        // Category mode: the roster shows the active segment's voice part,
        // and the checkmark means "scored this category".
        $judgeCompletion = $activeSegment !== null
            ? $adjudication->categoryCompletionFor($this->roomJudge, $candidateIds, $activeSegment['category'])
            : $adjudication->judgeCompletionFor($this->roomJudge, $candidateIds, $factorCount);

        $rosterCandidates = $activeSegment !== null
            ? $candidates->filter(fn (Candidate $candidate): bool => $candidate->voice_part_id === $activeSegment['voicePart']->id)->values()
            : $candidates;

        $nextSegment = null;
        if ($activeSegment !== null && $activeSegment['done'] === $activeSegment['total']) {
            $nextSegment = collect($segments)->first(fn (array $segment): bool => $segment['done'] < $segment['total']);
        }

        $counts = ['completed' => 0, 'partial' => 0, 'none' => 0, 'error' => 0];

        foreach ($statuses as $status) {
            $counts[$status]++;
        }

        $total = max($candidates->count(), 1);
        $percentages = array_map(fn (int $count): float => round($count / $total * 100, 1), $counts);

        $selectedCandidate = $this->selectedCandidateId !== null
            ? $candidates->firstWhere('id', $this->selectedCandidateId)
            : null;

        // Room Scores shows the other judges' scores only for categories this
        // judge has fully saved for this candidate — checked against the
        // database, not the live-bound $this->scores buffer, so an unsaved
        // in-progress selection never trips it early. In Student mode a save
        // covers every category; in Category mode it keeps a judge from
        // seeing the Room's Solo scores before hearing the Solo.
        $savedCategoryIds = $selectedCandidate !== null
            ? $adjudication->savedCategoryIdsFor($this->roomJudge, $selectedCandidate)
            : [];

        $roomScores = $savedCategoryIds !== []
            ? $adjudication->scoresForCandidate($room, $selectedCandidate)
            : collect();

        $adjudicationWindow = VersionDate::where('version_id', $this->version->id)
            ->where('date_type', VersionDateType::Adjudication)
            ->first();

        $rubric = $adjudication->roomRubric($room);

        $factorOptions = $rubric
            ->flatMap(fn (ScoreCategory $category) => $category->scoreFactors)
            ->mapWithKeys(fn ($factor) => [$factor->id => $adjudication->optionsForFactor($factor)]);

        $showRecordings = $this->version->getRawOriginal('audition_type') === AuditionType::Remote->value;

        $recordings = $showRecordings && $selectedCandidate !== null
            ? $adjudication->recordingsForCandidate($room, $selectedCandidate, $activeSegment['category'] ?? null)
            : collect();

        $scoreRubric = $activeSegment !== null
            ? $rubric->where('id', $activeSegment['category']->id)->values()
            : $rubric;

        return view('livewire.events.adjudicate', [
            'room' => $room,
            'candidates' => $candidates,
            'rosterCandidates' => $rosterCandidates,
            'isCategoryMode' => $this->isCategoryMode(),
            'segments' => $segments,
            'activeSegment' => $activeSegment,
            'nextSegment' => $nextSegment,
            'scoreRubric' => $scoreRubric,
            'roomScoresRubric' => $rubric->filter(fn (ScoreCategory $category): bool => in_array($category->id, $savedCategoryIds, true))->values(),
            'unsavedCategories' => $rubric->reject(fn (ScoreCategory $category): bool => in_array($category->id, $savedCategoryIds, true))->values(),
            'statuses' => $statuses,
            'tolerances' => $tolerances,
            'judgeCompletion' => $judgeCompletion,
            'counts' => $counts,
            'percentages' => $percentages,
            'roomJudgesOrdered' => $adjudication->roomJudgesOrdered($room),
            'rubric' => $rubric,
            'factorOptions' => $factorOptions,
            'selectedCandidate' => $selectedCandidate,
            'roomScores' => $roomScores,
            'showRecordings' => $showRecordings,
            'recordings' => $recordings,
            'mediaTag' => $this->version->getRawOriginal('upload_type') === UploadType::Video->value ? 'video' : 'audio',
            'adjudicationWindow' => $adjudicationWindow,
            'hasRubric' => $factorCount > 0,
            'checkpointCase' => $this->checkpoint !== null ? JudgeCheckpoint::tryFrom($this->checkpoint) : null,
        ]);
    }
}
