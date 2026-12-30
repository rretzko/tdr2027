<?php

declare(strict_types=1);

use App\Enums\AuditionType;
use App\Enums\JudgeType;
use App\Livewire\Events\TabRoom\AddEditScores;
use App\Models\Candidate;
use App\Models\CandidateUploadFile;
use App\Models\Ensemble;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingReplacement;
use App\Models\RoomJudge;
use App\Models\Score;
use App\Models\ScoreCategory;
use App\Models\ScoreFactor;
use App\Models\Student;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionDate;
use App\Models\VersionRoom;
use App\Models\VersionUploadFile;
use App\Models\VoicePart;
use App\Services\AdjudicationService;
use App\Services\RegistrationHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

/**
 * A Tab Room Manager, an active Version, one Room/judge/one-factor rubric,
 * and a registered Candidate — everything search()/save()/changeVoicePart()
 * need. Mirrors AdjudicateTest.php's makeAdjudicationScenario(), but the
 * acting user is a Tab Room Manager, not the RoomJudge themselves.
 *
 * @return array{manager: User, version: Version, room: VersionRoom, roomJudge: RoomJudge, factor: ScoreFactor, candidate: Candidate, voicePart: VoicePart}
 */
function makeTabRoomScenario(): array
{
    $manager = User::factory()->create();
    actingAs($manager); // CandidateObserver logs status history against the acting user.
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $room = VersionRoom::create(['version_id' => $version->id, 'name' => 'Room 1', 'order_by' => 1]);
    $roomJudge = RoomJudge::factory()->create([
        'version_id' => $version->id,
        'room_id' => $room->id,
        'judge_type' => JudgeType::HeadJudge,
    ]);

    $voicePart = VoicePart::factory()->create();
    $room->voiceParts()->attach($voicePart->id);

    $category = ScoreCategory::create(['event_id' => $event->id, 'version_id' => null, 'description' => 'Scales', 'order_by' => 1]);
    $factor = ScoreFactor::create([
        'event_id' => $event->id,
        'version_id' => null,
        'score_category_id' => $category->id,
        'description' => 'Tone',
        'abbreviation' => 'TN',
        'best' => 5,
        'worst' => 1,
        'interval_by' => 1,
        'multiplier' => 1,
        'tolerance' => null,
        'order_by' => 1,
    ]);
    $room->scoreCategories()->attach($category->id);

    $candidate = Candidate::factory()->registered()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id]);

    return compact('manager', 'version', 'room', 'roomJudge', 'factor', 'candidate', 'voicePart');
}

test('mount succeeds for a Tab Room Manager', function () {
    ['manager' => $manager, 'version' => $version] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->assertOk();
});

test('mount aborts with 403 for a user with no Tab Room Manager role', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);

    Livewire::actingAs($user)
        ->test(AddEditScores::class, ['version' => $version])
        ->assertStatus(403);
});

