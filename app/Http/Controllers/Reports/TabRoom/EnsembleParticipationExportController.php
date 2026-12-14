<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports\TabRoom;

use App\Http\Controllers\Controller;
use App\Models\Ensemble;
use App\Models\Version;
use App\Services\EnsembleCutoffService;
use App\Services\TabRoomReportService;
use App\Services\VersionRoleAssignmentService;
use App\Support\PhoneNormalizer;
use App\Support\Reports\CsvExport;
use App\Support\Reports\EnsembleParticipationColumns;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EnsembleParticipationExportController extends Controller
{
    public function __invoke(Request $request, Version $version, string $format, TabRoomReportService $reports, EnsembleCutoffService $cutoffs, VersionRoleAssignmentService $roles): Response|StreamedResponse
    {
        $user = Auth::user();
        abort_unless($user !== null && $roles->canViewEnsembleParticipation($user, $version), 403);

        $ensemble = Ensemble::where('event_id', $version->event_id)->findOrFail($request->query('ensemble_id'));
        $allowed = $roles->ensembleParticipationEnsembleIds($user, $version);
        abort_unless($allowed === null || in_array($ensemble->id, $allowed, true), 403);

        $rows = $reports->ensembleParticipationRows($version, $ensemble, $cutoffs);
        $extraColumns = EnsembleParticipationColumns::for($version);

        if ($format === 'csv') {
            $teacherCell = (bool) $version->teacher_cell;
            $headers = [
                'Candidate #', 'Student', 'Student Email', 'Student Cell', 'Grade', 'Voice Part', 'Score', 'School',
                'Teacher', 'Teacher Email', ...($teacherCell ? ['Teacher Cell'] : []),
                'Emergency Contact', 'Emergency Phone', ...array_column($extraColumns, 'label'),
            ];

            return CsvExport::stream(
                "ensemble-participation-{$ensemble->id}.csv",
                $headers,
                $rows->map(fn (array $row): array => [
                    $row['candidate']->id,
                    $row['candidate']->student->user->sort_name,
                    $row['candidate']->student->user->email,
                    PhoneNormalizer::format($row['candidate']->student->user->cell_phone) ?? '',
                    $row['candidate']->student->grade ?? '',
                    $row['candidate']->voicePart->abbr,
                    $row['total'],
                    $row['candidate']->school->name ?? '',
                    $row['candidate']->teacher->user->name,
                    $row['candidate']->teacher->user->email,
                    ...($teacherCell ? [EnsembleParticipationColumns::teacherCell($version, $row['candidate']) ?? ''] : []),
                    $row['candidate']->emergencyContact->name ?? '',
                    PhoneNormalizer::format($row['candidate']->emergencyContact?->preferred_phone) ?? '',
                    ...array_map(fn (array $column): string => $column['value']($row['candidate']), $extraColumns),
                ]),
            );
        }

        return Pdf::loadView('pdf.reports.tab-room.ensemble-participation', [
            'version' => $version,
            'ensemble' => $ensemble,
            'rows' => $rows,
            'extraColumns' => $extraColumns,
        ])->setPaper('letter', 'landscape')->stream("ensemble-participation-{$ensemble->id}.pdf");
    }
}
