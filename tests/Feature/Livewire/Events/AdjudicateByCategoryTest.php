<?php

declare(strict_types=1);

use App\Enums\AdjudicationEventType;
use App\Enums\JudgeSurvey\JudgeCheckpoint;
use App\Enums\JudgeType;
use App\Livewire\Events\Adjudicate;
use App\Models\AdjudicationEvent;
use App\Models\Candidate;
use App\Models\Event;
use App\Models\JudgeSurveyResponse;
use App\Models\Recording;
use App\Models\RoomJudge;
use App\Models\Score;
use App\Models\ScoreCategory;
use App\Models\ScoreFactor;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionDate;
use App\Models\VersionRoom;
use App\Models\VoicePart;
use App\Services\AdjudicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('s3'));

/**
 * A Room with two voice parts (Bass I: 2 candidates, Bass II: 1) and two
 * categories (Scales: 2 factors, Solo: 1 factor), judged by $user.
 * Requires an authenticated user (CandidateObserver).
 *
 * @return array{version: Version, room: VersionRoom, roomJudge: RoomJudge, scales: ScoreCategory, solo: ScoreCategory, tone: ScoreFactor, pitch: ScoreFactor, musicality: ScoreFactor, bass1: VoicePart, bass2: VoicePart, a: Candidate, b: Candidate, c: Candidate}
 */
function makeByCategoryScenario(User $user): array
{
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active', 'audition_type' => 'remote']);
    $room = VersionRoom::create(['version_id' => $version->id, 'name' => 'Bass', 'order_by' => 1]);
    $roomJudge = RoomJudge::factory()->create([
        'version_id' => $version->id,
        'room_id' => $room->id,
        'user_id' => $user->id,
        'judge_type' => JudgeType::HeadJudge,
    ]);
    VersionDate::create([
        'version_id' => $version->id,
        'date_type' => 'adjudication',
        'start_at' => now()->subDay(),
        'end_at' => now()->addDay(),
    ]);

    $bass1 = VoicePart::factory()->create(['name' => 'Bass I', 'sort_order' => 2001]);
    $bass2 = VoicePart::factory()->create(['name' => 'Bass II', 'sort_order' => 2002]);
    $room->voiceParts()->attach([$bass1->id, $bass2->id]);

    $factor = fn (ScoreCategory $category, string $name, int $order): ScoreFactor => ScoreFactor::create([
        'event_id' => $event->id,
        'version_id' => null,
        'score_category_id' => $category->id,
        'description' => $name,
        'abbreviation' => strtoupper(substr($name, 0, 2)),
        'best' => 5,
        'worst' => 1,
        'interval_by' => 1,
        'multiplier' => 1,
        'tolerance' => null,
        'order_by' => $order,
    ]);

    $scales = ScoreCategory::create(['event_id' => $event->id, 'version_id' => null, 'description' => 'Scales', 'order_by' => 1]);
    $solo = ScoreCategory::create(['event_id' => $event->id, 'version_id' => null, 'description' => 'Solo', 'order_by' => 2]);
    $tone = $factor($scales, 'Tone', 1);
    $pitch = $factor($scales, 'Pitch', 2);
    $musicality = $factor($solo, 'Musicality', 1);
    $room->scoreCategories()->attach([$solo->id, $scales->id]);

    $a = Candidate::factory()->registered()->create(['version_id' => $version->id, 'voice_part_id' => $bass1->id]);
    $b = Candidate::factory()->registered()->create(['version_id' => $version->id, 'voice_part_id' => $bass1->id]);
    $c = Candidate::factory()->registered()->create(['version_id' => $version->id, 'voice_part_id' => $bass2->id]);

    return compact('version', 'room', 'roomJudge', 'scales', 'solo', 'tone', 'pitch', 'musicality', 'bass1', 'bass2', 'a', 'b', 'c');
}