test('search by exact candidate id selects the candidate and defaults to its first room/judge', function () {
    ['manager' => $manager, 'version' => $version, 'roomJudge' => $roomJudge, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->set('candidateIdSearch', (string) $candidate->id)
        ->call('search')
        ->assertSet('selectedCandidateId', $candidate->id)
        ->assertSet('selectedJudgeId', $roomJudge->id);
});

test('search with no match leaves no candidate selected', function () {
    ['manager' => $manager, 'version' => $version] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->set('candidateIdSearch', '999999')
        ->call('search')
        ->assertSet('selectedCandidateId', null);
});

test('search by last name with multiple hits returns a pick list instead of auto-selecting', function () {
    ['manager' => $manager, 'version' => $version, 'voicePart' => $voicePart] = makeTabRoomScenario();

    $userA = User::factory()->create(['last_name' => 'Smith']);
    $studentA = Student::factory()->create(['user_id' => $userA->id]);
    $candidateA = Candidate::factory()->registered()->create(['version_id' => $version->id, 'student_id' => $studentA->id, 'voice_part_id' => $voicePart->id]);

    $userB = User::factory()->create(['last_name' => 'Smith']);
    $studentB = Student::factory()->create(['user_id' => $userB->id]);
    $candidateB = Candidate::factory()->registered()->create(['version_id' => $version->id, 'student_id' => $studentB->id, 'voice_part_id' => $voicePart->id]);

    $component = Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->set('lastNameSearch', 'Smith')
        ->call('search')
        ->assertSet('selectedCandidateId', null);

    expect($component->get('matches'))->toHaveCount(2);
    expect(collect($component->get('matches'))->pluck('id')->all())->toEqualCanonicalizing([$candidateA->id, $candidateB->id]);
});

test('save persists a score with overridden_by_user_id stamped to the acting Tab Room Manager', function () {
    ['manager' => $manager, 'version' => $version, 'roomJudge' => $roomJudge, 'factor' => $factor, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set("scores.{$factor->id}", 4)
        ->call('save')
        ->assertHasNoErrors();

    $row = Score::where('judge_id', $roomJudge->id)->where('candidate_id', $candidate->id)->first();
    expect($row->score)->toBe(4);
    expect($row->overridden_by_user_id)->toBe($manager->id);
    expect($row->overridden_at)->not->toBeNull();
});

test('the Judge Summary Table flags an out-of-tolerance room after saving a score that breaks it', function () {
    $manager = User::factory()->create();
    actingAs($manager);
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $room = VersionRoom::create(['version_id' => $version->id, 'name' => 'Room 1', 'tolerance' => 2, 'order_by' => 1]);
    $judgeA = RoomJudge::factory()->create(['version_id' => $version->id, 'room_id' => $room->id, 'judge_type' => JudgeType::HeadJudge]);
    $judgeB = RoomJudge::factory()->create(['version_id' => $version->id, 'room_id' => $room->id, 'judge_type' => JudgeType::Judge2]);

    $voicePart = VoicePart::factory()->create();
    $room->voiceParts()->attach($voicePart->id);

    $category = ScoreCategory::create(['event_id' => $event->id, 'version_id' => null, 'description' => 'Scales', 'order_by' => 1]);
    $factor = ScoreFactor::create([
        'event_id' => $event->id,
        'version_id' => null,
        'score_category_id' => $category->id,
        'description' => 'Tone',
        'abbreviation' => 'TN',
        'best' => 5,
        'worst' => 1,
        'interval_by' => 1,
        'multiplier' => 1,
        'tolerance' => null,
        'order_by' => 1,
    ]);
    $room->scoreCategories()->attach($category->id);

    $candidate = Candidate::factory()->registered()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id]);

    // Judge A already scored high; Judge B is about to score far lower,
    // breaking the room's 2-point tolerance (5 - 1 = 4 > 2).
    app(AdjudicationService::class)->saveScores($judgeA, $candidate, $version, [$factor->id => 5]);

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->call('selectJudge', $judgeB->id)
        ->set("scores.{$factor->id}", 1)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('2-point tolerance');
});

test('changeVoicePart removes existing scores and non-relevant recordings, then re-derives rooms for the new voice part', function () {
    // The recordings card renders S3 temporary URLs for the approved recording below.
    Storage::fake('s3');

    ['manager' => $manager, 'version' => $version, 'room' => $room, 'roomJudge' => $roomJudge, 'factor' => $factor, 'candidate' => $candidate] = makeTabRoomScenario();

    app(AdjudicationService::class)->saveScores($roomJudge, $candidate, $version, [$factor->id => 4]);

    $newVoicePart = VoicePart::factory()->create();
    Ensemble::factory()->create(['event_id' => $version->event_id])->voiceParts()->attach($newVoicePart->id);
    $newRoom = VersionRoom::create(['version_id' => $version->id, 'name' => 'Room 2', 'order_by' => 2]);
    $newRoom->voiceParts()->attach($newVoicePart->id);
    $newCategory = ScoreCategory::create(['event_id' => $version->event_id, 'version_id' => null, 'description' => 'Solo', 'order_by' => 2]);
    $newRoom->scoreCategories()->attach($newCategory->id);

    $approver = User::factory()->create();
    $nonRelevant = Recording::create([
        'version_id' => $version->id,
        'candidate_id' => $candidate->id,
        'file_type' => 'Scales',
        'uploaded_by' => $approver->id,
        'approved_at' => now(),
        'approved_by' => $approver->id,
        'url' => 'recordings/scales.mp3',
    ]);

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set('newVoicePartId', (string) $newVoicePart->id)
        ->call('changeVoicePart')
        ->assertHasErrors('recording_decision')
        ->set('recording_decision', 'match')
        ->call('changeVoicePart')
        ->assertSet('selectedCandidateId', $candidate->id);

    expect(Score::where('candidate_id', $candidate->id)->count())->toBe(0);
    expect(Recording::find($nonRelevant->id))->toBeNull();
    expect($candidate->fresh()->voice_part_id)->toBe($newVoicePart->id);
});

