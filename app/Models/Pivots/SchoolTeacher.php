<?php

declare(strict_types=1);

namespace App\Models\Pivots;

use App\Enums\SchoolType;
use App\Enums\TeacherRole;
use App\Models\School;
use App\Models\Teacher;
use App\Models\User;
use App\Observers\SchoolTeacherObserver;
use App\Support\CommercialEmailDomains;
use Database\Factories\Pivots\SchoolTeacherFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Str;

#[Fillable(['school_id', 'teacher_id', 'role', 'replacing_teacher_name', 'replaced_teacher_id', 'is_active', 'school_email', 'verified_at', 'school_email_confirmed_at', 'approved_school_email', 'replacement_transferred_at', 'replacement_notified_at', 'replacement_objected_at'])]
#[ObservedBy(SchoolTeacherObserver::class)]
class SchoolTeacher extends Pivot
{
    /** @use HasFactory<SchoolTeacherFactory> */
    use HasFactory;

    public $incrementing = true;

    protected $table = 'school_teacher';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => TeacherRole::class,
            'is_active' => 'boolean',
            'verified_at' => 'datetime',
            'school_email_confirmed_at' => 'datetime',
            'replacement_transferred_at' => 'datetime',
            'replacement_notified_at' => 'datetime',
            'replacement_objected_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /**
     * @return BelongsTo<Teacher, $this>
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    /**
     * @return BelongsTo<Teacher, $this>
     */
    public function replacedTeacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'replaced_teacher_id');
    }

    /**
     * @return HasMany<SchoolTeacherSubject, $this>
     */
    public function subjects(): HasMany
    {
        return $this->hasMany(SchoolTeacherSubject::class, 'school_teacher_id');
    }

    /**
     * A school is "Pending" until its school_email is set and verified — until
     * then the teacher hasn't proven their affiliation, so the Active/Inactive
     * toggle is hidden in favor of resolving verification first.
     */
    public function isPending(): bool
    {
        return blank($this->school_email) || blank($this->verified_at);
    }

    /**
     * Sort precedence for status displays: Active, then Pending, then Inactive.
     * Pending takes priority over is_active — an unverified link's eventual
     * Active/Inactive state hasn't been established yet.
     */
    public function statusSortRank(): int
    {
        return match (true) {
            $this->isPending() => 1,
            $this->is_active => 0,
            default => 2,
        };
    }

    /**
     * The teacher clicked the link for this address, but it isn't trusted for
     * the school yet, so the link waits on the Founder's Teacher Verification
     * page. Still isPending(): no access until approved.
     */
    public function isAwaitingApproval(): bool
    {
        return filled($this->school_email)
            && blank($this->verified_at)
            && filled($this->school_email_confirmed_at);
    }

    /**
     * Whether this link's school_email may be verified without the Founder.
     * See trustsSchoolEmail().
     */
    public function schoolEmailIsTrusted(): bool
    {
        if (blank($this->school_email)) {
            return false;
        }

        $teacher = $this->teacher()->with('user')->first();

        return self::trustsSchoolEmail(
            (int) $this->school_id,
            (int) $this->teacher_id,
            (string) $this->school_email,
            $this->approved_school_email,
            $teacher?->user,
        );
    }

    /**
     * Confirming a school email proves the teacher controls the address, not
     * that it belongs to the school — anyone can own a non-Gmail domain. So an
     * address is only trusted (verified without the Founder) when:
     *
     *  - it is the address (or another address on the domain) this same link
     *    was approved with before, e.g. after the annual reset, or
     *  - its domain matches an address the Founder (or the old rules) approved
     *    for ANOTHER teacher at this school — never a personal provider such as
     *    gmail.com, which proves nothing about a school, or
     *  - the school is a studio, the address is the teacher's own verified
     *    account email, and no other teacher has an approved link there yet
     *    (a studio is normally one teacher's business; a second claimant waits).
     */
    public static function trustsSchoolEmail(int $schoolId, int $teacherId, string $email, ?string $approvedEmail, ?User $user): bool
    {
        $email = mb_strtolower(trim($email));

        if ($email === '') {
            return false;
        }

        if ($approvedEmail !== null && mb_strtolower(trim($approvedEmail)) === $email) {
            return true;
        }

        $domain = self::emailDomain($email);
        $isPersonalProvider = CommercialEmailDomains::matches($email);

        // A new address on the domain this same link was already approved with.
        if ($approvedEmail !== null && ! $isPersonalProvider && self::emailDomain($approvedEmail) === $domain) {
            return true;
        }

        $otherApprovedEmails = self::query()
            ->where('school_id', $schoolId)
            ->where('teacher_id', '!=', $teacherId)
            ->whereNotNull('approved_school_email')
            ->pluck('approved_school_email');

        if (! $isPersonalProvider
            && $otherApprovedEmails->contains(fn (string $approved): bool => self::emailDomain($approved) === $domain)) {
            return true;
        }

        // getRawOriginal(): Eloquent's value() would return the enum cast.
        $isStudio = School::find($schoolId)?->getRawOriginal('type') === SchoolType::Studio->value;

        return $isStudio
            && $otherApprovedEmails->isEmpty()
            && $user !== null
            && $user->hasVerifiedEmail()
            && mb_strtolower(trim((string) $user->email)) === $email;
    }

    public static function emailDomain(string $email): string
    {
        return mb_strtolower(trim(Str::afterLast($email, '@')));
    }
}
