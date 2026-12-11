<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CandidateStatus;
use App\Models\Candidate;
use App\Models\Version;
use App\Models\VersionAnalyticsSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The Scorecard's Summary tab and the first page of the analytics report: the
 * top findings across registration, adjudication and selection, in plain
 * language.
 *
 * Each finding comes from a fixed rule over the same section arrays the
 * Close snapshot stores (VersionAnalyticsSnapshotService), so a summary
 * sentence can never disagree with the panel it points to. A closed Version
 * with a snapshot is summarized from the snapshot, so its summary is frozen
 * at Close like the PDF; any other Version is summarized from live data.
 *
 * Findings are ranked by tone (needs attention, worth knowing, went well),
 * then by weight. Every weight is on one scale, the number of students a
 * finding concerns, so rules can be compared: money is converted at the
 * per-student fee, judge workload at the candidates in the Room, and so on.
 * The top MAX_FINDINGS are kept, with at least one "went well" finding when
 * there is one.
 *
 * Live summaries are cached for LIVE_CACHE_SECONDS: they reuse the whole
 * snapshot build (adjudication listening, judge measures), which takes a few
 * seconds on a large Version.
 */
final class ScorecardSummaryService
{
    public const MAX_FINDINGS = 10;

    public const LIVE_CACHE_SECONDS = 300;

    public const TONE_ATTENTION = 'attention';

    public const TONE_NOTE = 'note';

    public const TONE_GOOD = 'good';

    private const TONE_ORDER = [self::TONE_ATTENTION => 0, self::TONE_NOTE => 1, self::TONE_GOOD => 2];

    public function __construct(
        private readonly VersionAnalyticsSnapshotService $sections,
    ) {}

    /**
     * @return array{source: string, asOf: Carbon, findings: list<array{tone: string, headline: string, detail: string, tab: string, weight: int}>}
     */
    public function forVersion(Version $version, bool $fresh = false): array
    {
        $snapshot = $version->isClosed() ? VersionAnalyticsSnapshot::where('version_id', $version->id)->first() : null;

        if ($snapshot !== null) {
            return [
                'source' => 'snapshot',
                'asOf' => Carbon::parse($snapshot->getRawOriginal('captured_at')),
                'findings' => $this->fromSections($version, $snapshot->registration, $snapshot->adjudication, $snapshot->selection),
            ];
        }

        // Keyed by this file's contents too, so a change to a rule or its
        // wording is never served from a summary cached before the change
        // (the database cache survives deploys).
        $key = "scorecard-summary:{$version->id}:".substr((string) md5_file(__FILE__), 0, 12);
        if ($fresh) {
            Cache::forget($key);
        }

        /** @var array{asOf: string, findings: list<array{tone: string, headline: string, detail: string, tab: string, weight: int}>} $cached */
        $cached = Cache::remember($key, self::LIVE_CACHE_SECONDS, function () use ($version): array {
            $now = Carbon::now();

            return [
                'asOf' => $now->toIso8601String(),
                'findings' => $this->fromSections(
                    $version,
                    $this->sections->registration($version, $now),
                    $this->sections->adjudication($version, $now),
                    $this->sections->selection($version),
                ),
            ];
        });

        return ['source' => 'live', 'asOf' => Carbon::parse($cached['asOf']), 'findings' => $cached['findings']];
    }