function makeCategoryRecording(Version $version, Candidate $candidate, string $type): Recording
{
    $uploader = User::factory()->create();

    return Recording::create([
        'version_id' => $version->id,
        'candidate_id' => $candidate->id,
        'file_type' => $type,
        'uploaded_by' => $uploader->id,
        'approved_at' => now(),
        'approved_by' => $uploader->id,
        'url' => 'recordings/'.strtolower($type).'.mp3',
    ]);
}

test('segments run category first, then voice part, with this judge\'s done counts', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    app(AdjudicationService::class)->saveScores($s['roomJudge'], $s['a'], $s['version'], [$s['tone']->id => 4, $s['pitch']->id => 4]);
    // A half-scored category isn't done.
    app(AdjudicationService::class)->saveScores($s['roomJudge'], $s['b'], $s['version'], [$s['tone']->id => 4]);

    $segments = app(AdjudicationService::class)->categorySegments($s['roomJudge']->fresh());

    expect(array_map(fn (array $segment): string => "{$segment['category']->description} · {$segment['voicePart']->name}", $segments))
        ->toBe(['Scales · Bass I', 'Scales · Bass II', 'Solo · Bass I', 'Solo · Bass II'])
        ->and(array_column($segments, 'done'))->toBe([1, 0, 0, 0])
        ->and(array_column($segments, 'total'))->toBe([2, 1, 2, 1])
        ->and($segments[0]['candidateIds'])->toBe(collect([$s['a']->id, $s['b']->id])->sort()->values()->all());
});

test('category mode saves only the active category, requiring only its factors', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    $component = Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version']])
        ->set('mode', 'category')
        ->assertSet('categoryId', $s['scales']->id)
        ->assertSet('voicePartId', $s['bass1']->id)
        ->call('selectCandidate', $s['a']->id)
        ->set("scores.{$s['tone']->id}", 4)
        ->call('save')
        ->assertHasErrors(["scores.{$s['pitch']->id}" => 'required'])
        ->assertHasNoErrors("scores.{$s['musicality']->id}");

    expect(Score::count())->toBe(0);

    $component->set("scores.{$s['pitch']->id}", 3)
        ->call('save')
        ->assertHasNoErrors();

    expect(Score::where('candidate_id', $s['a']->id)->pluck('score', 'score_factor_id')->all())
        ->toBe([$s['tone']->id => 4, $s['pitch']->id => 3]);
});

test('category mode never saves another category\'s leftover selections', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version']])
        ->set('mode', 'category')
        ->call('selectCandidate', $s['a']->id)
        ->set("scores.{$s['musicality']->id}", 2)
        ->set("scores.{$s['tone']->id}", 4)
        ->set("scores.{$s['pitch']->id}", 3)
        ->call('save')
        ->assertHasNoErrors();

    expect(Score::where('score_factor_id', $s['musicality']->id)->exists())->toBeFalse();
});

test('the score form and recordings show only the active category in category mode', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);
    makeCategoryRecording($s['version'], $s['a'], 'Scales');
    makeCategoryRecording($s['version'], $s['a'], 'Solo');

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version']])
        ->call('selectCandidate', $s['a']->id)
        ->assertSee('Musicality (MU)')
        ->assertSee('recordings/solo.mp3')
        ->set('mode', 'category')
        ->assertSee('Tone (TO)')
        ->assertDontSee('Musicality (MU)')
        ->assertSee('recordings/scales.mp3')
        ->assertDontSee('recordings/solo.mp3');
});

