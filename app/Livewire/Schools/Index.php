<?php

declare(strict_types=1);

namespace App\Livewire\Schools;

use App\Enums\SchoolType;
use App\Enums\TeacherRole;
use App\Mail\SchoolEmailVerificationMail;
use App\Models\CoTeacherGrant;
use App\Models\County;
use App\Models\Geostate;
use App\Models\Pivots\SchoolTeacher;
use App\Models\Pivots\StudentTeacher;
use App\Models\School;
use App\Models\Teacher;
use App\Rules\NotCommercialEmailDomain;
use App\Services\CoTeacherAccessService;
use App\Support\CommercialEmailDomains;
use App\Support\ReplacedTeacherStudentTransfer;
use App\Support\ReplacementTransferNotice;
use App\Support\SchoolMatcher;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL as UrlFacade;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
class Index extends Component
{
    use WithPagination;

    /**
     * Studios rarely have a domain of their own, so a studio director whose only
     * address is a personal one (e.g. Gmail) would otherwise be unable to save a
     * school email at all. For a studio, a personal-provider address is accepted
     * only when it is the teacher's own account email — it then auto-verifies via
     * schoolEmailVerificationFields() exactly as it would for any school.
     */
    private const STUDIO_PERSONAL_EMAIL_MESSAGE = 'For a studio, a personal email provider (e.g. Gmail) is only accepted if it is the same as your account email. Use your account email, or an address on your studio\'s own domain.';

    #[Url]
    public string $search = '';

    public string $sortColumn = 'name';

    public string $sortDirection = 'asc';

    public ?int $editingSchoolId = null;

    public bool $isAdding = false;

    public bool $confirmedNewSchool = false;

    /**
     * Set once the teacher picks a suggested existing school instead of creating
     * a new one. Only a selection — saving still waits for the Save button, which
     * calls linkExistingSchool() against this id instead of saveAdd().
     */
    public ?int $linkingSchoolId = null;

    public string $edit_role = '';

    public bool $edit_is_replacing_teacher = false;

    public string $edit_replaced_teacher_id = '';

    /**
     * A free-typed replaced-teacher name from before the picker existed, kept
     * as-is unless the teacher picks someone from the list instead.
     */
    public string $edit_replacing_teacher_name = '';

    public string $edit_school_email = '';

    public string $edit_name = '';

    public string $edit_type = '';

    public string $edit_city = '';

    public string $edit_zip_code = '';

    public string $edit_geostate_id = '';

    public string $edit_county_id = '';

    /**
     * Which school's Co-Teachers modal is open — see
     * docs/plans/co-teacher-definition.md §5.
     */
    public ?int $managingCoTeachersSchoolId = null;

    public string $newCoTeacherId = '';

