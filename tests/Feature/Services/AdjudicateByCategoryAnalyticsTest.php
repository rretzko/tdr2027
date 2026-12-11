<?php

declare(strict_types=1);

use App\Enums\AdjudicationEventType;
use App\Enums\JudgeType;
use App\Models\AdjudicationEvent;
use App\Models\Candidate;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RoomJudge;
use App\Models\ScoreCategory;
use App\Models\ScoreFactor;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionRoom;
use App\Models\VoicePart;
use App\Services\AdjudicationProgressService;
use App\Services\AdjudicationService;
use App\Services\JudgeMeasuresService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(fn () => actingAs(User::factory()->create()));

afterEach(fn () => Carbon::setTestNow());

/**
 * A Room with two one-factor categories (Scales, Solo), $count candidates
 * each with a 40s Scales and a 60s Solo recording, and one scoring judge.
 *
 * @return array{version: Version, judge: RoomJudge, scales: ScoreCategory, solo: ScoreCategory, scalesFactor: ScoreFactor, soloFactor: ScoreFactor, candidates: list<Candidate>, recordings: array<int, array{scales: Recording, solo: Recording}>}
 */
function byCategoryAnalyticsFixture(int $count = 1): array
{
    $version = Version::factory()->create(['event_id' => Event::factory()->create()->id]);
    $room = VersionRoom::create(['version_id' => $version->id, 'name' => 'Bass', 'tolerance' => null, 'order_by' => 1]);
    $voicePart = VoicePart::factory()->create();
    $room->voiceParts()->attach($voicePart->id);

    $category = fn (string $name, int $order): ScoreCategory => ScoreCategory::create(['event_id' => $version->event_id, 'version_id' => null, 'description' => $name, 'order_by' => $order]);
    $factor = fn (ScoreCategory $category): ScoreFactor => ScoreFactor::create([
        'event_id' => $version->event_id, 'version_id' => null, 'score_category_id' => $category->id,
        'description' => $category->description.' tone', 'abbreviation' => 'TN', 'best' => 9, 'worst' => 1,
        'interval_by' => 1, 'multiplier' => 1, 'tolerance' => null, 'order_by' => 1,
    ]);

    $scales = $category('Scales', 1);
    $solo = $category('Solo', 2);
    $scalesFactor = $factor($scales);
    $soloFactor = $factor($solo);
    $room->scoreCategories()->attach([$scales->id, $solo->id]);

    $judge = RoomJudge::factory()->create(['version_id' => $version->id, 'room_id' => $room->id, 'judge_type' => JudgeType::Judge1]);
    $uploader = User::factory()->create();

    $candidates = [];
    $recordings = [];
    for ($i = 0; $i < $count; $i++) {
        $candidate = Candidate::factory()->registered()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id]);
        $recording = fn (string $type, int $seconds): Recording => Recording::create([
            'version_id' => $version->id, 'candidate_id' => $candidate->id, 'file_type' => $type,
            'uploaded_by' => $uploader->id, 'approved_at' => now(), 'approved_by' => $uploader->id,
            'url' => 'recordings/'.strtolower($type).'.mp3', 'duration_seconds' => $seconds,
        ]);
        $candidates[] = $candidate;
        $recordings[$candidate->id] = ['scales' => $recording('Scales', 40), 'solo' => $recording('Solo', 60)];
    }

    return compact('version', 'judge', 'scales', 'solo', 'scalesFactor', 'soloFactor', 'candidates', 'recordings');
}

/**
 * @param  array<int, int>  $scores
 */
function byCategorySaveAt(array $fixture, Candidate $candidate, array $scores, string $at): void
{
    Carbon::setTestNow(Carbon::parse($at));
    app(AdjudicationService::class)->saveScores($fixture['judge'], $candidate, $fixture['version'], $scores);
    Carbon::setTestNow();
}

function byCategoryLog(array $fixture, Candidate $candidate, AdjudicationEventType $type, string $at, ?Recording $recording = null, ?int $position = null, ?ScoreCategory $category = null): void
{
    Carbon::setTestNow(Carbon::parse($at));
    AdjudicationEvent::create([
        'version_id' => $fixture['version']->id,
        'room_judge_id' => $fixture['judge']->id,
        'candidate_id' => $candidate->id,
        'recording_id' => $recording?->id,
        'score_category_id' => $category?->id,
        'event' => $type,
        'position_seconds' => $position,
    ]);
    Carbon::setTestNow();
}

