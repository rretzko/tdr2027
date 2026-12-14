# Adjudication Wizard: Project Specification

**Revised:** 2026-12-12, after two Versions were fully adjudicated in TDR2027 (v88 CJMEA Region II Chorus, v93 Morris Area Honor Choirs).
**Replaces:** the original NJ All-State-only draft (claude.ai artifact). That draft's vision is kept, but its fixed assumptions are replaced with what the platform actually models and what the data showed.

**Platform:** TheDirectorsRoom.com (TDR2027, Laravel 13 on AWS via Vapor). Audition analysis and choral education.

---

## 0. Scope and naming

`docs/plans/event-version-orientation.md` uses "Adjudication Wizard, Release 2" to mean score cut-offs and ensemble assignment. This document covers more than that, so it is split into two tracks:

| Track | What it covers | Status |
|---|---|---|
| **A. Adjudication operations** | Rubric and Room setup, judge scoring, Tab Room, cut-offs, Close Audition | Mostly built (§3) |
| **B. Analytics and prediction** | Judge, selection, teacher and student analytics; score prediction | Judge and selection analytics built (§4–§5); teacher/student partly built (§6); prediction is future work (§7) |

Status markers used below: **Built** (in production), **Partial**, **Proposed** (not approved to build), **Future** (needs data or decisions first).

---

## 1. The scoring model is configurable

The original draft fixed the rubric at 3 judges × 3 characteristics × 3 categories = 27 scores, with fixed tolerances. The platform doesn't assume any of that. Every number below is configuration.

| Concept | Table | Notes |
|---|---|---|
| Score category | `score_categories` | e.g. Scales, Solo, Swan, Quintet. Event defaults, copied per Version. |
| Score factor | `score_factors` | Per category. `best`, `worst`, `interval_by`, `multiplier` (weighting), optional factor `tolerance`. |
| Room | `version_rooms` | A Room hears one or more categories (`room_score_categories`) for one or more voice parts (`room_voice_parts`). Room `tolerance` is the enforced one (null = not applied). |
| Judge | `room_judges` | Any number per Room. |
| Score | `scores` | One row per candidate × judge × factor. Saved with `Score::updateOrCreate()`, so an edit overwrites the earlier value. |
| Cut-off strategy | `versions.cutoff_strategy` (`CutoffStrategy` enum) | `per_voice_part_per_ensemble`, `sequential_ensemble_fill`, `alternating_ensemble_assignment`, `grade_segmented_ensembles`. Results land in `version_ensemble_cutoffs` (from 2026-11). |

The scale is usually 1–9, inverse (1 = best, `versions.score_order = asc`), but it is configurable per factor.

### 1.1 Configurations seen so far

| | v88 CJMEA Region II Chorus | v93 Morris Area Honor Choirs | NJ All-State (original draft, not yet run) |
|---|---|---|---|
| Judges per Room | 2 | 3 | 3 |
| Rooms | Scales and Solo/Swan Rooms for each SATB part; Tenors and Bass Rooms hear everything | Mixed voice-part Rooms across middle and high school (e.g. "MS Alto and Low Baritone Scales") | One panel per voice part |
| Categories | Scales (Quality, Diatonic Intonation, Chromatic Intonation); Solo; Swan (Quality, Intonation, Musicianship) | Low Scales, High Scales (Quality, Intonation each); Solo (Quality, Intonation, Musicianship) | Scale, Solo, Quintet (Intonation, Quality, Musicianship) |
| Weighting | Equal | Scales 60 / Solo 40 | Equal |
| Room tolerance | Scales 5, Solo/Swan 8, Tenors/Bass 10 | 10 everywhere | Scale 5, Solo 5, Quintet 8 |
| Cut-off strategy | alternating ensemble assignment | grade-segmented ensembles | per voice part |
| Candidates scored | 344 (6,192 score rows; Soprano/Alto parts 48–79 each, Tenor/Bass parts 13–37 each) | 342 (7,186 score rows) | ~1,540 (estimate) |

The draft's prediction held up: Tenor and Bass pools are an order of magnitude smaller than Soprano and Alto pools. Rooms often combine them as a result (v88 "Tenors", "Bass").

**Requirement:** every analysis in this document must read categories, factors, weights, Rooms, judge counts and tolerances from configuration. Nothing may hard-code 27 scores, 3 judges or any particular category.

---

## 2. Data actually available

