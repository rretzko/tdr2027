<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Enums\EventStatus;
use App\Models\Candidate;
use App\Models\Event;
use App\Models\User;
use App\Models\Version;
use App\Services\ScorecardSummaryService;
use App\Services\VersionAnalyticsSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    // CandidateObserver writes candidate_status_history rows keyed by Auth::id().
    actingAs(User::factory()->create());
});

/**
 * @param  array<string, mixed>  $registration
 * @param  array<string, mixed>  $adjudication
 * @param  array<string, mixed>  $selection
 * @return list<array{tone: string, headline: string, detail: string, tab: string, weight: int}>
 */
function summaryFindings(array $registration = [], array $adjudication = [], array $selection = [], ?Version $version = null): array
{
    return app(ScorecardSummaryService::class)->fromSections($version ?? Version::factory()->create(), $registration, $adjudication, $selection);
}

/**
 * @param  list<array{tone: string, headline: string, detail: string, tab: string, weight: int}>  $findings
 * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
 */
function summaryFinding(array $findings, string $headlineStart): ?array
{
    return collect($findings)->first(fn (array $finding): bool => str_starts_with($finding['headline'], $headlineStart));
}

/**
 * @return array<string, mixed>
 */
function summaryStudentReturn(int $acceptedPercent, int $notAcceptedPercent): array
{
    return ['studentReturn' => [
        'resultsReleased' => true,
        'outcomes' => [
            ['key' => 'accepted', 'students' => 100, 'registered' => $acceptedPercent, 'registeredPercent' => $acceptedPercent, 'onRosterOnly' => 30, 'notOnRoster' => 5, 'decided' => $acceptedPercent, 'acceptedAgain' => 50],
            ['key' => 'notAccepted', 'students' => 100, 'registered' => $notAcceptedPercent, 'registeredPercent' => $notAcceptedPercent, 'onRosterOnly' => 60, 'notOnRoster' => 4, 'decided' => 36, 'acceptedAgain' => 20],
        ],
    ]];
}

test('nothing is found in empty sections', function () {
    expect(summaryFindings())->toBe([]);
});

test('not-accepted students coming back far less often needs attention', function () {
    $finding = summaryFinding(summaryFindings(summaryStudentReturn(65, 29)), "Students who weren't accepted");

    expect($finding['tone'])->toBe(ScorecardSummaryService::TONE_ATTENTION)
        ->and($finding['tab'])->toBe('registration')
        ->and($finding['detail'])->toContain('Only 29% of last year\'s not-accepted students registered again, against 65%')
        ->and($finding['detail'])->toContain('60 of them were still on a teacher\'s roster')
        ->and($finding['detail'])->toContain('20 of 36 were accepted this time')
        ->and($finding['weight'])->toBe(64);

    expect(summaryFinding(summaryFindings(summaryStudentReturn(60, 55)), "Students who weren't accepted"))->toBeNull();
});

test('overpaid fees are weighted as students at the average fee', function () {
    $finding = summaryFinding(summaryFindings([
        'counts' => ['registeredStudents' => 100],
        'fees' => ['dueCents' => 300000, 'paidCents' => 315000, 'outstandingCents' => -15000, 'waivedCents' => 0],
    ]), 'Fees paid are');

    expect($finding['headline'])->toBe('Fees paid are $150 more than fees due')
        ->and($finding['detail'])->toContain('refund')
        ->and($finding['weight'])->toBe(5);
});

test('a rounding-sized fee balance is not a finding', function () {
    expect(summaryFindings([
        'counts' => ['registeredStudents' => 100],
        'fees' => ['dueCents' => 300000, 'paidCents' => 299900, 'outstandingCents' => 100, 'waivedCents' => 0],
    ]))->toBe([]);
});

