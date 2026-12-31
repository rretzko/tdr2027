<?php

declare(strict_types=1);

namespace App\Support\Reports;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * First CSV export implementation in this codebase (see
 * event-version-orientation.md §5.10) — every report needing CSV
 * (Participation by County, Candidate Counts, Adjudication Backup's
 * placeholder) streams through this one helper rather than each
 * hand-rolling fputcsv. Every cell passes through CsvCell::safe(), so no
 * export can carry a spreadsheet formula someone typed into their name.
 */
final class CsvExport
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<string|int|float|null>>  $rows
     */
    public static function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return new StreamedResponse(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, CsvCell::row($headers));

            foreach ($rows as $row) {
                fputcsv($handle, CsvCell::row($row));
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