| Data | Where | Coverage | Gap |
|---|---|---|---|
| Judge scores | `scores` | **v88 and v93 only** | Legacy-imported Versions (v78–v86) came in **without scores**. No year-over-year score comparison is possible yet. |
| Recordings | S3, `recordings` (`duration_seconds` filled the first time a judge plays one) | All TDR2027 Versions | No audio features extracted. |
| Judge behavior | `adjudication_events` (candidate_opened with roster position; recording played/paused/ended with position; `score_category_id` from 2026-12-11) | Full for v88; v93 only after 2026-11-17 | `activity_log` and `page_visits` are useless for judges. |
| Judge check-ins | `judge_survey_responses` | v93 partial (turned on mid-window), v88 full | Judging is mandatory in current events, so "would you judge again?" means little. |
| Cut-offs | `version_ensemble_cutoffs` | From 2026-11 | No historical cut-offs by voice part for imported Versions. |
| Frozen per-Version metrics | `version_analytics_snapshots` (registration / adjudication / selection JSON, `SCHEMA_VERSION` 6) | v88, v93 (both schema 6 as of 2026-12-12) | Each new schema needs `analytics:snapshot {id}` re-run on closed Versions. |
| Teacher–student–school links | `student_teacher`, `school_student`, `candidates` | Full | Imported candidates all have `created_at = 2026-09-03`. Order history by `senior_class_of`, not `created_at`. |
| Score revision history | — | **None** | `updateOrCreate()` overwrites. 11% of v88 score rows (705 of 6,192) were edited after their first save. See §4.3. |

**Decision needed:** should legacy scores be imported (if the old site still has them)? Without them, §7 depends on accumulating TDR2027 seasons.

---

## 3. Track A: Adjudication operations

### 3.1 Built

| Capability | Where | Why it exists |
|---|---|---|
| Rubric, Rooms, judge assignment | `VersionScoringRubric`, `VersionRooms` | Configuration (§1) |
| Judge scoring page | `Livewire/Events/Adjudicate.php` | Judges see tolerance status while scoring |
| **Adjudicate by category** | Adjudicate page, `adjudication_events.score_category_id` | A v88 judge asked to do all Scales, then all Solos, then all Swans. Solo/Swan Rooms were the heavy load (§4.2). |
| Judge check-ins | `judge_survey_responses`, `versions.judge_survey` | Popup at ⅓, ⅔ and one-to-go. Aggregate and anonymous (`JudgeSurveySummaryService::MIN_RESPONDENTS` = 3). Only the Founder sees comment authors. |
| Tab Room: Adjudication Tracking, Add/Edit Scores | `TabRoom/AdjudicationTracking.php`, `TabRoom/AddEditScores.php` | Progress and out-of-tolerance flags per Room and candidate |
| **Tab Room: replace a recording** | `RecordingReplacementService`, `recording_replacements` | Staff fix a wrong recording mid-audition. Clears scores only in that category. Old S3 file kept and logged. |
| **Recording / voice-part match** | `VoicePartChangeService`, stamps on recordings | Recordings of the wrong voice part were a long-standing adjudication problem. Change `candidates.voice_part_id` only through the service. |
| **Registration cut-off lock** | Registration | After Final Teacher Changes, nothing moves into Registered, and teacher voice part and recordings become read-only. Judges score a stable roster. |
| Ensemble cut-offs and Finalize | `EnsembleCutoffService` | Out-of-tolerance candidates are excluded as untrustworthy |
| **Close Audition finalize guard** | `TabRoom/CloseAudition.php` | v93 closed without Finalize, which left 87 candidates Registered with "err" results. Close now refuses while any Registered candidates remain (when a cut-off strategy is set). |
| Close-time snapshot + Ensemble Participants CSVs | `CaptureVersionAnalyticsSnapshotJob`, `VersionAnalyticsSnapshotService` | Reports read frozen history, not live data |

### 3.2 Proposed (from `docs/plans/recording-voice-part-match-todo.md` and `version-analytics-report.md`)

- Judge "wrong part" button on the Adjudicate page (item 9).
- Teacher pitch-page default, filename part flag, audit risk filters, voice-part history, pitch-file readiness by part (items 7, 8, 10–12).
- Automated judge reminders as an Event Manager option. User decision 2026-11-22: leave reminders to Event Managers for now. Don't build unless asked.
- **Score revision history** (§4.3).

---

## 4. Track B1: Judge analytics

The draft listed these as hypotheses. Most have now been built and tested on real data.

### 4.1 Built

All shown on the Scorecard (Summary / Registration / Adjudication / Selection tabs) and in the analytics report PDF, which is built from the snapshot.

