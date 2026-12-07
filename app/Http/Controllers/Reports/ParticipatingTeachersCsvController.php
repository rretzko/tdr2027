<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Livewire\Events\Reports\ParticipatingTeachers;
use App\Models\Version;
use App\Services\VersionRoleAssignmentService;
use App\Support\Reports\CsvExport;
use App\Support\Reports\TeacherDisplay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Participating Teachers as a CSV, so Event staff can import it into a mail
 * client to build an email group. First Name / Last Name / Email are
 * separate columns because that's what contact importers (Gmail, Outlook)
 * map onto. Honors the page's current search, like Candidate Counts' CSV.
 */
class ParticipatingTeachersCsvController extends Controller
{
    public function __invoke(Request $request, Version $version, VersionRoleAssignmentService $roles): StreamedResponse
    {
        abort_unless($roles->canManageReports(Auth::user(), $version), 403);

        $countyIds = $roles->reportCountyIds(Auth::user(), $version);
        $rows = ParticipatingTeachers::filterAndSort(
            ParticipatingTeachers::baseRows($version, $countyIds),
            (string) $request->query('search', ''),
            'last_name',
            'asc',
        );

        return CsvExport::stream(
            "participating-teachers-{$version->id}.csv",
            ['First Name', 'Last Name', 'Email', 'Cell Phone', 'Work Phone', 'School', 'Registered'],
            $rows->map(fn (array $row): array => [
                $row['teacher']->user->first_name,
                $row['teacher']->user->last_name,
                $row['teacher']->user->email,
                TeacherDisplay::cellPhoneFormatted($row['teacher']) ?? '',
                TeacherDisplay::workPhoneFormatted($row['teacher']) ?? '',
                $row['school']->name ?? '',
                $row['count'],
            ]),
        );
    }
}