test('search finds a candidate already resolved by Ensemble Cut-offs, and warns that cut-offs need re-evaluating', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();
    $candidate->update(['status' => 'accepted']);

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->set('candidateIdSearch', (string) $candidate->id)
        ->call('search')
        ->assertSet('selectedCandidateId', $candidate->id)
        ->assertSee('already been resolved by Ensemble Cut-offs')
        ->assertDontSee('the audition must be');
});

test('a registered candidate shows no cut-off warning', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->assertDontSee('already been resolved by Ensemble Cut-offs');
});

test('an accepted candidate on an active version can still have scores saved', function () {
    ['manager' => $manager, 'version' => $version, 'roomJudge' => $roomJudge, 'factor' => $factor, 'candidate' => $candidate] = makeTabRoomScenario();
    $candidate->update(['status' => 'accepted']);

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set("scores.{$factor->id}", 3)
        ->call('save')
        ->assertHasNoErrors();

    expect(Score::where('judge_id', $roomJudge->id)->where('candidate_id', $candidate->id)->value('score'))->toBe(3);
});

test('a closed version shows scores with a reopen advisory linking to Close Audition, and suppresses the cut-off warning', function () {
    ['manager' => $manager, 'version' => $version, 'roomJudge' => $roomJudge, 'factor' => $factor, 'candidate' => $candidate] = makeTabRoomScenario();
    app(AdjudicationService::class)->saveScores($roomJudge, $candidate, $version, [$factor->id => 4]);
    $candidate->update(['status' => 'accepted']);
    $version->update(['status' => 'closed']);

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->assertSet("scores.{$factor->id}", 4)
        ->assertSee('To change scores, the audition must be')
        ->assertSee(route('events.versions.tab-room.close', $version), escape: false)
        ->assertDontSee('already been resolved by Ensemble Cut-offs');
});

test('save is rejected on a closed version', function () {
    ['manager' => $manager, 'version' => $version, 'roomJudge' => $roomJudge, 'factor' => $factor, 'candidate' => $candidate] = makeTabRoomScenario();

    $component = Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set("scores.{$factor->id}", 4);

    $version->update(['status' => 'closed']);

    $component->call('save')->assertStatus(422);

    expect(Score::where('judge_id', $roomJudge->id)->where('candidate_id', $candidate->id)->exists())->toBeFalse();
});

test('changeVoicePart is rejected on a closed version', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate, 'voicePart' => $voicePart] = makeTabRoomScenario();
    $newVoicePart = VoicePart::factory()->create();

    $component = Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set('newVoicePartId', (string) $newVoicePart->id);

    $version->update(['status' => 'closed']);

    $component->call('changeVoicePart')->assertStatus(422);

    expect($candidate->fresh()->voice_part_id)->toBe($voicePart->id);
});

/**
 * A recording for the given candidate, approved unless told otherwise.
 * Named distinctly from AdjudicateTest's makeTrackedRecording() — Pest
 * test-file helpers are global across the suite.
 */
function makeTabRoomRecording(Version $version, Candidate $candidate, string $fileType = 'Scales', bool $approved = true): Recording
{
    $uploader = User::factory()->create();

    return Recording::create([
        'version_id' => $version->id,
        'candidate_id' => $candidate->id,
        'file_type' => $fileType,
        'uploaded_by' => $uploader->id,
        'approved_at' => $approved ? now() : null,
        'approved_by' => $approved ? $uploader->id : null,
        'url' => 'recordings/'.strtolower($fileType).'.mp3',
    ]);
}