test('the tolerance is flagged when candidates fall outside it, called loose when it can\'t fire, and good otherwise', function () {
    $rooms = fn (int $outside, bool $loose): array => [
        'totals' => ['percent' => 100, 'candidates' => 50],
        'judgeMeasures' => [
            ['room' => ['name' => 'A'], 'judges' => [], 'tolerance' => ['outside' => $outside, 'loose' => $loose]],
            ['room' => ['name' => 'B'], 'judges' => [], 'tolerance' => ['outside' => 0, 'loose' => $loose]],
        ],
    ];

    expect(summaryFindings([], $rooms(2, false))[0]['headline'])->toBe('2 candidates had judges disagree by more than the tolerance')
        ->and(summaryFindings([], $rooms(0, true))[0]['headline'])->toBe('The tolerance is too loose to catch disagreements in 2 of 2 Rooms')
        ->and(summaryFindings([], $rooms(0, false))[0]['tone'])->toBe(ScorecardSummaryService::TONE_GOOD);
});

test('Scales vs Solo agreement uses the Adjudication tab\'s words for its strength', function () {
    $findings = summaryFindings([], ['agreement' => ['r' => 0.66, 'candidates' => 200, 'gaps' => array_fill(0, 12, [])]]);
    $finding = summaryFinding($findings, 'Scales and Solo');

    expect($finding['headline'])->toBe('Scales and Solo scores measure different skills')
        ->and($finding['detail'])->toContain('tracked their ranking in the other moderately (correlation 0.66)')
        ->and($finding['detail'])->toContain('12 students ranked 50 or more percentile points apart')
        ->and($finding['weight'])->toBe(68);

    expect(summaryFinding(summaryFindings([], ['agreement' => ['r' => 0.75, 'candidates' => 200, 'gaps' => []]]), 'Scales and Solo')['headline'])
        ->toBe('Scales and Solo ranked students much the same');
});

test('voice parts that accepted everyone are noted', function () {
    $line = fn (string $name, int $id, int $pool, int $accepted): array => [
        'voicePart' => ['id' => $id, 'name' => $name], 'pool' => $pool, 'accepted' => $accepted,
        'nearAccepted' => 0, 'nearMissed' => 0, 'tiedMissed' => 0,
    ];

    $finding = summaryFinding(summaryFindings([], [], ['analysis' => [
        'outcomes' => ['decided' => 0],
        'lines' => [$line('Tenor I', 1, 9, 9), $line('Soprano I', 2, 40, 25)],
    ]]), 'One voice part');

    expect($finding['detail'])->toStartWith('Tenor I: 9 students');
});

test('acceptance is compared with last year\'s Version of the event', function () {
    $event = Event::factory()->create();
    $prior = Version::factory()->create(['event_id' => $event->id, 'senior_class_of' => 2026]);
    $current = Version::factory()->create(['event_id' => $event->id, 'senior_class_of' => 2027]);
    Candidate::factory()->count(2)->create(['version_id' => $prior->id, 'status' => CandidateStatus::Accepted]);
    Candidate::factory()->count(2)->create(['version_id' => $prior->id, 'status' => CandidateStatus::NotAccepted]);

    $finding = summaryFinding(summaryFindings([], [], ['analysis' => [
        'outcomes' => ['decided' => 4, 'accepted' => 3, 'declined' => 0, 'acceptRate' => 75],
        'lines' => [],
    ]], $current), '75% of students were accepted');

    expect($finding['detail'])->toContain('Last year it was 50% (2 of 4).');
});

