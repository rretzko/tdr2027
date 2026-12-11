# Adjudicate by Category

Status: **Released 2026-12-11** (main c0e07c8; guide PDFs uploaded the same day). See
"Build notes" at the end for decisions and what's left for release.
Branch: `feature/adjudicate-by-category` (off `dev`). Do not push or merge while
any Version is in its adjudication window, so judges never see the page change
mid-judging.

## Why

A Version 88 judge in the "Bass" Room (voice parts Bass I + Bass II; categories
Scales, Solo, Swan) asked to judge one category at a time: all Scales, then all
Solos, then all Swans. Keeping the ear on one task should give more consistent
scores.

Filtering the roster is not enough, because today:

- `Adjudicate::save()` requires **every** factor in **every** category, so a
  judge who has heard only Scales can't save.
- "Done" (`AdjudicationService::judgeCompletionFor()`), *Next candidate*
  and the ⅓ / ⅔ / one-to-go check-ins all count only full score sheets.
- Room Scores appears once the judge has saved *any* score for a candidate
  (`Adjudicate.php` `$judgeHasScoredSelected`). In category mode the judge
  would see the other judges' Solo and Swan scores before hearing them.

## Design

### Mode switch

On the Adjudicate page, *Work by*: **Student** (today's flow, the default) or
**Category**. It's the judge's choice, kept in the URL (`#[Url]` properties
`mode` and `categoryId`) so a reload keeps their place. Scores are stored per
factor, so switching modes partway through is safe.

### The category queue (Category mode only)

A list of segments, category first, then voice part, each showing this judge's
done / total:

```
Scales · Bass I     31 / 42
Scales · Bass II     0 / 38
Solo   · Bass I      0 / 42
...
```

- Categories in `score_categories.order_by`, voice parts in `sort_order`
  (the same order as `candidatesForRoom()`).
- A room with one voice part or one category collapses on its own.
- Clicking a segment makes it active. The roster grid shows only that
  segment's candidates, and the checkmark means "scored this category".
- At the voice-part boundary, show a clear "Now Bass II: Solo" heading: the
  Solo and Swan pieces may differ by voice part.
- When a segment is finished, offer the next unfinished one.
- Later, not in this build: a toggle for voice part first (Bass I through all
  categories, then Bass II).

### Scoring panel in Category mode

- Recordings: only the active category's recording. `recordingsForCandidate()`
  already matches `file_type` to the category description; add an optional
  category filter.
- Factors: only the active category's factors.
- Save: validate only that category's factors. `saveScores()` already skips
  factors that aren't passed, so it needs no change.
- *Next candidate*: the next candidate in the active segment that doesn't have
  this category fully scored, then on into the next segment.

## Changes

### 1. Room Scores gate (both modes, do first)

Show another judge's scores only for categories **this** judge has fully saved
for that candidate. In Student mode nothing changes in practice (a save covers
every category). In Category mode it prevents bias. In the Room Scores table,
categories not yet saved show "—" or a "Score this category to see Room scores"
note.

### 2. AdjudicationService

- `categoryCompletionFor(RoomJudge, Collection $candidateIds, ScoreCategory): array<int,bool>`,
  meaning every factor of that category has been scored. Group `scores` by
  `candidate_id` where `score_category_id` = category.
- `recordingsForCandidate(..., ?ScoreCategory $category = null)`.
- Segment builder `categorySegments(RoomJudge)`: category × voice part, with
  candidate ids and done counts. One scores query, not one per segment.
- `judgeCompletionFor()` keeps meaning "the whole score sheet". The Tab Room,
  analytics and status colors depend on it.

### 3. Adjudicate component

- New public properties `mode` ('student' | 'category') and `categoryId`,
  both `#[Url]`. Validate `categoryId` against the room rubric. If it's
  invalid, fall back to the first unfinished segment.
- `save()`: in Category mode, build rules from the active category's factors
  only. Keep the "judging ended" re-check.
- `nextCandidate()`: branch on mode.
- `selectCandidate()`: in Category mode, load `existingScoresFor()` but show
  only that category's factors.

### 4. Check-ins (JudgeCheckpoint)

Today they're counted in full sheets: `completed` / `candidates->count()`.
Change both modes to count **candidate-category units**: done = scored
(candidate, category) pairs, total = candidates × categories. In Student mode
this gives the same milestones, because each save adds whole sheets. `reachedAt()`
needs an exact match, so a save that crosses a threshold must still trigger:
compare thresholds between the before and after counts instead of `===`. Check
whether Student mode needs the same fix (one save = several units).
"Completion" toast: fires when units done = total.
`messageValues()` done/total/remaining are shown to the judge. Keep them in
candidates ("{done} of {total} candidates") in Student mode, and use
"scores" or show both in Category mode. Re-read the `messages()` / `tips()`
text before deciding.

### 5. Analytics (adjudication_events): migration needed

- Migration: add nullable `score_category_id` (FK score_categories, nullOnDelete)
  to `adjudication_events`. Add it to `AdjudicationEvent` fillable.
  `CandidateOpened` events in Category mode store the active category. Null
  means Student mode, which also covers all old rows.
- `roster_position`: in Category mode, use the position within the segment's
  candidate list, or null. Decide which and document it in the docblock.
- `JudgeMeasuresService::reopenedAfterSave()`: a Category-mode open of a
  candidate for a category *not yet saved* is not a reopen. Count it only if
  that category was already saved (per-category first-save time).
- `ListeningEstimate::heardRatio()`: in Category mode the first save covers one
  category, so measure against that category's recording only (durations
  limited to it), per category save, not per whole sheet. Otherwise
  category-mode judges look like short listeners.