test('listening is measured per category save, against that category\'s recording only', function () {
    $f = byCategoryAnalyticsFixture();
    $candidate = $f['candidates'][0];
    ['scales' => $scales, 'solo' => $solo] = $f['recordings'][$candidate->id];

    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 14:00:00', category: $f['scales']);
    byCategoryLog($f, $candidate, AdjudicationEventType::RecordingPlayed, '2026-12-01 14:00:01', $scales, 0);
    byCategoryLog($f, $candidate, AdjudicationEventType::RecordingEnded, '2026-12-01 14:00:41', $scales, 40);
    byCategorySaveAt($f, $candidate, [$f['scalesFactor']->id => 5], '2026-12-01 14:00:45');

    // Hours later, the Solo: heard only half of it.
    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 17:00:00', category: $f['solo']);
    byCategoryLog($f, $candidate, AdjudicationEventType::RecordingPlayed, '2026-12-01 17:00:01', $solo, 0);
    byCategoryLog($f, $candidate, AdjudicationEventType::RecordingPaused, '2026-12-01 17:00:31', $solo, 30);
    byCategorySaveAt($f, $candidate, [$f['soloFactor']->id => 5], '2026-12-01 17:00:35');

    $progress = app(AdjudicationProgressService::class)->forVersion($f['version'], Carbon::parse('2026-12-01 18:00:00'));
    $row = $progress['rooms'][0]['judges'][0];

    // Scales 100%, Solo 50%: two measures averaging 75, one short.
    expect($row['listening'])->toBe(['measured' => 2, 'heardPercent' => 75, 'short' => 1]);
});

test('pace from category saves is scaled up to a whole sheet', function () {
    $f = byCategoryAnalyticsFixture(2);
    [$first, $second] = $f['candidates'];

    byCategorySaveAt($f, $first, [$f['scalesFactor']->id => 5], '2026-12-01 14:00:00');
    byCategorySaveAt($f, $second, [$f['scalesFactor']->id => 5], '2026-12-01 14:01:00');
    byCategorySaveAt($f, $first, [$f['soloFactor']->id => 5], '2026-12-01 14:02:00');
    byCategorySaveAt($f, $second, [$f['soloFactor']->id => 5], '2026-12-01 14:03:00');

    $row = app(AdjudicationProgressService::class)->forVersion($f['version'], Carbon::parse('2026-12-01 18:00:00'))['rooms'][0]['judges'][0];

    // Three 60s gaps, each half a sheet: 120s a sheet.
    expect($row['paceSeconds'])->toBe(120)
        ->and($row['sittings'])->toBe(1)
        ->and($row['completed'])->toBe(2);
});

test('a judge part-way through by category is in progress, not just started', function () {
    $f = byCategoryAnalyticsFixture(2);

    foreach ($f['candidates'] as $index => $candidate) {
        byCategorySaveAt($f, $candidate, [$f['scalesFactor']->id => 5], '2026-11-25 14:0'.$index.':00');
    }

    $row = app(AdjudicationProgressService::class)->forVersion($f['version'], Carbon::parse('2026-12-01 18:00:00'))['rooms'][0]['judges'][0];

    expect($row['completed'])->toBe(0)
        ->and($row['status'])->toBe('in_progress');
});

test('opening and playing a new category after an earlier category\'s save is not a review pass', function () {
    $f = byCategoryAnalyticsFixture();
    $candidate = $f['candidates'][0];
    ['scales' => $scales, 'solo' => $solo] = $f['recordings'][$candidate->id];

    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 14:00:00', category: $f['scales']);
    byCategorySaveAt($f, $candidate, [$f['scalesFactor']->id => 5], '2026-12-01 14:00:45');
    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 17:00:00', category: $f['solo']);
    byCategoryLog($f, $candidate, AdjudicationEventType::RecordingPlayed, '2026-12-01 17:00:01', $solo, 0);
    byCategorySaveAt($f, $candidate, [$f['soloFactor']->id => 5], '2026-12-01 17:00:35');

    $measures = fn (): array => app(JudgeMeasuresService::class)->forVersion($f['version'])[0]['judges'][0]['review'];

    expect($measures())->toBe(['revised' => 0, 'reopened' => 0, 'replays' => 0]);

    // Going back to the Scales after saving them is a reopen and a replay.
    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 18:00:00', category: $f['scales']);
    byCategoryLog($f, $candidate, AdjudicationEventType::RecordingPlayed, '2026-12-01 18:00:05', $scales, 0);

    expect($measures())->toBe(['revised' => 0, 'reopened' => 1, 'replays' => 1]);
});

test('a student-mode open counts as a reopen only once every category was saved', function () {
    $f = byCategoryAnalyticsFixture();
    $candidate = $f['candidates'][0];

    byCategorySaveAt($f, $candidate, [$f['scalesFactor']->id => 5], '2026-12-01 14:00:00');
    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 15:00:00');
    byCategorySaveAt($f, $candidate, [$f['soloFactor']->id => 5], '2026-12-01 15:01:00');

    $measures = fn (): array => app(JudgeMeasuresService::class)->forVersion($f['version'])[0]['judges'][0]['review'];

    expect($measures()['reopened'])->toBe(0);

    byCategoryLog($f, $candidate, AdjudicationEventType::CandidateOpened, '2026-12-01 16:00:00');

    expect($measures()['reopened'])->toBe(1);
});