test('Room Scores shows only the categories this judge has saved, in either mode', function (string $mode) {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    $otherUser = User::factory()->create(['name' => 'Other Judge']);
    $otherJudge = RoomJudge::factory()->create([
        'version_id' => $s['version']->id,
        'room_id' => $s['room']->id,
        'user_id' => $otherUser->id,
        'judge_type' => JudgeType::Judge2,
    ]);
    app(AdjudicationService::class)->saveScores($otherJudge, $s['a'], $s['version'], [$s['tone']->id => 1, $s['pitch']->id => 1, $s['musicality']->id => 1]);

    // This judge has saved Scales only.
    app(AdjudicationService::class)->saveScores($s['roomJudge'], $s['a'], $s['version'], [$s['tone']->id => 4, $s['pitch']->id => 4]);

    $component = Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => $mode])
        ->call('selectCandidate', $s['a']->id)
        ->assertSee('Room Scores')
        ->assertSee('Score Solo to see the Room\'s scores for it.', false);

    expect($component->viewData('roomScoresRubric')->pluck('id')->all())->toBe([$s['scales']->id]);
})->with(['student', 'category']);

test('Room Scores stays hidden until this judge has saved a whole category', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    app(AdjudicationService::class)->saveScores($s['roomJudge'], $s['a'], $s['version'], [$s['tone']->id => 4]);

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version']])
        ->call('selectCandidate', $s['a']->id)
        ->assertDontSee('Room Scores');
});

test('next candidate walks the segment, skips what\'s done, then crosses into the next segment', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    app(AdjudicationService::class)->saveScores($s['roomJudge'], $s['b'], $s['version'], [$s['tone']->id => 4, $s['pitch']->id => 4]);

    $component = Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category'])
        ->call('nextCandidate')
        ->assertSet('selectedCandidateId', $s['a']->id)
        ->assertSet('segmentNotice', null);

    // b is done for Scales, so the next is Bass II's c, in a new segment.
    $component->call('nextCandidate')
        ->assertSet('selectedCandidateId', $s['c']->id)
        ->assertSet('categoryId', $s['scales']->id)
        ->assertSet('voicePartId', $s['bass2']->id)
        ->assertSet('segmentNotice', 'Now Bass II: Scales')
        ->assertSee('Now Bass II: Scales');

    // Then on to Solo, Bass I, from the top of the roster: nobody has a Solo yet.
    $component->call('nextCandidate')
        ->assertSet('selectedCandidateId', min($s['a']->id, $s['b']->id))
        ->assertSet('categoryId', $s['solo']->id)
        ->assertSet('voicePartId', $s['bass1']->id);
});

test('selecting a segment opens its first unfinished candidate and filters the roster', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    app(AdjudicationService::class)->saveScores($s['roomJudge'], $s['a'], $s['version'], [$s['musicality']->id => 4]);

    $component = Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category'])
        ->call('selectSegment', $s['solo']->id, $s['bass1']->id)
        ->assertSet('selectedCandidateId', $s['b']->id);

    expect($component->viewData('rosterCandidates')->pluck('id')->sort()->values()->all())->toBe(collect([$s['a']->id, $s['b']->id])->sort()->values()->all())
        ->and($component->viewData('judgeCompletion')[$s['a']->id])->toBeTrue();
});

test('a finished segment offers the next unfinished one', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    foreach ([$s['a'], $s['b']] as $candidate) {
        app(AdjudicationService::class)->saveScores($s['roomJudge'], $candidate, $s['version'], [$s['tone']->id => 4, $s['pitch']->id => 4]);
    }

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category', 'categoryId' => $s['scales']->id, 'voicePartId' => $s['bass1']->id])
        ->assertSee('Scales · Bass I is done.')
        ->assertSee('Start Scales · Bass II');
});

test('an invalid category in the URL falls back to the first unfinished segment', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    foreach ([$s['a'], $s['b'], $s['c']] as $candidate) {
        app(AdjudicationService::class)->saveScores($s['roomJudge'], $candidate, $s['version'], [$s['tone']->id => 4, $s['pitch']->id => 4]);
    }

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category', 'categoryId' => 999999, 'voicePartId' => 999999])
        ->assertSet('categoryId', $s['solo']->id)
        ->assertSet('voicePartId', $s['bass1']->id)
        ->assertOk();
});

test('an unknown mode in the URL falls back to student mode', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'nonsense'])
        ->assertSet('mode', 'student')
        ->assertSet('categoryId', null);
});