test('the selected Room\'s approved recordings are playable for a remote audition', function () {
    Storage::fake('s3');
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();
    makeTabRoomRecording($version, $candidate);

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->assertSee('Recordings — Room 1')
        ->assertSeeHtml('<audio controls')
        ->assertSee('recordings/scales.mp3')
        ->assertDontSeeHtml('trackRecording');
});

test('recordings play in a video player when the Version collects video', function () {
    Storage::fake('s3');
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();
    $version->update(['upload_type' => 'video']);
    makeTabRoomRecording($version, $candidate);

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->assertSeeHtml('<video controls')
        ->assertDontSeeHtml('<audio controls');
});

test('unapproved recordings and ones outside the Room\'s rubric are not shown', function () {
    Storage::fake('s3');
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();
    makeTabRoomRecording($version, $candidate, approved: false);
    makeTabRoomRecording($version, $candidate, fileType: 'Solo');

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->assertSee('No approved recordings for this Room\'s score categories.', escape: false)
        ->assertDontSeeHtml('<audio controls');
});

test('the recordings card is hidden for an in-person audition', function () {
    Storage::fake('s3');
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();
    $version->update(['audition_type' => AuditionType::InPerson]);
    makeTabRoomRecording($version, $candidate);

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->assertDontSee('Recordings — Room 1')
        ->assertDontSeeHtml('<audio controls');
});

/**
 * Change Recordings: a Scales + Solo rubric in Room 1, an approved upload and
 * synced recording for each, and one judge score in each category.
 *
 * @return array{manager: User, version: Version, candidate: Candidate, scalesUpload: CandidateUploadFile, soloUpload: CandidateUploadFile, teacherUserId: int}
 */
function makeChangeRecordingsScenario(): array
{
    Storage::fake('s3');
    $scenario = makeTabRoomScenario();
    ['version' => $version, 'room' => $room, 'roomJudge' => $roomJudge, 'factor' => $scalesFactor, 'candidate' => $candidate] = $scenario;

    $soloCategory = ScoreCategory::create(['event_id' => $version->event_id, 'version_id' => null, 'description' => 'Solo', 'order_by' => 2]);
    $soloFactor = ScoreFactor::create([
        'event_id' => $version->event_id, 'version_id' => null, 'score_category_id' => $soloCategory->id,
        'description' => 'Musicality', 'abbreviation' => 'MU', 'best' => 5, 'worst' => 1,
        'interval_by' => 1, 'multiplier' => 1, 'tolerance' => null, 'order_by' => 1,
    ]);
    $room->scoreCategories()->attach($soloCategory->id);

    $teacherUserId = (int) $candidate->teacher->user_id;
    $uploads = [];
    foreach (['Scales' => 1, 'Solo' => 2] as $name => $order) {
        $slot = VersionUploadFile::create(['version_id' => $version->id, 'name' => $name, 'order_by' => $order]);
        $uploads[$name] = CandidateUploadFile::create([
            'candidate_id' => $candidate->id, 'version_upload_file_id' => $slot->id, 'voice_part_id' => $candidate->voice_part_id,
            'uploaded_by_user_id' => $teacherUserId, 'url' => 'candidateUploads/old-'.strtolower($name).'.mp3',
            'original_filename' => "old-{$name}.mp3", 'status' => 'approved', 'uploaded_at' => now(),
            'decided_at' => now(), 'decided_by_user_id' => $teacherUserId,
        ]);
        Recording::create([
            'version_id' => $version->id, 'candidate_id' => $candidate->id, 'file_type' => $name,
            'uploaded_by' => $teacherUserId, 'approved_at' => now(), 'approved_by' => $teacherUserId,
            'url' => 'candidateUploads/old-'.strtolower($name).'.mp3', 'voice_part_id' => $candidate->voice_part_id,
        ]);
    }

    app(AdjudicationService::class)->saveScores($roomJudge, $candidate, $version, [$scalesFactor->id => 4, $soloFactor->id => 3]);

    return [
        'manager' => $scenario['manager'], 'version' => $version, 'candidate' => $candidate,
        'scalesUpload' => $uploads['Scales'], 'soloUpload' => $uploads['Solo'], 'teacherUserId' => $teacherUserId,
    ];
}

