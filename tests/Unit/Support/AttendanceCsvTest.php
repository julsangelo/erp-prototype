<?php

namespace Tests\Unit\Support;

use App\Support\AttendanceCsv;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class AttendanceCsvTest extends TestCase
{
    public function test_csv_preserves_source_fields_and_physical_line_numbers(): void
    {
        $rows = (new AttendanceCsv)->rows("\xEF\xBB\xBFwork_date,employee_no,clock_out,clock_in\r\n\r\n2027-01-11,\" 0005 \",\"\",2027-01-11 09:00\r\nbad,row");
        $this->assertSame(3, $rows[0]['line']);
        $this->assertSame([
            'employee_no' => ' 0005 ', 'work_date' => '2027-01-11',
            'clock_in' => '2027-01-11 09:00', 'clock_out' => '',
        ], $rows[0]['source']);
        $this->assertSame(['line' => 4, 'source' => null, 'reason' => 'Malformed CSV row or incorrect number of columns.'], $rows[1]);
    }

    #[TestWith(['employee_no,work_date,clock_in', 'Include each required column once'])]
    #[TestWith(['employee_no,work_date,clock_in,clock_out,clock_out', 'Include each required column once'])]
    #[TestWith(["employee_no,work_date,clock_in,clock_out\n\xff", 'Upload a UTF-8 CSV file'])]
    public function test_invalid_headers_and_encoding_have_a_file_error(string $input, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        (new AttendanceCsv)->rows($input);
    }

    public function test_uploads_are_bounded_by_size_and_row_count(): void
    {
        $csv = new AttendanceCsv;
        $header = "employee_no,work_date,clock_in,clock_out\n";
        $line = "0001,2027-01-11,2027-01-11 09:00,\n";
        $this->assertCount(500, $csv->rows($header.str_repeat($line, 500)));

        try {
            $csv->rows($header.str_repeat('A', 512 * 1024));
            $this->fail('Expected the CSV size limit to reject the file.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The CSV may be at most 512 KB.', $exception->getMessage());
        }

        $this->expectExceptionMessage('The CSV may contain at most 500 data rows.');
        $csv->rows($header.str_repeat($line, 501));
    }

    public function test_explicit_offset_and_declared_timezone_resolve_to_utc_across_midnight(): void
    {
        $times = (new AttendanceCsv)->punches('2027-01-11', '2027-01-11 23:30', '2027-01-12T01:45:30+08:00', new DateTimeZone('Asia/Manila'));
        $this->assertSame([
            'work_date' => '2027-01-11', 'clock_in_at' => '2027-01-11 15:30:00', 'clock_out_at' => '2027-01-11 17:45:30',
        ], $times);
        $this->assertNull((new AttendanceCsv)->punches('2027-01-11', '2027-01-11T23:30+08:00', '', new DateTimeZone('Asia/Manila'))['clock_out_at']);
    }

    #[TestWith(['2027-02-30', '2027-03-01 09:00', '', 'Asia/Manila', 'Work dates must be valid'])]
    #[TestWith(['2027-01-11', '2027-01-11 23:30', '2027-01-11 01:00', 'Asia/Manila', 'Clock-out must be after clock-in'])]
    #[TestWith(['2027-01-11', '2027-01-11 23:30', '2027-01-13 01:00', 'Asia/Manila', 'Clock-out must fall on the work date or the following date'])]
    #[TestWith(['2027-01-11', '2027-01-11 09:00-14:59', '', 'Asia/Manila', 'Use a valid punch timestamp'])]
    #[TestWith(['2027-01-11', '2027-01-11 23:30Z', '', 'Asia/Manila', 'Clock-in must fall on the work date'])]
    #[TestWith(['2027-11-07', '2027-11-07 01:30', '', 'America/New_York', 'This local time is ambiguous'])]
    #[TestWith(['2027-03-14', '2027-03-14 02:30', '', 'America/New_York', 'This local time is ambiguous'])]
    public function test_invalid_punch_boundaries_and_ambiguous_times_are_rejected(string $workDate, string $start, string $end, string $zone, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        (new AttendanceCsv)->punches($workDate, $start, $end, new DateTimeZone($zone));
    }
}