| Measure | Service | Definition |
|---|---|---|
| Progress, pace, sittings | `AdjudicationProgressService` | A judge's whole rubric for a candidate saves in one request. Gaps over `SITTING_BREAK_SECONDS` (20 min) split sittings. Median in-sitting gap = pace. |
| Schedule projection | same | Needed per day vs recent 72h rate → on_track / at_risk / behind |
| Room stalled / uneven flags, just-started nudge | same | |
| Heard / short listens | `ListeningEstimate` | Share of each recording played before the first save. Short listen = under 75%. |
| Time on task | `JudgeMeasuresService` | Sum of gaps between saves, edits and events, with gaps over 20 min dropped |
| Judge agreement, Scales vs Solo agreement | `JudgeMeasuresService`, Adjudication tab | Correlation within and across Rooms, with "N of M judges" on gap rows |
| Check-in summary | `JudgeSurveySummaryService` | Aggregate only |
| Plain-language findings | `ScorecardSummaryService` | About 19 rules, top 10 shown, ranked by students affected |

Judges are **named** in the PDF (Event Managers already see them). Survey answers are never shown by judge or by Room.

### 4.2 What the data showed

| Draft hypothesis | Finding | Source |
|---|---|---|
| Fatigue / drift over a sitting | **Not supported.** 12 judges drifted harsher late in a sitting and 10 more lenient. Pooled roster rank vs score: r 0.05. Raw drift is confounded by roster order (weaker candidates can sit later in a voice part), so **drift must be measured against co-judges**. | v93 |
| Optimal batch size | Judges either finish a whole Room in one 1.5–2h sitting, or score 1–8 candidates and stop. 94% of consecutive saves are the next candidate on the roster; 2% go backward. | v93 |
| Variance as the deadline approaches | Last 36h: 9 judges made 21% of all saves. Heard fell from 92% to 81%, short listens rose from 10% to 25%, pace went from 59s to 47s. **Agreement didn't get worse** (\|dev\| 1.61 vs 1.73). | v93 |
| Time of day | 65% of saves happen 8am–3pm ET on school days, with a second peak at 7–9pm. 3–6pm is nearly empty. Evening listens are fuller (97% vs 90%) and slower. | v93 |
| (new) Short listens | Short Solo listens agree with co-judges just as well as full listens: v93 1.09 vs 1.08 points; v88 2.88 vs 3.16 on the Room subtotal. **Decision 2026-12-14: keep flagging short Solo listens unchanged.** Re-check with v97 and v101 (the remaining Versions of the 2026–27 school year) once they have closed. | v88 + v93 |
| (new) Workload | v88 Solo/Swan Rooms took about 200s per candidate, a median of 3h and up to 7.8h per judge, with focus falling at the checkpoints. That led to adjudicate-by-category. | v88 |
| Range compression | **Confirmed.** A score of 1 was given 7 times out of 3,912 in v93 (mid-window count). Many ties: 23 of 31 complete Alto I candidates shared a total. | v93 |
| Calibration by judge | Judge leniency against co-judges stays within ±1.3. One Room's pair drifted apart over the window (−3.9 on one day). | v93 |
| Voice-part leniency (Tenor/Bass) | **Untested.** v88's combined Tenors/Bass Rooms make it testable. | — |
| Window timing | The one survey comment: the window clashes with end-of-marking-period grading. Too few responses to generalize. | v93 |

### 4.3 Tolerance and censored agreement

- v93 (tolerance 10): the check never fired. Judges in a Room differed by 1.6–2.9 points on average, and 8 at most.
- v88 (tolerances 5 / 8 / 10): no candidate is out of tolerance either, but the **largest spread equals the tolerance exactly** in 6 of 10 Rooms (Scales 5 → max 5; Solo/Swan 8 → max 8; Tenors 10 → max 10).

Judges see tolerance status on the Adjudicate page, and 11% of v88 score rows were edited after their first save. The likely explanation is that judges adjust until they're inside tolerance. If so:

1. **Measured judge agreement is capped** and overstates independent agreement.
2. **Any training labels (§7) are reconciled scores**, not independent first opinions.
3. The question of whether tolerance is set right can't be answered from final scores alone.

**Proposed:** keep a score revision history (each saved value with timestamp and source: judge, Tab Room or override). This is a new table plus a write in `AdjudicationService` next to `Score::updateOrCreate()`. Then add "first-save agreement" next to "final agreement". Confirm the reconciliation theory from the first season of history before changing any tolerance defaults.

### 4.4 Removed from the draft