test('Change Recordings replaces an approved recording, sends it to judges, removes only that category\'s scores and logs the change', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate, 'scalesUpload' => $scalesUpload, 'soloUpload' => $soloUpload, 'teacherUserId' => $teacherUserId] = makeChangeRecordingsScenario();
    Storage::disk('s3')->put('candidateUploads/old-scales.mp3', 'old');

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->set("replacementFiles.{$scalesUpload->id}", UploadedFile::fake()->create('new-scales.mp3', 100))
        ->set('caveatsAcknowledged', true)
        ->call('replaceRecordings')
        ->assertHasNoErrors();

    $scalesUpload->refresh();
    expect($scalesUpload->getRawOriginal('status'))->toBe('approved')
        ->and($scalesUpload->uploaded_by_user_id)->toBe($manager->id)
        ->and($scalesUpload->decided_by_user_id)->toBe($teacherUserId)
        ->and($scalesUpload->original_filename)->toBe('new-scales.mp3')
        ->and($scalesUpload->url)->not->toBe('candidateUploads/old-scales.mp3');

    $recording = Recording::where('candidate_id', $candidate->id)->where('file_type', 'Scales')->sole();
    expect($recording->url)->toBe($scalesUpload->url)
        ->and($recording->uploaded_by)->toBe($manager->id)
        ->and($recording->approved_by)->toBe($teacherUserId);

    // Only the Scales score is gone; Solo's stays, and its upload is untouched.
    expect(Score::where('candidate_id', $candidate->id)->pluck('score')->all())->toBe([3])
        ->and($soloUpload->fresh()->url)->toBe('candidateUploads/old-solo.mp3');

    // The old file is kept and the change is logged.
    Storage::disk('s3')->assertExists('candidateUploads/old-scales.mp3');
    $log = RecordingReplacement::sole();
    expect($log->file_type)->toBe('Scales')
        ->and($log->previous_url)->toBe('candidateUploads/old-scales.mp3')
        ->and($log->new_url)->toBe($scalesUpload->url)
        ->and($log->scores_removed)->toBe(1)
        ->and($log->replaced_by_user_id)->toBe($manager->id);
});

test('Change Recordings requires the caveats acknowledgement and at least one file', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeChangeRecordingsScenario();

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->call('replaceRecordings')
        ->assertHasErrors(['caveatsAcknowledged', 'replacementFiles']);

    expect(RecordingReplacement::count())->toBe(0)
        ->and(Score::where('candidate_id', $candidate->id)->count())->toBe(2);
});

test('Change Recordings ignores uploads that are not approved', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate, 'soloUpload' => $soloUpload] = makeChangeRecordingsScenario();
    $soloUpload->update(['status' => 'pending']);

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->set("replacementFiles.{$soloUpload->id}", UploadedFile::fake()->create('new-solo.mp3', 100))
        ->set('caveatsAcknowledged', true)
        ->call('replaceRecordings')
        ->assertHasErrors(['replacementFiles']);

    expect(RecordingReplacement::count())->toBe(0);
});

test('Change Recordings rejects a file with the wrong extension', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate, 'scalesUpload' => $scalesUpload] = makeChangeRecordingsScenario();

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->set("replacementFiles.{$scalesUpload->id}", UploadedFile::fake()->create('scales.pdf', 100))
        ->set('caveatsAcknowledged', true)
        ->call('replaceRecordings')
        ->assertHasErrors(["replacementFiles.{$scalesUpload->id}"]);

    expect(RecordingReplacement::count())->toBe(0);
});