    /**
     * @param  array<string, mixed>  $registration
     * @param  array<string, mixed>  $adjudication
     * @param  array<string, mixed>  $selection
     * @return list<array{tone: string, headline: string, detail: string, tab: string, weight: int}>
     */
    public function fromSections(Version $version, array $registration, array $adjudication, array $selection): array
    {
        $findings = array_values(array_filter([
            $this->studentReturn($registration),
            $this->registrantChange($registration),
            $this->schoolsWithoutInvitedTeacher($registration),
            $this->schoolsRetained($registration),
            $this->newTeachers($registration),
            $this->fees($registration),
            $this->strandedPending($registration),
            $this->registrationTiming($registration),
            $this->judgingProgress($adjudication),
            $this->judgesNeedingAttention($adjudication),
            $this->lastMinuteJudging($adjudication),
            $this->roomLoad($adjudication),
            $this->tolerance($adjudication),
            $this->scalesSoloAgreement($adjudication),
            $this->judgeSurvey($adjudication),
            $this->acceptance($version, $selection),
            $this->tiedAtTheLine($selection),
            $this->borderline($selection) ?? $this->closeCalls($selection),
            $this->uncontestedVoiceParts($selection),
        ]));

        usort($findings, fn (array $a, array $b): int => [self::TONE_ORDER[$a['tone']], -$a['weight'], $a['headline']]
            <=> [self::TONE_ORDER[$b['tone']], -$b['weight'], $b['headline']]);

        $top = array_slice($findings, 0, self::MAX_FINDINGS);

        // Keep one "went well" finding when there is one, so a cycle with
        // many problems still shows what worked.
        $hasGood = array_filter($top, fn (array $finding): bool => $finding['tone'] === self::TONE_GOOD) !== [];
        $firstGood = array_values(array_filter($findings, fn (array $finding): bool => $finding['tone'] === self::TONE_GOOD))[0] ?? null;
        if (! $hasGood && $firstGood !== null && count($top) === self::MAX_FINDINGS) {
            $top[self::MAX_FINDINGS - 1] = $firstGood;
        }

        return $top;
    }