    public function sortBy(string $column): void
    {
        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = 'asc';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function deactivate(int $schoolId): void
    {
        // A model-instance update, not updateExistingPivot() (a raw query-
        // builder statement that never fires Eloquent events) — SchoolTeacher
        // is #[ObservedBy(SchoolTeacherObserver::class)], which auto-revokes
        // any co_teacher_grants row resting on this (school, teacher) pair
        // going inactive (docs/plans/co-teacher-definition.md §3).
        $this->schoolTeacherPivot($schoolId)?->update([
            'is_active' => false,
            'school_email' => null,
            'verified_at' => null,
        ]);
    }

    public function activate(int $schoolId): void
    {
        $this->schoolTeacherPivot($schoolId)?->update(['is_active' => true]);
    }

    private function schoolTeacherPivot(int $schoolId): ?SchoolTeacher
    {
        return SchoolTeacher::where('teacher_id', $this->teacher()->id)
            ->where('school_id', $schoolId)
            ->first();
    }

    public function isPending(SchoolTeacher $pivot): bool
    {
        return $pivot->isPending();
    }

    public function remove(int $schoolId): void
    {
        $teacher = $this->teacher();

        if (StudentTeacher::where('teacher_id', $teacher->id)->where('school_id', $schoolId)->exists()) {
            $this->addError('remove', 'This school cannot be removed while students are linked to you there.');

            return;
        }

        // school_teacher_subject rows (the subjects taught there) foreign-key to
        // school_teacher and aren't cascade-deleted, so they have to go first or
        // detach() below fails with an integrity constraint violation.
        SchoolTeacher::where('teacher_id', $teacher->id)->where('school_id', $schoolId)->first()?->subjects()->delete();

        $teacher->schools()->detach($schoolId);
    }

    public function add(): void
    {
        $this->editingSchoolId = null;
        $this->isAdding = true;
        $this->confirmedNewSchool = false;
        $this->linkingSchoolId = null;

        $this->edit_role = TeacherRole::Primary->value;
        $this->edit_is_replacing_teacher = false;
        $this->edit_replaced_teacher_id = '';
        $this->edit_replacing_teacher_name = '';
        $this->edit_school_email = '';

        $this->edit_name = '';
        $this->edit_type = SchoolType::School->value;
        $this->edit_city = '';
        $this->edit_zip_code = '';
        $this->edit_geostate_id = '';
        $this->edit_county_id = '';

        $this->resetErrorBag();
    }

    public function edit(int $schoolId): void
    {
        $school = $this->teacher()->schools()->findOrFail($schoolId);
        $pivot = $school->pivot;

        $this->editingSchoolId = $school->id;

        $this->edit_role = (string) $pivot->getRawOriginal('role');
        $this->edit_is_replacing_teacher = $pivot->replaced_teacher_id !== null || $pivot->replacing_teacher_name !== null;
        $this->edit_replaced_teacher_id = $pivot->replaced_teacher_id !== null ? (string) $pivot->replaced_teacher_id : '';
        $this->edit_replacing_teacher_name = $pivot->replaced_teacher_id === null ? ($pivot->replacing_teacher_name ?? '') : '';
        $this->edit_school_email = $pivot->school_email ?? '';

        $this->edit_name = $school->name;
        $this->edit_type = (string) $school->getRawOriginal('type');
        $this->edit_city = $school->city;
        $this->edit_zip_code = $school->zip_code;
        $this->edit_geostate_id = $school->geostate_id !== null ? (string) $school->geostate_id : '';
        $this->edit_county_id = (string) $school->county_id;

        $this->resetErrorBag();
    }

    public function updatedEditGeostateId(): void
    {
        $this->edit_county_id = '';
    }

    /**
     * Other teachers linked to the school in scope (active or not — a departing
     * teacher's pivot row isn't necessarily removed when they leave), keyed by
     * teacher id, so the teacher being replaced is picked from a list instead of
     * free-typed and matched by name. Empty while adding a brand-new school,
     * since there's no one there yet to replace.
     *
     * @return Collection<int, string>
     */
    public function replacingTeacherOptions(?int $schoolId = null): Collection
    {
        $schoolId ??= $this->linkingSchoolId ?? $this->editingSchoolId;

        if ($schoolId === null) {
            return collect();
        }

        return ReplacedTeacherStudentTransfer::replaceableTeacherOptions($schoolId, $this->teacher()->id);
    }

    public function schoolEmailDomainWarning(): ?string
    {
        if ($this->edit_school_email === '' || ! str_contains($this->edit_school_email, '@')) {
            return null;
        }

        if (! CommercialEmailDomains::matches($this->edit_school_email)) {
            return null;
        }

        if ($this->isStudioInScope($this->linkingSchoolId ?? $this->editingSchoolId)) {
            return $this->matchesAccountEmail($this->edit_school_email)
                ? null
                : self::STUDIO_PERSONAL_EMAIL_MESSAGE;
        }

        return 'This looks like a personal email provider. School emails need to be on your school\'s own domain.';
    }

    /**
     * Whether the school in scope is a studio. An existing school (being edited or
     * linked to) is judged by its stored type, not edit_type, so switching the Type
     * radio from School to Studio in the same save can't unlock the studio
     * exemption for a real school. Only a brand-new school (null id) uses edit_type.
     * Validation passes the id of the school actually being saved rather than
     * reading linkingSchoolId/editingSchoolId, since those public properties can
     * be set client-side independently of the school the save writes to.
     */
    private function isStudioInScope(?int $schoolId): bool
    {
        if ($schoolId !== null) {
            return School::find($schoolId)?->getRawOriginal('type') === SchoolType::Studio->value;
        }

        return $this->edit_type === SchoolType::Studio->value;
    }

    private function matchesAccountEmail(string $email): bool
    {
        return mb_strtolower(trim($email)) === mb_strtolower(trim($this->teacher()->user->email));
    }

    /**
     * Existing schools that look like what's being typed into the Add-school form,
     * so a teacher is steered toward linking to one of them instead of creating a
     * duplicate. Only relevant while adding — editing a school against itself would
     * just match the record being edited.
     *
     * @return Collection<int, array{school: School, percent: float}>
     */
    public function schoolSuggestions(): Collection
    {
        if (! $this->isAdding) {
            return collect();
        }

        return SchoolMatcher::suggestions(
            $this->edit_name,
            $this->edit_geostate_id !== '' ? (int) $this->edit_geostate_id : null,
            $this->edit_zip_code !== '' ? $this->edit_zip_code : null,
            $this->edit_county_id !== '' ? (int) $this->edit_county_id : null,
        );
    }

    /**
     * Marks a suggested school as the one the teacher means, without saving
     * anything yet — only the Save button persists it (via linkExistingSchool()).
     */
    public function selectSuggestedSchool(int $schoolId): void
    {
        $school = School::findOrFail($schoolId);

        $this->linkingSchoolId = $schoolId;
        $this->confirmedNewSchool = false;

        $this->edit_type = (string) $school->getRawOriginal('type');
        $this->edit_city = $school->city;
        $this->edit_zip_code = $school->zip_code;
        $this->edit_geostate_id = $school->geostate_id !== null ? (string) $school->geostate_id : '';
        $this->edit_county_id = (string) $school->county_id;
    }

    /**
     * Confirms the teacher wants to create a new school rather than link to one
     * of the suggested matches.
     */
    public function confirmNewSchool(): void
    {
        $this->confirmedNewSchool = true;
        $this->linkingSchoolId = null;
    }

    /**
     * Links the teacher to an existing school suggested as a likely duplicate,
     * instead of creating a new School record for it.
     */
    public function linkExistingSchool(int $schoolId): void
    {
        $teacher = $this->teacher();
        $school = School::findOrFail($schoolId);

        $this->validate($this->teacherRelationshipValidationRules($school->id));

        $existingPivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $teacher->id)->first();
        $newSchoolEmail = $this->edit_school_email !== '' ? $this->edit_school_email : null;
        $previousSchoolEmail = $existingPivot !== null && $existingPivot->school_email !== '' ? $existingPivot->school_email : null;

        $pivot = SchoolTeacher::updateOrCreate(
            ['school_id' => $school->id, 'teacher_id' => $teacher->id],
            [
                'role' => $this->edit_role,
                ...$this->replacementFields($school->id),
                'is_active' => true,
                'school_email' => $newSchoolEmail,
                ...$this->schoolEmailVerificationFields($school->id, $previousSchoolEmail, $newSchoolEmail, $teacher, $existingPivot?->approved_school_email),
            ]
        );

        if ($newSchoolEmail !== null && $newSchoolEmail !== $previousSchoolEmail) {
            $this->sendVerificationEmailIfNeeded($school->id, $teacher);
        }

        $this->isAdding = false;
        $this->confirmedNewSchool = false;
        $this->linkingSchoolId = null;
        $this->modal('edit-school')->close();

        Flux::toast(text: "You're now linked to {$school->name}.".$this->replacementToastSuffix($pivot), variant: 'success');
    }