- **Silent score normalization before cut-offs.** Removed. Adjusted totals may be *shown* next to real totals as analysis, but cut-offs always use the judges' scores. Normalization would undercut the audit trail, and Event Managers already see judges by name.
- **"You drift 0.5 points harsher after 2 hours"-style judge feedback.** Deferred. Drift wasn't found, and messages to individual judges conflict with the anonymous check-in design. Revisit only with a season of co-judge-relative drift data.

---

## 5. Track B2: Selection analytics

### 5.1 Built

| Measure | Service | Notes |
|---|---|---|
| Selection tab: cut-offs, acceptance by part/ensemble, pie charts | `SelectionAnalysisService` | Snapshot `selection` section |
| **Borderline band** | `PanelSpreadService` | Replaces the draft's "±3 points of projected cut-off" rule (below) |

**Borderline method.** Each Room's judge panel is redrawn from that Room's own judges, with replacement, and every line is re-ranked with the same number of places (ties at the last place included). "Holds" is the share of panels that give a candidate the same result. Borderline = holds < `SelectionAnalysisService::BORDERLINE_HOLDS` (80). Panels are enumerated exactly up to `MAX_PANELS` (4096), then a fixed-seed sample is used.

**Why not ±N points:** the first attempt held the line fixed and moved one candidate's total. It flagged lines nobody was competing for (100% accepted) and every student sitting exactly at the line.

**Results:** v88 29 borderline (11 accepted); v93 23 borderline (9 accepted), 3 of them under 50% holds. **About 6–9% of decisions depend on which judges were on the panel.** That is the noise floor any prediction (§7) has to be judged against.

### 5.2 Rubric sensitivity (findings; a panel is Proposed)

| Question | v88 / v93 result |
|---|---|
| Drop one category | Dropping Swan would change 13 v88 decisions. Solo and Swan correlate at r 0.87. |
| Re-weight | v93's 60/40 Scales weighting vs equal weights: 3 decisions change |
| Drop any one factor | No meaningful change |
| Scales vs Solo | Within a Room, judges correlate at r 0.69–0.88; across Scales and Solo Rooms, about 0.6, with 6–9% of candidates 50+ points apart. These are real performance differences, not missing judges. |
| Grade | **Matters when grades share a pool:** v88 9th graders 48% accepted vs 11th graders 77%; v93 6th graders 54% vs 8th graders 80%. (This corrects an earlier "grade: no pattern" note.) |
| Uploader, recording length, registration phase | No meaningful pattern |

**Proposed:** a "Rubric sensitivity" panel on the Selection tab (drop a category, equal weights, number of decisions that change) so Event Managers can review rubric design between seasons.

### 5.3 Draft Roster Generation

**Future.** It depends on §7 and on cut-off history. The building blocks (cut-off strategies, `version_ensemble_cutoffs`, the borderline band) exist. A projected roster should report its borderline candidates using the panel method, not a point band.

---

## 6. Track B3: Teacher and student analytics

### 6.1 Built

| Measure | Service | Finding |
|---|---|---|
| School retention | `SchoolRetentionService` (Scorecard Registration tab) | Year-over-year participation is led by schools, with new-to-event and new-to-TDR teacher counts |
| **Student return** | `StudentReturnService` (Registration tab, snapshot schema 5+, PDF) | **The strongest cross-Version finding.** Last year's not-accepted non-seniors came back at about half the rate of accepted ones: v88 29% vs 65%, v93 32% vs 60%. 97–98% were still on a teacher roster, so leaving was a choice. In v93, only 11 of 59 accepted 8th graders returned as 9th graders. |

v88 used the same 227 seats in both years while acceptance rose from 51% to 66%. Schools at or under 50% acceptance the year before shrank by a median of 45% (r 0.47). v93 doesn't show this because most of its schools were above 75%.

### 6.2 Why student feedback matters

The return gap is the strongest argument for the draft's "growth framing, never pass/fail" principle. A not-accepted student who gets a specific improvement path may come back, while one who only sees a "Not Accepted" result often doesn't.

### 6.3 Future (unchanged in intent from the draft)

- Per-teacher category strengths and gaps (Scales vs Solo vs third category), with year-over-year trajectory.
- Recommendation text ("your students average 2.1 on intonation but 4.8 on musicianship…"), driven by configured factor names, never hard-coded "Quintet" or "Musicianship".
- Anonymized benchmarking ("your students vs. the event average"), opt-in, teachers see only their own data.
- Per-student breakdowns, teacher-only.

