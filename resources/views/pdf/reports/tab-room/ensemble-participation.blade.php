<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @include('pdf.partials.report-styles')
</head>
<body>
    <h1>Ensemble Participation &mdash; {{ $ensemble->name }}</h1>
    <p class="subheading">{{ $version->event->name }} &mdash; {{ $version->name }}</p>

    @if ($rows->isEmpty())
        <p class="empty">No accepted candidates for this Ensemble yet.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Grade</th>
                    <th>Voice Part</th>
                    <th>Score</th>
                    <th>School</th>
                    <th>Teacher</th>
                    <th>Emergency Contact</th>
                    @foreach ($extraColumns as $column)
                        <th>{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td>
                            {{ $row['candidate']->student->user->sort_name }}
                            <div class="contact-detail">{{ $row['candidate']->student->user->email }}</div>
                            @if ($studentCell = \App\Support\PhoneNormalizer::format($row['candidate']->student->user->cell_phone))
                                <div class="contact-detail">{{ $studentCell }}</div>
                            @endif
                        </td>
                        <td>{{ $row['candidate']->student->grade ?? '—' }}</td>
                        <td>{{ $row['candidate']->voicePart?->abbr ?? '—' }}</td>
                        <td>{{ $row['total'] }}</td>
                        <td>{{ $row['candidate']->school->name ?? '—' }}</td>
                        <td>
                            {{ $row['candidate']->teacher->user->name }}
                            <div class="contact-detail">{{ $row['candidate']->teacher->user->email }}</div>
                            @if ($teacherCell = \App\Support\Reports\EnsembleParticipationColumns::teacherCell($version, $row['candidate']))
                                <div class="contact-detail">{{ $teacherCell }}</div>
                            @endif
                        </td>
                        <td>
                            {{ $row['candidate']->emergencyContact->name ?? '—' }}
                            @if ($row['candidate']->emergencyContact?->preferred_phone)
                                <div class="contact-detail">{{ \App\Support\PhoneNormalizer::format($row['candidate']->emergencyContact?->preferred_phone) }}</div>
                            @endif
                        </td>
                        @foreach ($extraColumns as $column)
                            <td>{{ $column['value']($row['candidate']) ?: '—' }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