    public function saveEdit(): void
    {
        $teacher = $this->teacher();
        $school = $teacher->schools()->findOrFail($this->editingSchoolId);
        $pivot = $school->pivot;

        $this->validate($this->schoolValidationRules($school->id));

        $newSchoolEmail = $this->edit_school_email !== '' ? $this->edit_school_email : null;
        // Normalized in case school_email was left as '' rather than NULL by a direct
        // database edit — otherwise that's indistinguishable from a real change below.
        $previousSchoolEmail = $pivot->school_email !== '' ? $pivot->school_email : null;

        // $pivot->update(), not updateExistingPivot() — see the comment on
        // deactivate() above; $pivot is already the real SchoolTeacher model
        // instance for this row (Teacher::schools() uses ->using(SchoolTeacher::class)).
        $pivot->update([
            'role' => $this->edit_role,
            ...$this->replacementFields($school->id),
            'school_email' => $newSchoolEmail,
            ...$this->schoolEmailVerificationFields($school->id, $previousSchoolEmail, $newSchoolEmail, $teacher, $pivot->approved_school_email),
        ]);

        $school->update([
            'name' => $this->edit_name,
            'type' => $this->edit_type,
            'city' => $this->edit_city,
            'zip_code' => $this->edit_zip_code,
            'geostate_id' => $this->edit_geostate_id !== '' ? (int) $this->edit_geostate_id : null,
            'county_id' => (int) $this->edit_county_id,
        ]);

        if ($newSchoolEmail !== null && $newSchoolEmail !== $previousSchoolEmail) {
            $this->sendVerificationEmailIfNeeded($school->id, $teacher);
        }

        $this->editingSchoolId = null;
        $this->modal('edit-school')->close();

        Flux::toast(text: "{$school->name} updated successfully.".$this->replacementToastSuffix($pivot), variant: 'success');
    }

