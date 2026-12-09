<?php

namespace App\Services;

class ReportBuilderService
{
    /**
     * Rows rendered as CSV text, ready to stream or to write.
     *
     * Opens with a UTF-8 BOM because Excel on Windows otherwise reads the file
     * in the system codepage, which turns every Arabic product name into
     * mojibake — the single most likely thing to go wrong with an export from
     * this system.
     *
     * @param  iterable<int, array<string, mixed>|object>  $rows
     */
    public function toCsvString(iterable $rows): string
    {
        $rows = is_array($rows) ? $rows : iterator_to_array($rows);

        if ($rows === []) {
            return "\xEF\xBB\xBF";
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        $first = is_object($rows[array_key_first($rows)])
            ? get_object_vars($rows[array_key_first($rows)])
            : $rows[array_key_first($rows)];
        fputcsv($handle, array_keys($first));

        foreach ($rows as $row) {
            $row = is_object($row) ? get_object_vars($row) : $row;
            // Nested values (a breakdown inside a row) would render as "Array";
            // JSON keeps them readable in a cell.
            $row = array_map(
                fn ($value) => is_scalar($value) || $value === null ? $value : json_encode($value, JSON_UNESCAPED_UNICODE),
                $row
            );
            fputcsv($handle, $row);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
