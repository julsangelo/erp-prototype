<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * @phpstan-type SourceValues array{employee_no: string, work_date: string, clock_in: string, clock_out: string}
 * @phpstan-type PunchTimes array{work_date: string, clock_in_at: string, clock_out_at: string|null}
 * @phpstan-type CsvRow array{line: int, source: SourceValues|null, reason: string|null}
 */
final class AttendanceCsv
{
    public const int MaxKilobytes = 512;

    public const int MaxRows = 500;

    private const array Columns = ['employee_no', 'work_date', 'clock_in', 'clock_out'];

    /** @return list<CsvRow> */
    public function rows(string $contents): array
    {
        if (strlen($contents) > self::MaxKilobytes * 1024) {
            throw new InvalidArgumentException('The CSV may be at most 512 KB.');
        }

        if (! mb_check_encoding($contents, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $contents) === 1) {
            throw new InvalidArgumentException('Upload a UTF-8 CSV file.');
        }

        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        $header = array_map(trim(...), $this->cells(array_shift($lines) ?? '') ?? []);
        if (array_diff(self::Columns, $header) !== [] || count($header) !== count(array_unique($header))) {
            throw new InvalidArgumentException('Include each required column once: employee_no, work_date, clock_in, clock_out.');
        }

        $rows = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (count($rows) >= self::MaxRows) {
                throw new InvalidArgumentException('The CSV may contain at most 500 data rows.');
            }

            $cells = $this->cells($line);
            if ($cells === null || count($cells) !== count($header)) {
                $rows[] = ['line' => $index + 2, 'source' => null, 'reason' => 'Malformed CSV row or incorrect number of columns.'];

                continue;
            }

            $values = array_combine($header, $cells);
            $rows[] = [
                'line' => $index + 2,
                'source' => [
                    'employee_no' => $values['employee_no'],
                    'work_date' => $values['work_date'],
                    'clock_in' => $values['clock_in'],
                    'clock_out' => $values['clock_out'],
                ],
                'reason' => null,
            ];
        }

        if ($rows === []) {
            throw new InvalidArgumentException('The CSV must contain at least one data row.');
        }

        return $rows;
    }

    /** @return PunchTimes */
    public function punches(string $workDate, string $clockIn, string $clockOut, DateTimeZone $timezone): array
    {
        $workDate = trim($workDate);
        $day = ShiftPattern::workDate($workDate);
        if ($workDate < '1000-01-01' || $workDate > '9999-12-30') {
            throw new InvalidArgumentException('Work date is outside the supported range.');
        }

        $clockIn = trim($clockIn);
        if ($clockIn === '') {
            throw new InvalidArgumentException('Clock-in is required.');
        }

        $start = $this->instant($clockIn, $timezone);
        if ($start->setTimezone($timezone)->format('Y-m-d') !== $workDate) {
            throw new InvalidArgumentException('Clock-in must fall on the work date in the declared timezone.');
        }

        $clockOut = trim($clockOut);
        $end = $clockOut === '' ? null : $this->instant($clockOut, $timezone);
        if ($end !== null) {
            if ($end <= $start) {
                throw new InvalidArgumentException('Clock-out must be after clock-in. For overnight punches, use the next date.');
            }

            $endDate = $end->setTimezone($timezone)->format('Y-m-d');
            if ($endDate !== $workDate && $endDate !== $day->modify('+1 day')->format('Y-m-d')) {
                throw new InvalidArgumentException('Clock-out must fall on the work date or the following date.');
            }
        }

        $utc = new DateTimeZone('UTC');
        $startUtc = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $endUtc = $end?->setTimezone($utc)->format('Y-m-d H:i:s');
        foreach (array_filter([$startUtc, $endUtc]) as $timestamp) {
            if (strlen($timestamp) !== 19 || $timestamp < '1000-01-01 00:00:00') {
                throw new InvalidArgumentException('A punch is outside the supported UTC date range.');
            }
        }

        return ['work_date' => $workDate, 'clock_in_at' => $startUtc, 'clock_out_at' => $endUtc];
    }

    /** @return list<string>|null */
    private function cells(string $line): ?array
    {
        $cell = '(?:"(?:[^"]|"")*"|[^",]*)';
        if (preg_match('/\A'.$cell.'(?:,'.$cell.')*\z/', $line) !== 1) {
            return null;
        }

        return array_map(static fn (?string $value): string => $value ?? '', str_getcsv($line, escape: ''));
    }

    private function instant(string $value, DateTimeZone $timezone): DateTimeImmutable
    {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2})[T ]((?:[01]\d|2[0-3]):[0-5]\d)(:[0-5]\d)?(Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))?\z/', $value, $parts) !== 1) {
            throw new InvalidArgumentException('Use a valid punch timestamp in YYYY-MM-DD HH:MM[:SS] format, with an optional offset such as +08:00.');
        }

        ShiftPattern::workDate($parts[1]);
        $wall = $parts[1].' '.$parts[2].(($parts[3] ?? '') ?: ':00');
        if (isset($parts[4])) {
            return new DateTimeImmutable($wall.$parts[4]);
        }

        $wallSeconds = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
        $transitions = $timezone->getTransitions($wallSeconds - 172800, $wallSeconds + 172800) ?: [
            ['offset' => $timezone->getOffset(new DateTimeImmutable('@'.$wallSeconds))],
        ];
        $offsets = array_unique(array_column($transitions, 'offset'));

        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($wallSeconds - $offset)))->setTimezone($timezone);
            if ($candidate->format('Y-m-d H:i:s') === $wall) {
                $candidates[] = $candidate;
            }
        }

        if (count($candidates) !== 1) {
            throw new InvalidArgumentException('This local time is ambiguous or does not exist in the declared timezone. Supply a valid time with an explicit offset.');
        }

        return $candidates[0];
    }
}