    public function saveAdd(): void
    {
        $teacher = $this->teacher();

        $this->validate($this->schoolValidationRules(null));

        // Re-checked server-side (not just gated behind the UI's "None of these"
        // button) so a duplicate can't be created by resubmitting after suggestions
        // were dismissed, or by calling this method directly.
        if (! $this->confirmedNewSchool && $this->schoolSuggestions()->isNotEmpty()) {
            $this->addError('edit_name', 'This looks like it may already exist — pick one of the suggested matches above, or confirm you want to add a new one.');

            return;
        }

        $school = School::create([
            'name' => $this->edit_name,
            'type' => $this->edit_type,
            'city' => $this->edit_city,
            'zip_code' => $this->edit_zip_code,
            'geostate_id' => $this->edit_geostate_id !== '' ? (int) $this->edit_geostate_id : null,
            'county_id' => (int) $this->edit_county_id,
            'school_year' => 'US',
        ]);

        $newSchoolEmail = $this->edit_school_email !== '' ? $this->edit_school_email : null;

        // No replacing-teacher fields: a brand-new school has no one to replace
        // (the question is hidden while adding — see replacingTeacherOptions()).
        $teacher->schools()->attach($school->id, [
            'role' => $this->edit_role,
            'is_active' => true,
            'school_email' => $newSchoolEmail,
            ...$this->schoolEmailVerificationFields($school->id, null, $newSchoolEmail, $teacher, null),
        ]);

        if ($newSchoolEmail !== null) {
            $this->sendVerificationEmailIfNeeded($school->id, $teacher);
        }

        $this->isAdding = false;
        $this->modal('edit-school')->close();

        $addedPivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $teacher->id)->first();