test('switching modes partway through keeps the scores already saved', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category'])
        ->call('selectCandidate', $s['a']->id)
        ->set("scores.{$s['tone']->id}", 4)
        ->set("scores.{$s['pitch']->id}", 3)
        ->call('save')
        ->set('mode', 'student')
        ->assertSet('categoryId', null)
        ->call('selectCandidate', $s['a']->id)
        ->assertSet("scores.{$s['tone']->id}", 4)
        ->set("scores.{$s['musicality']->id}", 5)
        ->call('save')
        ->assertHasNoErrors();

    expect(Score::where('candidate_id', $s['a']->id)->count())->toBe(3);
});

test('opening a candidate in category mode logs the category and the place in the segment', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version']])
        ->call('selectCandidate', $s['c']->id)
        ->set('mode', 'category')
        ->call('selectCandidate', $s['c']->id);

    [$student, $category] = AdjudicationEvent::orderBy('id')->get()->all();

    expect($student->event)->toBe(AdjudicationEventType::CandidateOpened)
        ->and($student->score_category_id)->toBeNull()
        ->and($student->roster_position)->toBe(3)
        ->and($category->score_category_id)->toBe($s['scales']->id)
        ->and($category->roster_position)->toBe(1);
});

test('check-ins count candidate-category pairs in category mode', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);
    $s['version']->update(['judge_survey' => true]);

    // 3 candidates × 2 categories = 6 pairs: one-third at 2, two-thirds at 4, one to go at 5.
    $component = Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category']);

    $saveScales = function (Candidate $candidate) use ($component, $s): void {
        $component->call('selectCandidate', $candidate->id)
            ->set("scores.{$s['tone']->id}", 3)
            ->set("scores.{$s['pitch']->id}", 3)
            ->call('save');
    };

    $saveScales($s['a']);
    expect(JudgeSurveyResponse::count())->toBe(0);

    $saveScales($s['b']);
    $component->assertSet('checkpoint', JudgeCheckpoint::First->value);

    expect(JudgeSurveyResponse::sole()->completed_count)->toBe(2)
        ->and(JudgeSurveyResponse::sole()->roster_count)->toBe(6);
});

test('a save that jumps over a threshold still opens its check-in', function () {
    expect(JudgeCheckpoint::crossedBetween(1, 3, 6))->toBe(JudgeCheckpoint::First)
        ->and(JudgeCheckpoint::crossedBetween(2, 3, 6))->toBeNull()
        ->and(JudgeCheckpoint::crossedBetween(3, 5, 6))->toBe(JudgeCheckpoint::Final)
        ->and(JudgeCheckpoint::crossedBetween(0, 6, 6))->toBe(JudgeCheckpoint::Final)
        ->and(JudgeCheckpoint::crossedBetween(4, 4, 6))->toBeNull();
});

test('finishing the last category for the last candidate says thank you', function () {
    $user = User::factory()->create();
    actingAs($user);
    $s = makeByCategoryScenario($user);

    foreach ([$s['a'], $s['b'], $s['c']] as $candidate) {
        app(AdjudicationService::class)->saveScores($s['roomJudge'], $candidate, $s['version'], [$s['tone']->id => 4, $s['pitch']->id => 4]);
    }
    foreach ([$s['a'], $s['b']] as $candidate) {
        app(AdjudicationService::class)->saveScores($s['roomJudge'], $candidate, $s['version'], [$s['musicality']->id => 4]);
    }

    Livewire::actingAs($user)
        ->test(Adjudicate::class, ['version' => $s['version'], 'mode' => 'category'])
        ->call('selectCandidate', $s['c']->id)
        ->assertSet('categoryId', $s['solo']->id)
        ->set("scores.{$s['musicality']->id}", 4)
        ->call('save')
        ->assertDispatched('toast-show', slots: ['text' => "That's every candidate in Bass. Thank you, {$user->first_name}. This event runs on judges like you.", 'heading' => 'Scores saved.']);
});
