<?php

namespace App\Modules\Student\Support;

use App\Exceptions\ApiException;
use SplTempFileObject;

/**
 * Strict CSV reader for the student import template.
 *
 * Accepts UTF-8 (with or without BOM), comma separated, with a header row.
 * Unknown, duplicate or missing required headers reject the whole file.
 * Row numbers follow spreadsheet numbering: the header is row 1.
 */
final class StudentCsv
{
    public const MAX_BYTES = 512 * 1024;

    public const MAX_ROWS = 500;

    public const REQUIRED_HEADERS = ['name', 'email'];

    public const HEADERS = [
        'student_code',
        'name',
        'email',
        'contact_phone',
        'guardian_contact',
        'academic_level',
        'admitted_on',
    ];

    public static function template(): string
    {
        return implode(',', self::HEADERS)."\r\n";
    }

    /**
     * @return list<array{row: int, data: array<string, string>, extra_columns: bool}>
     */
    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw self::invalid('The file is larger than 512 KB.', 'IMPORT_FILE_TOO_LARGE');
        }

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (! mb_check_encoding($content, 'UTF-8')) {
            throw self::invalid('The file must be saved as UTF-8 CSV.', 'IMPORT_FILE_ENCODING');
        }

        $file = new SplTempFileObject;
        $file->fwrite($content);
        $file->rewind();
        $file->setFlags(SplTempFileObject::READ_CSV);
        $file->setCsvControl(',', '"', '');

        $headers = null;
        $rows = [];
        $rowNumber = 0;

        foreach ($file as $cells) {
            $rowNumber++;

            if (! is_array($cells) || $cells === [null] || self::isBlank($cells)) {
                continue;
            }

            if ($headers === null) {
                $headers = self::headers($cells);

                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                throw self::invalid('The file has more than '.self::MAX_ROWS.' students. Split it into smaller files.', 'IMPORT_TOO_MANY_ROWS');
            }

            $data = [];

            foreach ($headers as $index => $header) {
                $data[$header] = (string) ($cells[$index] ?? '');
            }

            $rows[] = [
                'row' => $rowNumber,
                'data' => $data,
                'extra_columns' => count(array_filter(
                    array_slice($cells, count($headers)),
                    fn ($cell) => trim((string) $cell) !== ''
                )) > 0,
            ];
        }

        if ($headers === null || $rows === []) {
            throw self::invalid('The file has no student rows.', 'IMPORT_EMPTY');
        }

        return $rows;
    }

    /**
     * @param  list<?string>  $cells
     * @return list<string>
     */
    private static function headers(array $cells): array
    {
        $headers = array_map(fn ($cell) => mb_strtolower(trim((string) $cell)), $cells);

        // Trailing empty header cells (common in spreadsheet exports) are ignored.
        while ($headers !== [] && end($headers) === '') {
            array_pop($headers);
        }

        $unknown = array_diff($headers, self::HEADERS);

        if ($unknown !== []) {
            throw self::invalid('Unknown columns: '.implode(', ', array_map(fn ($h) => mb_substr($h, 0, 40), $unknown)).'. Use the template.', 'IMPORT_HEADERS_INVALID');
        }

        if (count($headers) !== count(array_unique($headers))) {
            throw self::invalid('A column appears more than once. Use the template.', 'IMPORT_HEADERS_INVALID');
        }

        $missing = array_diff(self::REQUIRED_HEADERS, $headers);

        if ($missing !== []) {
            throw self::invalid('Required columns are missing: '.implode(', ', $missing).'.', 'IMPORT_HEADERS_INVALID');
        }

        return array_values($headers);
    }

    /**
     * @param  list<?string>  $cells
     */
    private static function isBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function invalid(string $message, string $code): ApiException
    {
        return new ApiException($message, $code, 422, ['file' => [$message]]);
    }
}