test('Change Recordings still works after the teacher cut-off', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate, 'scalesUpload' => $scalesUpload] = makeChangeRecordingsScenario();
    VersionDate::create(['version_id' => $version->id, 'date_type' => 'final_teacher_changes', 'start_at' => now()->subDay()]);
    expect($version->fresh()->registrationClosedToTeachers())->toBeTrue();

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->set("replacementFiles.{$scalesUpload->id}", UploadedFile::fake()->create('new-scales.mp3', 100))
        ->set('caveatsAcknowledged', true)
        ->call('replaceRecordings')
        ->assertHasNoErrors();

    expect(RecordingReplacement::count())->toBe(1);
});

test('Change Recordings is rejected on a closed version', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeChangeRecordingsScenario();
    $version->update(['status' => 'closed']);

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->assertStatus(422);
});

test('Change Recordings is hidden and refused for an in-person audition', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeChangeRecordingsScenario();
    $version->update(['audition_type' => AuditionType::InPerson]);

    $component = Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version]);

    $component->assertDontSeeHtml('openChangeRecordings');
    $component->call('openChangeRecordings')->assertStatus(403);
});

test('a recording replacement appears in the candidate\'s Registration History', function () {
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate, 'scalesUpload' => $scalesUpload] = makeChangeRecordingsScenario();

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $candidate->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->call('openChangeRecordings')
        ->set("replacementFiles.{$scalesUpload->id}", UploadedFile::fake()->create('new-scales.mp3', 100))
        ->set('caveatsAcknowledged', true)
        ->call('replaceRecordings');

    $descriptions = collect(app(RegistrationHistoryService::class)->forCandidate($candidate->fresh())->entries)->pluck('description');

    expect($descriptions)->toContain('Recording replaced by Event staff: Scales (new-scales.mp3)');
});

test('a ?selectedCandidateId= from another Version loads nothing and shows none of that student', function () {
    $other = makeTabRoomScenario();
    ['manager' => $manager, 'version' => $version] = makeTabRoomScenario();
    $otherName = $other['candidate']->student->user->name;

    Livewire::actingAs($manager)
        ->withQueryParams(['selectedCandidateId' => $other['candidate']->id])
        ->test(AddEditScores::class, ['version' => $version])
        ->assertSet('selectedCandidateId', null)
        ->assertSet('selectedRoomId', null)
        ->assertDontSee($otherName);
});

test('selectCandidate refuses another Version\'s candidate', function () {
    $other = makeTabRoomScenario();
    ['manager' => $manager, 'version' => $version] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $other['candidate']->id)
        ->assertSet('selectedCandidateId', null)
        ->assertDontSee($other['candidate']->student->user->name);
});

test('save refuses when the URL candidate id is swapped to another Version\'s candidate, and writes no score', function () {
    $other = makeTabRoomScenario();
    ['manager' => $manager, 'version' => $version, 'factor' => $factor, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set('selectedCandidateId', $other['candidate']->id)
        ->set("scores.{$factor->id}", 4)
        ->call('save')
        ->assertStatus(404);

    expect(Score::where('candidate_id', $other['candidate']->id)->exists())->toBeFalse()
        ->and(Score::count())->toBe(0);
});

test('selectRoom refuses another Version\'s Room', function () {
    $other = makeTabRoomScenario();
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->call('selectRoom', $other['room']->id)
        ->assertStatus(404);
});

test('selectJudge refuses a judge from another Version\'s Room', function () {
    $other = makeTabRoomScenario();
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->call('selectJudge', $other['roomJudge']->id)
        ->assertStatus(404);
});

test('the selected Room and judge cannot be set from the browser', function (string $property) {
    $other = makeTabRoomScenario();
    ['manager' => $manager, 'version' => $version, 'candidate' => $candidate] = makeTabRoomScenario();

    Livewire::actingAs($manager)
        ->test(AddEditScores::class, ['version' => $version])
        ->call('selectCandidate', $candidate->id)
        ->set($property, $property === 'selectedRoomId' ? $other['room']->id : $other['roomJudge']->id);
})->with(['selectedRoomId', 'selectedJudgeId'])->throws(CannotUpdateLockedPropertyException::class);