- Check the rest of `JudgeMeasuresService` and `AdjudicationProgressService`
  (on-time check, fatigue/drift by order, "Heard" column) for sheet-level
  assumptions. Sheet "first"/"last" times will stretch over the whole session
  in Category mode.
- Optional: record the mode on the Version analytics snapshot so reports can
  say how many judges used it.

### 6. Tab Room / Scorecard

- More candidates will show "partial" (yellow) mid-judging in Category mode.
  That's correct, but add a line to the AdjudicationTracking legend or a
  tooltip: "Judges working by category leave candidates partial until the
  last category."
- No change to the tolerance / status logic.

### 7. Docs

- Judge user guide (docs/user-guides): a short "Working by category" section,
  then rebuild and upload the PDFs (runbook §11.1).
- Runbook: support row ("judge's progress looks stuck at 0%", "lots of yellow
  in Tab Room").

## Tests (only new/related; full suite only if asked)

`tests/Feature/AdjudicateTest.php`, `AdjudicationServiceTest.php`,
`AdjudicationTrackingTest.php`, plus the JudgeMeasures / ListeningEstimate tests.

- Category mode saves only the active category; other categories stay unscored.
- Category save with a missing factor in that category fails; factors from
  other categories aren't required.
- Room Scores hides categories the judge hasn't saved (both modes).
- Next candidate walks the segment, then moves to the next segment.
- Segments are ordered category → voice part. Done counts are correct.
- Check-ins fire at ⅓ / ⅔ / one-to-go in both modes, including a save that
  crosses a threshold.
- `CandidateOpened` stores score_category_id in Category mode, null in Student
  mode.
- reopenedAfterSave ignores the first open for a new category.
- heardRatio for a category save uses only that category's recording.
- Invalid `categoryId` in the URL falls back cleanly.
- Mode switch partway through keeps existing scores.

Then: Pint, full-project PHPStan (no path args), `composer dump-autoload`
after new classes.

## Release

- Prod migration (adjudication_events.score_category_id) must be run by hand.
  Migrations aren't run on deploy.
- Push to main only when **no** Version is inside its adjudication window.
- Tell Event Managers before their next adjudication window. Tell the judge who
  asked.

## Order of work

1. Room Scores gate + tests
2. Service methods + tests
3. Component (mode, save, next) + view (mode switch, segment queue, filtered panel)
4. Check-ins
5. Migration + analytics adjustments + tests
6. Tab Room legend, docs, runbook

## Build notes (2026-12-11)

Decisions made while building:

- The active segment is `categoryId` + `voicePartId` (both `#[Url]`), not
  just the category, so the roster can show one voice part.
- Next candidate in Category mode wraps round to earlier unfinished
  segments after the last one; Student mode still only moves forward.
- Check-ins: Student mode counts full sheets out of the roster (as before);
  Category mode counts candidate-category pairs out of candidates ×
  categories. Both use `JudgeCheckpoint::crossedBetween()`, so a save that
  jumps a threshold still triggers. The message wording is unchanged
  ("{done} of {total}" reads as pairs in Category mode).
- `roster_position` in Category mode is the place in the segment's list.
- `JudgeMeasuresService`: reopen, replay and "revised" are judged per
  category. A Student-mode open is a reopen only after every category in
  the rubric was saved.
- `AdjudicationProgressService`: each sheet carries its separate saves
  (`JudgeSave::$saves`, categories first saved within 5 s merged). Listening
  is measured per save against that save's recordings; pace gaps are scaled
  to a whole sheet; sittings count every save; "just started" uses the share
  of factors entered. Progress and completed still count full sheets.
- The mode isn't recorded on the analytics snapshot (optional item, skipped).

Left for release:

- ~~Rebuild the guide PDFs.~~ Done 2026-12-11 (run build.py from PowerShell; from Git Bash, Edge silently writes nothing). Uploaded to S3 2026-12-11 after the deploy.
- ~~Run the migration on production before the deploy.~~ Done 2026-12-11
  (SQL by hand, recorded in `migrations`).
- ~~Push to main only when no Version is in its adjudication window.~~ Pushed 2026-12-11; no window was open.
- Still to do: tell Event Managers before Version 97's window (Jan 30, 2027), and tell the judge who asked.