        Flux::toast(text: "{$school->name} added successfully.".($addedPivot !== null ? $this->replacementToastSuffix($addedPivot) : ''), variant: 'success');
    }

    /**
     * The replacement fields to write for the school in scope: the picked teacher
     * (id + their name, for display), else an untouched legacy free-typed name,
     * else nothing.
     *
     * @return array{replaced_teacher_id: int|null, replacing_teacher_name: string|null}
     */
    private function replacementFields(int $schoolId): array
    {
        if (! $this->edit_is_replacing_teacher) {
            return ['replaced_teacher_id' => null, 'replacing_teacher_name' => null];
        }

        if ($this->edit_replaced_teacher_id !== '') {
            $teacherId = (int) $this->edit_replaced_teacher_id;

            return [
                'replaced_teacher_id' => $teacherId,
                'replacing_teacher_name' => $this->replacingTeacherOptions($schoolId)->get($teacherId),
            ];
        }

        return [
            'replaced_teacher_id' => null,
            'replacing_teacher_name' => $this->edit_replacing_teacher_name !== '' ? $this->edit_replacing_teacher_name : null,
        ];
    }

    /**
     * What happens next after this save: an address waiting for Founder
     * approval, a replaced teacher who has been emailed (and when their
     * students move), or a replacement still waiting on verification.
     */
    private function replacementToastSuffix(SchoolTeacher $pivot): string
    {
        // Re-read: the observer stamps confirmation/notice columns with
        // saveQuietly(), and a pivot from a BelongsToMany carries only
        // its withPivot() columns (not even id).
        $pivot = SchoolTeacher::where('school_id', $pivot->school_id)->where('teacher_id', $pivot->teacher_id)->first() ?? $pivot;

        if ($pivot->isAwaitingApproval()) {
            return ' Your school email is confirmed. TheDirectorsRoom.com will approve the link, usually within a day.';
        }

        if (ReplacementTransferNotice::isWaiting($pivot)) {
            $date = ReplacementTransferNotice::transferDate($pivot)?->format('F j, Y');

            return " We've let the teacher you replaced know. Their current students will move to you on {$date} unless they tell us they still teach there.";
        }

        $namesReplacement = $pivot->replaced_teacher_id !== null || filled($pivot->replacing_teacher_name);

        if ($namesReplacement && $pivot->verified_at === null) {
            return ' Once your school email is verified, we\'ll let the teacher you replaced know before their students move to you.';
        }

        return '';
    }

    /**
     * Validation rules shared by saveEdit() and saveAdd() — identical for both;
     * only whether an existing school's own name is excluded from the uniqueness
     * check differs (a new school has no id yet to exclude).
     *
     * @return array<string, array<int, mixed>>
     */
    private function schoolValidationRules(?int $ignoreSchoolId): array
    {
        return [
            ...$this->teacherRelationshipValidationRules($ignoreSchoolId),
            'edit_name' => [
                'required', 'string', 'max:255',
                Rule::unique('schools', 'name')->where('zip_code', $this->edit_zip_code)->ignore($ignoreSchoolId),
            ],
            'edit_type' => ['required', Rule::in([SchoolType::School->value, SchoolType::Studio->value])],
            'edit_city' => ['required', 'string', 'max:255'],
            'edit_zip_code' => ['required', 'string', 'max:5'],
            'edit_geostate_id' => ['nullable', 'integer', Rule::exists(Geostate::class, 'id')],
            'edit_county_id' => ['required', 'integer', Rule::exists(County::class, 'id')],
        ];
    }

    /**
     * The subset of validation rules covering only the teacher's relationship to a
     * school (role, replacing-teacher note, school email) — used both as part of
     * schoolValidationRules() and on its own by linkExistingSchool(), which doesn't
     * touch the school's own fields.
     *
     * @return array<string, array<int, mixed>>
     */
    private function teacherRelationshipValidationRules(?int $schoolId): array
    {
        $schoolEmailRules = ['required', 'email', 'max:255'];

        if ($this->edit_school_email !== '') {
            if (! $this->isStudioInScope($schoolId)) {
                $schoolEmailRules[] = new NotCommercialEmailDomain;
            } elseif (! $this->matchesAccountEmail($this->edit_school_email)) {
                $schoolEmailRules[] = new NotCommercialEmailDomain(self::STUDIO_PERSONAL_EMAIL_MESSAGE);
            }
        }

        return [
            'edit_role' => ['required', Rule::in([TeacherRole::Primary->value, TeacherRole::Coteacher->value])],
            // Required when replacing, unless a legacy free-typed name is already on file.
            'edit_replaced_teacher_id' => [
                $this->edit_is_replacing_teacher && $this->edit_replacing_teacher_name === '' ? 'required' : 'nullable',
                Rule::in($this->replacingTeacherOptions()->keys()->map(fn (int $id): string => (string) $id)->all()),
            ],
            'edit_school_email' => $schoolEmailRules,
        ];
    }

    /**
     * When school_email changes, its verification status doesn't carry over to the
     * new address. When it matches the teacher's own already-verified account email
     * it counts as confirmed without sending mail; otherwise it's reset and a link
     * is sent (see sendVerificationEmailIfNeeded()). Either way, a confirmed address
     * is only verified (the access gate) when it's trusted for this school
     * (SchoolTeacher::trustsSchoolEmail()) — else it waits for the Founder. When
     * school_email is unchanged, nothing here is touched.
     *
     * @return array{verified_at?: Carbon|null, school_email_confirmed_at?: Carbon|null}
     */
    private function schoolEmailVerificationFields(int $schoolId, ?string $previousSchoolEmail, ?string $newSchoolEmail, Teacher $teacher, ?string $approvedEmail): array
    {
        if ($newSchoolEmail === $previousSchoolEmail) {
            return [];
        }

        $confirmedByAccountEmail = $newSchoolEmail !== null
            && mb_strtolower(trim($newSchoolEmail)) === mb_strtolower(trim($teacher->user->email))
            && $teacher->user->hasVerifiedEmail();

        if (! $confirmedByAccountEmail) {
            return ['verified_at' => null, 'school_email_confirmed_at' => null];
        }

        $trusted = SchoolTeacher::trustsSchoolEmail($schoolId, $teacher->id, $newSchoolEmail, $approvedEmail, $teacher->user);

        return ['school_email_confirmed_at' => now(), 'verified_at' => $trusted ? now() : null];
    }

    private function sendVerificationEmailIfNeeded(int $schoolId, Teacher $teacher): void
    {
        // Re-fetched rather than threading a $pivot instance through from
        // either caller — both linkExistingSchool() and saveEdit() already
        // have their own for a different purpose, but re-querying here keeps
        // this method self-contained regardless of caller.
        $pivot = SchoolTeacher::where('school_id', $schoolId)->where('teacher_id', $teacher->id)->first();

        // Already confirmed (e.g. it's their account email) and waiting on the
        // Founder: another link would prove nothing new.
        if ($pivot === null || $pivot->verified_at !== null || $pivot->school_email === null || $pivot->school_email_confirmed_at !== null) {
            return;
        }

        $verificationUrl = UrlFacade::temporarySignedRoute(
            'school-email.verify',
            now()->addDays(3),
            ['schoolTeacher' => $pivot->id, 'email' => $pivot->school_email],
        );

        Mail::to($pivot->school_email)->send(new SchoolEmailVerificationMail($pivot, $verificationUrl));
    }

    /**
     * Opens the Co-Teachers modal for one of this teacher's own
     * active+verified schools — docs/plans/co-teacher-definition.md §5.
     */
    public function manageCoTeachers(int $schoolId): void
    {
        $pivot = $this->schoolTeacherPivot($schoolId);

        abort_if($pivot === null || ! $pivot->is_active || $pivot->verified_at === null, 403);

        $this->managingCoTeachersSchoolId = $schoolId;
        $this->newCoTeacherId = '';
        $this->resetErrorBag();
        $this->modal('co-teachers')->show();
    }

    /**
     * Unilateral, immediate — no approval from the recipient
     * (docs/plans/co-teacher-definition.md §0).
     */
    public function grantCoTeacher(CoTeacherAccessService $coTeacherAccess): void
    {
        abort_if($this->managingCoTeachersSchoolId === null, 400);

        $teacher = $this->teacher();
        $school = $this->schoolTeacherPivot($this->managingCoTeachersSchoolId)?->school;

        abort_if($school === null, 404);

        $grantableIds = $coTeacherAccess->grantableTeachers($teacher, $school)->pluck('id')->all();

        $this->validate([
            'newCoTeacherId' => ['required', Rule::in($grantableIds)],
        ]);

        CoTeacherGrant::create([
            'school_id' => $school->id,
            'granting_teacher_id' => $teacher->id,
            'co_teacher_id' => (int) $this->newCoTeacherId,
            'granted_by_user_id' => Auth::id(),
        ]);

        $this->newCoTeacherId = '';

        Flux::toast('Co-teacher access granted.', variant: 'success');
    }

    /**
     * Only the teacher who granted a share can revoke it — not the
     * recipient, and not "any manager" (docs/plans/co-teacher-definition.md §6).
     */
    public function revokeCoTeacherGrant(int $grantId): void
    {
        $grant = CoTeacherGrant::where('id', $grantId)
            ->where('granting_teacher_id', $this->teacher()->id)
            ->firstOrFail();

        $grant->delete();

        Flux::toast('Co-teacher access revoked.');
    }

    public function render(CoTeacherAccessService $coTeacherAccess): View
    {
        $teacher = $this->teacher();
        $managingSchool = $this->managingCoTeachersSchoolId !== null
            ? School::find($this->managingCoTeachersSchoolId)
            : null;

        return view('livewire.schools.index', [
            'schools' => $this->schools(),
            'geostates' => Geostate::orderBy('name')->get(),
            'editCounties' => $this->edit_geostate_id !== ''
                ? County::where('geostate_id', $this->edit_geostate_id)->orderBy('name')->get()
                : collect(),
            'managingSchool' => $managingSchool,
            'coTeacherGrantsGiven' => $managingSchool !== null
                ? CoTeacherGrant::where('school_id', $managingSchool->id)->where('granting_teacher_id', $teacher->id)->with('coTeacher.user')->get()
                : collect(),
            'coTeacherGrantsReceived' => $managingSchool !== null
                ? CoTeacherGrant::where('school_id', $managingSchool->id)->where('co_teacher_id', $teacher->id)->with('grantingTeacher.user')->get()
                : collect(),
            'grantableCoTeachers' => $managingSchool !== null
                ? $coTeacherAccess->grantableTeachers($teacher, $managingSchool)
                : collect(),
        ]);
    }

    private function teacher(): Teacher
    {
        return Auth::user()->teacher;
    }

    /**
     * @return LengthAwarePaginator<int, School>
     */
    private function schools(): LengthAwarePaginator
    {
        return $this->teacher()->schools()
            ->with(['county', 'geostate'])
            ->when($this->search !== '', fn ($query) => $query->where('name', 'like', "%{$this->search}%"))
            ->orderBy($this->sortColumn, $this->sortDirection)
            ->paginate(15);
    }
}