**Launch phases (kept):**
1. View-only, current Version only, opt-in. Teachers request breakdowns after results are released.
2. Keep history after legal review and committee buy-in.
3. Multi-year student tracking.

**Privacy rules already in place:** snapshots store candidate ids only and look up names live. Check-ins are aggregate-only (minimum 3 respondents).

---

## 7. Track B4: Score Prediction Engine (Future)

The draft treated this as the first module. It is now **last**, and it depends on data.

**Blockers:**
- Scored data is two Versions with different rubrics (§1.1), about 690 candidates in total, and Tenor/Bass parts with 13–37 candidates each.
- No legacy scores (§2).
- Labels are reconciled, not independent (§4.3).
- Range compression and ties (§4.2) reduce the information in each label.

**Before starting:**
1. Decide on legacy score import (§2).
2. Ship score revision history (§4.3) so first-save scores exist as labels.
3. Set a data threshold, e.g. at least 3 seasons of one event's rubric, or at least N candidates per voice part.
4. Measure success against the **6–9% panel-dependence floor** (§5.1): a model can't be expected to beat the disagreement between two equally valid judge panels. Drop the draft's guessed "±2–3 points composite".

**Approach (kept from the draft, unvalidated):** Python feature extraction (librosa, CREPE pitch detection, parselmouth/Praat): pitch accuracy by scale degree, timing, vibrato, spectral profile, resonance, dynamics, phrasing. Gradient-boosted trees or a small neural net. One model across voice parts with voice part as a feature (for the small Tenor/Bass pools). Hold back 20% for validation. Category and factor identities come from configuration.

**Budget:** the draft's 80–120 hours and $100–200 per batch covered judge analytics as well, and much of that work is now done. Re-estimate once the blockers are cleared.

---

## 8. Risks and mitigations

| Risk | Mitigation |
|---|---|
| FERPA / NJ student data privacy | Legal review before persisting per-student feedback beyond the current Version |
| Teacher misuse (cherry-picking who to submit) | Show the return gap (§6.1) as the reason to submit inclusively. Growth framing. |
| Prediction treated as authoritative | Label everything as estimates. Never feed predictions or normalized scores into cut-offs (§4.4). |
| Judge analytics used punitively | Check-ins stay anonymous. Drift is measured only against co-judges. No messages to individual judges without season-level evidence. |
| Analytics drifting from live data | Reports read the Close snapshot. A new snapshot field means a `SCHEMA_VERSION` bump and re-running `analytics:snapshot` on closed Versions. |
| Closing a Version undecided | Close Audition finalize guard (§3.1) |
| Wrong-part or wrong recordings reaching judges | Voice-part match stamps, cut-off lock, Tab Room replacement (§3.1) |
| Data retention | Retention policy and parent-requested deletion before Phase 2 (§6.3) |

---

## 9. Open questions

**Resolved:**
- ~~Authentication model for teacher access~~ Existing TDR accounts with spatie roles.
- ~~Data format and delivery for recordings and scores~~ For TDR2027 Versions: `scores` table plus S3 recordings. Imported Versions have no scores (see below).
- ~~Is fatigue a real effect?~~ Not in v93 (§4.2).

**Open:**
- [ ] Legal review: does audition data fall under FERPA or NJ student data privacy law?
- [ ] Audition committee buy-in for teacher and student feedback.
- [ ] **Import legacy scores?** (§2)
- [ ] **Build score revision history?** (§4.3) It's a prerequisite for honest agreement measures and for §7.
- [ ] **Short-listen flag for Solo Rooms:** decided 2026-12-14 to keep the flag as it is for now, even though v88 and v93 both show that short Solo listens don't hurt agreement. Re-check after v97 and v101 (likely) have closed: compare short and full Solo listens against co-judges on those Versions, then decide again whether to soften the flag.
- [ ] Rubric sensitivity panel (§5.2): build?
- [ ] Judging windows vs end-of-marking-period grading: advise Event Managers on window dates?
- [ ] Solo piece rotation: is the distribution balanced enough to analyze by piece? (Needs piece identification per Version, which isn't modeled yet.)
- [ ] Retention and archival policy for student-level data.

---

## 10. References

- `docs/plans/version-analytics-report.md`: analytics report plan and to-dos
- `docs/plans/adjudicate-by-category.md`
- `docs/plans/recording-voice-part-match-todo.md`, `docs/plans/voice-part-recording-audit.md`
- `docs/plans/event-version-orientation.md` §5.9 (Audition Environment), §7 (Adjudication Wizard reference)
- `resources/docs/runbook.md`: `analytics:snapshot`, prod commands