    // ── Registration ────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function studentReturn(array $registration): ?array
    {
        $return = $registration['studentReturn'] ?? null;
        if ($return === null) {
            return null;
        }

        $byKey = array_column($return['outcomes'], null, 'key');
        $accepted = $byKey['accepted'] ?? null;
        $notAccepted = $byKey['notAccepted'] ?? null;
        if ($accepted === null || $notAccepted === null || $accepted['students'] < 10 || $notAccepted['students'] < 10) {
            return null;
        }

        if ($notAccepted['registeredPercent'] > $accepted['registeredPercent'] - 15) {
            return null;
        }

        $detail = "Only {$notAccepted['registeredPercent']}% of last year's not-accepted students registered again, against {$accepted['registeredPercent']}% of accepted students."
            .($notAccepted['onRosterOnly'] > 0 ? ' '.number_format($notAccepted['onRosterOnly'])." of them were still on a teacher's roster, so they could have come back." : '');

        if ($return['resultsReleased'] && $notAccepted['decided'] > 0) {
            $detail .= " Of those who did try again, {$notAccepted['acceptedAgain']} of {$notAccepted['decided']} were accepted this time: worth telling students who weren't accepted.";
        }

        return $this->finding(self::TONE_ATTENTION, "Students who weren't accepted mostly didn't come back", $detail, 'registration', $notAccepted['onRosterOnly'] + $notAccepted['notOnRoster']);
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function registrantChange(array $registration): ?array
    {
        // Before the Postmark Deadline the count is still filling, so any
        // comparison with last year's final count would read as a drop.
        $retention = $registration['retention'] ?? null;
        if ($retention === null || ! $retention['final'] || $retention['students']['prior'] === 0) {
            return null;
        }

        $students = $retention['students'];
        $change = $students['current'] - $students['prior'];
        $percent = (int) round(100 * $change / $students['prior']);
        if (abs($percent) < 5) {
            return null;
        }

        $parts = array_filter([
            $students['retainedChange'] !== 0 ? $this->signed($students['retainedChange']).' from schools that came back' : null,
            $students['notBackLost'] !== 0 ? $this->signed($students['notBackLost']).' from schools that didn\'t' : null,
            $students['newGained'] !== 0 ? $this->signed($students['newGained']).' from new schools' : null,
        ]);
        $detail = 'Compared with '.$retention['prior']['name'].': '.implode(', ', $parts).'.';

        if ($change < 0) {
            $fewer = array_slice($retention['fewer'], 0, 2);
            if ($fewer !== [] && $students['retainedChange'] < 0) {
                $detail .= ' The biggest drops: '.implode(' and ', array_map(fn (array $school): string => $school['name'].' ('.$this->signed($school['change']).')', $fewer)).'.';
            }

            return $this->finding(
                $percent <= -10 ? self::TONE_ATTENTION : self::TONE_NOTE,
                'Registrations fell from '.number_format($students['prior']).' to '.number_format($students['current']),
                $detail,
                'registration',
                abs($change),
            );
        }

        return $this->finding(self::TONE_GOOD, 'Registrations grew from '.number_format($students['prior']).' to '.number_format($students['current']), $detail, 'registration', $change);
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function schoolsWithoutInvitedTeacher(array $registration): ?array
    {
        $uninvited = array_values(array_filter($registration['retention']['notBack'] ?? [], fn (array $school): bool => $school['invited'] === []));
        if ($uninvited === []) {
            return null;
        }

        $count = count($uninvited);
        $names = implode(', ', array_map(fn (array $school): string => $school['name'].' ('.$this->students($school['priorStudents']).' last year)', array_slice($uninvited, 0, 3)));

        return $this->finding(
            self::TONE_ATTENTION,
            $count === 1 ? 'A school from last year has no invited teacher' : "{$count} schools from last year have no invited teacher",
            "{$names}. A school can't come back until someone there is invited.",
            'registration',
            (int) array_sum(array_column($uninvited, 'priorStudents')),
        );
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function schoolsRetained(array $registration): ?array
    {
        $retention = $registration['retention'] ?? null;
        if ($retention === null || ! $retention['final'] || $retention['schools']['prior'] < 5 || $retention['schools']['retainedPercent'] < 90) {
            return null;
        }

        $schools = $retention['schools'];
        $headline = $schools['notBack'] === 0
            ? 'Every school from last year came back'
            : "{$schools['retained']} of {$schools['prior']} schools from last year came back";

        return $this->finding(
            self::TONE_GOOD,
            $headline,
            $schools['new'] > 0 ? "And {$schools['new']} new ".($schools['new'] === 1 ? 'school' : 'schools').' joined.' : 'No new schools joined.',
            'registration',
            $schools['retained'],
        );
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function newTeachers(array $registration): ?array
    {
        $teachers = $registration['retention']['teachers'] ?? null;
        if ($teachers === null || $teachers['newToEvent'] === 0 || $teachers['newToEventStudents'] === 0) {
            return null;
        }

        $detail = "They registered {$this->students($teachers['newToEventStudents'])}.";
        if ($teachers['newToTdr'] > 0) {
            $detail .= " {$teachers['newToTdr']} of them ".($teachers['newToTdr'] === 1 ? 'is' : 'are').' new to TheDirectorsRoom.com.';
        }

        return $this->finding(
            self::TONE_GOOD,
            $teachers['newToEvent'] === 1 ? 'A teacher new to the event took part' : "{$teachers['newToEvent']} teachers new to the event took part",
            $detail,
            'registration',
            $teachers['newToEventStudents'],
        );
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function fees(array $registration): ?array
    {
        $fees = $registration['fees'] ?? null;
        if ($fees === null || $fees['dueCents'] <= 0) {
            return null;
        }

        $outstanding = $fees['outstandingCents'];
        // Ignore rounding-sized balances: under 1% of what's due.
        if (abs($outstanding) < max(100, (int) round($fees['dueCents'] / 100))) {
            return null;
        }

        // Weight as students: the balance divided by the average fee per registrant.
        $perStudent = max(1, intdiv($fees['dueCents'], max(1, (int) ($registration['counts']['registeredStudents'] ?? 1))));
        $weight = abs($outstanding) / $perStudent;

        if ($outstanding < 0) {
            return $this->finding(
                self::TONE_ATTENTION,
                'Fees paid are '.$this->money(-$outstanding).' more than fees due',
                $this->money($fees['paidCents']).' was paid against '.$this->money($fees['dueCents']).' due. Some families may have paid twice or paid for a student who wasn\'t registered, and may be owed a refund.',
                'registration',
                $weight,
            );
        }

        return $this->finding(
            self::TONE_ATTENTION,
            $this->money($outstanding).' in registration fees is still unpaid',
            $this->money($fees['paidCents']).' of '.$this->money($fees['dueCents']).' due has been paid.',
            'registration',
            $weight,
        );
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function strandedPending(array $registration): ?array
    {
        $stranded = $registration['strandedPending'] ?? null;
        $final = $registration['retention']['final'] ?? false;
        if ($stranded === null || $stranded['count'] === 0 || ! $final) {
            return null;
        }

        $top = $stranded['teachers'][0];
        $detail = 'They were never registered, so they were never judged.';
        if ($top['count'] > 1) {
            $detail .= " {$top['name']} had {$top['count']} of them.";
        }

        $registrants = max(1, (int) ($registration['counts']['registeredStudents'] ?? 0));

        return $this->finding(
            $stranded['count'] >= 5 || $stranded['count'] >= $registrants * 0.03 ? self::TONE_ATTENTION : self::TONE_NOTE,
            $this->students($stranded['count']).' stayed "pending" past the deadline',
            $detail,
            'registration',
            $stranded['count'],
        );
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function registrationTiming(array $registration): ?array
    {
        $timing = $registration['timing'] ?? null;
        if ($timing === null || ($timing['total'] ?? 0) < 20 || ($timing['studentDeadline'] ?? null) === null) {
            return null;
        }

        $phases = array_column($timing['phases'], null, 'field');
        $after = ($phases['middle']['count'] ?? 0) + ($phases['late']['count'] ?? 0);
        $percent = (int) round(100 * $after / $timing['total']);
        if ($percent < 50) {
            return null;
        }

        $peak = null;
        foreach ($timing['rows'] as $row) {
            $count = $row['early'] + $row['middle'] + $row['late'];
            if ($peak === null || $count > $peak['count']) {
                $peak = ['count' => $count, 'date' => $row['date']];
            }
        }

        $detail = 'The busiest day was '.Carbon::parse($peak['date'])->format('l, M j')." ({$this->students($peak['count'])}).";
        $detail .= ' Teachers do most of the registering, so reminders to teachers before '.$timing['cutoffName'].' matter more than reminders to students.';

        // A pattern rather than a problem, so it counts for half.
        return $this->finding(self::TONE_NOTE, "{$percent}% of students were registered after the student deadline", $detail, 'registration', $after / 2);
    }

    // ── Adjudication ────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function judgingProgress(array $adjudication): ?array
    {
        $window = $adjudication['window'] ?? null;
        $totals = $adjudication['totals'] ?? null;
        if ($window === null || $totals === null || $totals['expected'] === 0 || ! in_array($window['status'], ['open', 'closed'], true)) {
            return null;
        }

        $schedule = $adjudication['schedule']['status'] ?? null;

        if ($totals['percent'] >= 100) {
            return $this->finding(
                self::TONE_GOOD,
                'Judging finished: every judge scored every candidate',
                number_format($totals['candidates']).' candidates were fully scored by '.$totals['judges'].' judges.',
                'adjudication',
                $totals['candidates'],
            );
        }

        if ($window['status'] === 'closed') {
            return $this->finding(
                self::TONE_ATTENTION,
                "Judging closed {$totals['percent']}% complete",
                number_format($totals['candidatesComplete']).' of '.number_format($totals['candidates']).' candidates were fully scored before the window closed.',
                'adjudication',
                $totals['candidates'] - $totals['candidatesComplete'],
            );
        }

        if (in_array($schedule, ['behind', 'at_risk'], true)) {
            $needed = $adjudication['schedule']['neededPerDay'];
            $recent = $adjudication['schedule']['recentPerDay'];

            return $this->finding(
                self::TONE_ATTENTION,
                $schedule === 'behind' ? 'Judging is behind schedule' : 'Judging may not finish on time',
                "Judges need about {$needed} scorings a day to finish, and have been doing about {$recent}. {$totals['percent']}% is done with {$window['daysLeft']} ".($window['daysLeft'] === 1 ? 'day' : 'days').' left.',
                'adjudication',
                $adjudication['schedule']['remaining'],
            );
        }

        if ($schedule === 'on_track') {
            return $this->finding(self::TONE_GOOD, 'Judging is on track to finish on time', "{$totals['percent']}% is done.", 'adjudication', $totals['completed']);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function judgesNeedingAttention(array $adjudication): ?array
    {
        if (($adjudication['window']['status'] ?? null) !== 'open') {
            return null;
        }

        $judges = [];
        $remaining = 0;
        foreach ($adjudication['rooms'] ?? [] as $room) {
            foreach ($room['judges'] as $judge) {
                if ($judge['needsAttention'] ?? false) {
                    $judges[] = $judge['name'].' ('.$room['room']['name'].')';
                    $remaining += (int) $judge['remaining'];
                }
            }
        }

        if ($judges === []) {
            return null;
        }

        return $this->finding(
            self::TONE_ATTENTION,
            count($judges) === 1 ? 'A judge may need a reminder' : count($judges).' judges may need a reminder',
            implode('; ', array_slice($judges, 0, 4)).(count($judges) > 4 ? ' and others' : '').'. They have not started, have only sampled their Room, or have gone quiet.',
            'adjudication',
            $remaining,
        );
    }

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function lastMinuteJudging(array $adjudication): ?array
    {
        $daily = $adjudication['daily'] ?? [];
        $window = $adjudication['window'] ?? null;
        if (($window['status'] ?? null) !== 'closed' || $window['end'] === null || count($daily) < 4) {
            return null;
        }

        // The window's last two calendar days, in the time zone the daily
        // chart is drawn in.
        $from = Carbon::parse($window['end'])->forDisplay()->subDay()->toDateString();
        $total = array_sum(array_column($daily, 'saves'));
        $last = array_sum(array_column(array_filter($daily, fn (array $day): bool => $day['date'] >= $from), 'saves'));
        if ($total < 50 || $last < $total * 0.3) {
            return null;
        }

        $percent = (int) round(100 * $last / $total);

        return $this->finding(
            self::TONE_NOTE,
            "{$percent}% of the judging happened in the last two days",
            'Judges who start late rush: in earlier Versions they listened to less of each recording near the end. A reminder partway through the window can spread the work out.',
            'adjudication',
            $last / $total * ($adjudication['totals']['candidates'] ?? 0),
        );
    }

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function roomLoad(array $adjudication): ?array
    {
        $candidates = array_column(array_map(fn (array $room): array => ['name' => $room['room']['name'], 'candidates' => $room['candidates']], $adjudication['rooms'] ?? []), 'candidates', 'name');
        $rooms = [];
        foreach ($adjudication['judgeMeasures'] ?? [] as $room) {
            $seconds = array_filter(array_map(fn (array $judge): ?int => ($judge['time']['sittings'] ?? 0) > 0 ? (int) $judge['time']['seconds'] : null, $room['judges']));
            if ($seconds !== []) {
                $rooms[$room['room']['name']] = array_sum($seconds) / count($seconds);
            }
        }

        if (count($rooms) < 2) {
            return null;
        }

        arsort($rooms);
        $heaviest = array_key_first($rooms);
        $lightest = array_key_last($rooms);
        if ($rooms[$heaviest] < 2 * 3600 || $rooms[$heaviest] < 1.5 * $rooms[$lightest]) {
            return null;
        }

        return $this->finding(
            self::TONE_NOTE,
            "Judges in {$heaviest} had the most work",
            'They spent about '.$this->hours($rooms[$heaviest]).' each judging, against '.$this->hours($rooms[$lightest])." in {$lightest}. Smaller Rooms or an extra judge there would even out the load.",
            'adjudication',
            $candidates[$heaviest] ?? 0,
        );
    }

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function tolerance(array $adjudication): ?array
    {
        $tolerances = array_values(array_filter(array_column($adjudication['judgeMeasures'] ?? [], 'tolerance')));
        if ($tolerances === [] || ($adjudication['totals']['percent'] ?? 0) < 100) {
            return null;
        }

        $outside = (int) array_sum(array_column($tolerances, 'outside'));
        if ($outside > 0) {
            return $this->finding(
                self::TONE_ATTENTION,
                $this->candidates($outside).' had judges disagree by more than the tolerance',
                'Their judges\' totals were further apart than the Room\'s tolerance allows. Check how each was resolved before results are final.',
                'adjudication',
                $outside,
            );
        }

        $loose = count(array_filter($tolerances, fn (array $tolerance): bool => $tolerance['loose']));
        if ($loose * 2 >= count($tolerances)) {
            return $this->finding(
                self::TONE_NOTE,
                "The tolerance is too loose to catch disagreements in {$loose} of ".count($tolerances).' Rooms',
                'No candidate was outside it, but the tolerance there is a quarter or more of the possible score range, so it would only fire on extreme disagreement. A tighter setting would flag real splits.',
                'adjudication',
                $loose,
            );
        }

        return $this->finding(
            self::TONE_GOOD,
            'The judges agreed with each other',
            'No candidate\'s scores were far enough apart to trip a Room\'s tolerance.',
            'adjudication',
            count($tolerances),
        );
    }

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function scalesSoloAgreement(array $adjudication): ?array
    {
        $agreement = $adjudication['agreement'] ?? null;
        if ($agreement === null || ($agreement['r'] ?? null) === null || $agreement['candidates'] < 20) {
            return null;
        }

        $gaps = count($agreement['gaps']);
        // The same thresholds and words as the Adjudication tab's
        // "Scales vs Solo agreement" panel, so the two never disagree.
        $strength = match (true) {
            $agreement['r'] >= 0.7 => 'closely',
            $agreement['r'] >= 0.4 => 'moderately',
            default => 'loosely',
        };

        $detail = "Each student is scored in separate Rooms, such as Scales and Solo. For the {$agreement['candidates']} students heard in both, their ranking in one Room tracked their ranking in the other {$strength} (correlation ".number_format($agreement['r'], 2).').';
        if ($gaps > 0) {
            $detail .= " {$this->students($gaps)} ranked 50 or more percentile points apart, for example near the top in Scales but near the bottom in Solo, so their result leaned on one Room.";
        }
        $detail .= ' Both Rooms count toward who gets in.';

        return $this->finding(
            self::TONE_NOTE,
            $agreement['r'] >= 0.7 ? 'Scales and Solo ranked students much the same' : 'Scales and Solo scores measure different skills',
            $detail,
            'adjudication',
            // Students whose ranking the Rooms disagree on, roughly.
            $agreement['candidates'] * (1 - max(0, $agreement['r'])),
        );
    }

    /**
     * @param  array<string, mixed>  $adjudication
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function judgeSurvey(array $adjudication): ?array
    {
        $survey = $adjudication['survey'] ?? null;
        if ($survey === null || ! ($survey['visible'] ?? false)) {
            return null;
        }

        $final = collect($survey['checkpoints'])->firstWhere('checkpoint', 'final');
        $focus = $final['focus'] ?? [];
        $answers = (int) ($final['focusAnswers'] ?? 0);
        $worn = (int) (($focus['tiring'] ?? 0) + ($focus['running_on_empty'] ?? 0));

        if ($answers >= 3 && $worn * 3 >= $answers) {
            return $this->finding(
                self::TONE_NOTE,
                "By the last check-in, {$worn} of {$answers} judges said they were tiring",
                'They answered "tiring" or "running on empty" near the end of their Room. Smaller Rooms or a longer window may help.',
                'adjudication',
                // The share of judges worn out, applied to the candidates they judged.
                $worn / $answers * ($adjudication['totals']['candidates'] ?? 0) / 2,
            );
        }

        $overall = $survey['overall'] ?? null;
        if ($overall === null || ($overall['average'] ?? null) === null || $overall['respondents'] < 3 || $overall['average'] < 4) {
            return null;
        }

        $again = $survey['judgeAgain']['counts']['yes'] ?? 0;
        $againOf = $survey['judgeAgain']['respondents'] ?? 0;

        return $this->finding(
            self::TONE_GOOD,
            'Judges rated the experience '.number_format($overall['average'], 1).' out of 5',
            $againOf > 0 ? "{$again} of {$againOf} said they would judge again." : "{$overall['respondents']} judges answered.",
            'adjudication',
            $overall['respondents'],
        );
    }

    // ── Selection ───────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $selection
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function acceptance(Version $version, array $selection): ?array
    {
        $outcomes = $selection['analysis']['outcomes'] ?? null;
        if ($outcomes === null || $outcomes['decided'] === 0) {
            return null;
        }

        $accepted = $outcomes['accepted'] + $outcomes['declined'];
        $detail = number_format($accepted).' of '.number_format($outcomes['decided']).' students were accepted.';

        $prior = $this->priorAcceptance($version);
        $weight = $outcomes['decided'] / 10;
        if ($prior !== null && abs($outcomes['acceptRate'] - $prior['rate']) >= 5) {
            // The students whose result the change in rate accounts for.
            $weight = abs($outcomes['acceptRate'] - $prior['rate']) * $outcomes['decided'] / 100;
            $detail .= " Last year it was {$prior['rate']}% ({$prior['accepted']} of {$prior['decided']}).";
            if (abs($accepted - $prior['accepted']) <= max(5, (int) round($prior['accepted'] * 0.05))) {
                $detail .= ' About the same number of seats were filled, so the rate moved with the number of students who auditioned.';
            }
        }

        return $this->finding(self::TONE_NOTE, "{$outcomes['acceptRate']}% of students were accepted", $detail, 'selection', $weight);
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function tiedAtTheLine(array $selection): ?array
    {
        $tied = 0;
        $parts = [];
        foreach ($selection['analysis']['lines'] ?? [] as $line) {
            if (($line['tiedMissed'] ?? 0) > 0) {
                $tied += $line['tiedMissed'];
                $parts[] = $line['voicePart']['name'];
            }
        }

        if ($tied === 0) {
            return null;
        }

        return $this->finding(
            self::TONE_ATTENTION,
            $this->students($tied).' scored at or past a cut-off but weren\'t accepted',
            'In '.implode(', ', array_unique($parts)).'. That shouldn\'t happen; check those lines on Ensemble Cut-offs.',
            'selection',
            $tied,
        );
    }

    /**
     * Students whose result depended on which judges heard them (the
     * Selection tab's borderline band). Snapshots before schema 6 have no
     * band; for those, closeCalls() stands in.
     *
     * @param  array<string, mixed>  $selection
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function borderline(array $selection): ?array
    {
        $lines = $selection['analysis']['lines'] ?? [];
        if ($lines === [] || ! array_key_exists('borderline', $lines[0])) {
            return null;
        }

        $rows = array_merge(...array_map(fn (array $line): array => $line['borderline'], $lines));
        $decided = (int) ($selection['analysis']['outcomes']['decided'] ?? 0);
        if ($rows === [] || $decided === 0) {
            return null;
        }

        $accepted = count(array_filter($rows, fn (array $row): bool => $row['accepted']));
        $flipped = count(array_filter($rows, fn (array $row): bool => $row['holds'] < 50));

        $detail = 'With a different panel drawn from the same Rooms\' judges, their result could have gone the other way: '
            .$accepted.' accepted and '.(count($rows) - $accepted).' not accepted, '.(int) round(100 * count($rows) / $decided).'% of those decided.';
        if ($flipped > 0) {
            $detail .= ' For '.$this->students($flipped).', most panels would have given the opposite result.';
        }
        $detail .= ' They are the students worth a second listen, and the ones to be careful about when families ask.';

        return $this->finding(
            self::TONE_NOTE,
            $this->students(count($rows)).'\' results depended on which judges heard them',
            $detail,
            'selection',
            count($rows),
        );
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function closeCalls(array $selection): ?array
    {
        $lines = $selection['analysis']['lines'] ?? [];
        $near = (int) array_sum(array_map(fn (array $line): int => $line['nearAccepted'] + $line['nearMissed'], $lines));
        $decided = (int) ($selection['analysis']['outcomes']['decided'] ?? 0);
        if ($near === 0 || $decided === 0) {
            return null;
        }

        return $this->finding(
            self::TONE_NOTE,
            $this->students($near).' were within a few points of a cut-off',
            'That is '.(int) round(100 * $near / $decided).'% of those decided. For them, a point or two from one judge would have changed the result, which is worth remembering when families ask about scores.',
            'selection',
            $near,
        );
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return ?array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function uncontestedVoiceParts(array $selection): ?array
    {
        $byVoicePart = [];
        foreach ($selection['analysis']['lines'] ?? [] as $line) {
            $id = $line['voicePart']['id'];
            $byVoicePart[$id] ??= ['name' => $line['voicePart']['name'], 'pool' => 0, 'accepted' => 0];
            $byVoicePart[$id]['accepted'] += $line['accepted'];
            // A voice part's pool is the first line's pool; later lines draw
            // from what's left of it.
            $byVoicePart[$id]['pool'] = max($byVoicePart[$id]['pool'], $line['pool']);
        }

        $open = array_values(array_filter($byVoicePart, fn (array $part): bool => $part['pool'] >= 5 && $part['accepted'] >= $part['pool'] * 0.95));
        if ($open === []) {
            return null;
        }

        $students = (int) array_sum(array_column($open, 'pool'));

        return $this->finding(
            self::TONE_NOTE,
            count($open) === 1 ? 'One voice part accepted (nearly) everyone' : count($open).' voice parts accepted (nearly) everyone',
            implode(', ', array_column($open, 'name')).": {$this->students($students)} between them. There, judging didn't decide who got in, so recruiting more singers for those parts would matter more than the audition.",
            'selection',
            $students,
        );
    }

    /**
     * The same event's previous Version: its registrants and how many were
     * accepted (Declined counts as accepted).
     *
     * @return ?array{rate: int, accepted: int, decided: int}
     */
    private function priorAcceptance(Version $version): ?array
    {
        $prior = Version::where('event_id', $version->event_id)
            ->where('senior_class_of', '<', $version->senior_class_of)
            ->orderByDesc('senior_class_of')
            ->first();
        if ($prior === null) {
            return null;
        }

        $decidedStates = [CandidateStatus::Accepted, CandidateStatus::Declined, CandidateStatus::NotAccepted, CandidateStatus::NoShow, CandidateStatus::Incomplete];
        $counts = Candidate::where('version_id', $prior->id)
            ->whereIn('status', array_map(fn (CandidateStatus $status): string => $status->value, $decidedStates))
            ->toBase()
            ->selectRaw('COUNT(*) as decided')
            ->selectRaw('SUM(status IN (?, ?)) as accepted', [CandidateStatus::Accepted->value, CandidateStatus::Declined->value])
            ->first();

        $decided = (int) ($counts->decided ?? 0);
        if ($decided === 0) {
            return null;
        }

        $accepted = (int) $counts->accepted;

        return ['rate' => (int) round(100 * $accepted / $decided), 'accepted' => $accepted, 'decided' => $decided];
    }

    // ── Helpers ─────────────────────────────────────────────────────

    /**
     * @return array{tone: string, headline: string, detail: string, tab: string, weight: int}
     */
    private function finding(string $tone, string $headline, string $detail, string $tab, int|float $weight): array
    {
        return ['tone' => $tone, 'headline' => $headline, 'detail' => $detail, 'tab' => $tab, 'weight' => (int) round($weight)];
    }

    private function students(int $count): string
    {
        return number_format($count).' '.($count === 1 ? 'student' : 'students');
    }

    private function candidates(int $count): string
    {
        return number_format($count).' '.($count === 1 ? 'candidate' : 'candidates');
    }

    private function signed(int $value): string
    {
        return $value > 0 ? '+'.number_format($value) : "\u{2212}".number_format(abs($value));
    }

    private function money(int $cents): string
    {
        return '$'.number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
    }

    private function hours(float $seconds): string
    {
        $hours = $seconds / 3600;

        return $hours >= 1 ? number_format($hours, 1).' hours' : (int) round($seconds / 60).' minutes';
    }
}