test('findings rank by tone then weight, keep ten, and keep a "went well" finding', function () {
    $registration = [
        ...summaryStudentReturn(65, 29),
        'counts' => ['registeredStudents' => 100],
        'fees' => ['dueCents' => 300000, 'paidCents' => 200000, 'outstandingCents' => 100000, 'waivedCents' => 0],
        'strandedPending' => ['count' => 12, 'teachers' => [['name' => 'Pat Director', 'count' => 6]]],
        'retention' => [
            'final' => true,
            'prior' => ['name' => 'Last Year'],
            'schools' => ['prior' => 30, 'retained' => 30, 'retainedPercent' => 100, 'notBack' => 0, 'new' => 2],
            'students' => ['prior' => 400, 'current' => 300, 'retainedChange' => -100, 'notBackLost' => 0, 'newGained' => 0],
            'teachers' => ['current' => 30, 'newToEvent' => 3, 'newToEventStudents' => 20, 'newToTdr' => 1],
            'notBack' => [
                ['name' => 'Gone High', 'priorStudents' => 9, 'priorTeachers' => [], 'invited' => []],
            ],
            'fewer' => [],
        ],
    ];
    $adjudication = [
        'agreement' => ['r' => 0.5, 'candidates' => 200, 'gaps' => []],
        'totals' => ['percent' => 100, 'candidates' => 150],
        'judgeMeasures' => [['room' => ['name' => 'A'], 'judges' => [], 'tolerance' => ['outside' => 3, 'loose' => false]]],
    ];
    $line = fn (int $id): array => ['voicePart' => ['id' => $id, 'name' => "Part {$id}"], 'pool' => 10, 'accepted' => 10, 'nearAccepted' => 4, 'nearMissed' => 4, 'tiedMissed' => 1];
    $selection = ['analysis' => ['outcomes' => ['decided' => 300, 'accepted' => 200, 'declined' => 0, 'acceptRate' => 67], 'lines' => [$line(1), $line(2)]]];

    $findings = summaryFindings($registration, $adjudication, $selection);
    $tones = array_column($findings, 'tone');

    expect($findings)->toHaveCount(ScorecardSummaryService::MAX_FINDINGS)
        ->and($tones[0])->toBe(ScorecardSummaryService::TONE_ATTENTION)
        ->and($findings[0]['headline'])->toBe('Registrations fell from 400 to 300')
        ->and(end($tones))->toBe(ScorecardSummaryService::TONE_GOOD);

    // Within a tone, heavier findings come first.
    $attention = array_values(array_filter($findings, fn (array $finding): bool => $finding['tone'] === ScorecardSummaryService::TONE_ATTENTION));
    $weights = array_column($attention, 'weight');
    $sorted = $weights;
    rsort($sorted);
    expect($weights)->toBe($sorted);
});

test('a closed Version with a snapshot is summarized from the snapshot, others live', function () {
    $version = Version::factory()->create(['event_id' => Event::factory()->create()->id, 'status' => EventStatus::Closed]);
    app(VersionAnalyticsSnapshotService::class)->capture($version);
    $service = app(ScorecardSummaryService::class);

    expect($service->forVersion($version)['source'])->toBe('snapshot');

    $open = Version::factory()->create(['event_id' => Event::factory()->create()->id]);
    Cache::flush();

    expect($service->forVersion($open)['source'])->toBe('live')
        ->and(Cache::has("scorecard-summary:{$open->id}:".substr((string) md5_file((new ReflectionClass(ScorecardSummaryService::class))->getFileName()), 0, 12)))->toBeTrue();
});

test('the summary partial groups findings by tone and links to their tab', function () {
    $html = view('livewire.events.version-scorecard-summary', ['summary' => [
        'source' => 'live',
        'asOf' => now(),
        'findings' => summaryFindings(summaryStudentReturn(65, 29)),
    ]])->render();

    expect($html)->toContain('Needs attention')
        ->toContain('Students who weren&#039;t accepted mostly didn&#039;t come back')
        ->toContain('See Registration')
        ->toContain('Refresh');
});

test('registration change is only compared with last year once the Postmark Deadline has passed', function () {
    $retention = fn (bool $final): array => ['retention' => [
        'final' => $final,
        'prior' => ['name' => 'Last Year'],
        'schools' => ['prior' => 1, 'retained' => 0, 'retainedPercent' => 0, 'notBack' => 1, 'new' => 0],
        'students' => ['prior' => 50, 'current' => 10, 'retainedChange' => 0, 'notBackLost' => -40, 'newGained' => 0],
        'teachers' => ['current' => 0, 'newToEvent' => 0, 'newToEventStudents' => 0, 'newToTdr' => 0],
        'notBack' => [],
        'fewer' => [],
    ]];

    expect(summaryFindings($retention(false)))->toBe([])
        ->and(summaryFindings($retention(true))[0]['headline'])->toBe('Registrations fell from 50 to 10');
});
