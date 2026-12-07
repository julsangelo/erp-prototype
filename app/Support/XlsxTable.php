<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Plain tabular .xlsx export on PhpSpreadsheet: one sheet per table, the first row bold as headings.
 * Strings are always written as text (a value starting with "=" never becomes a formula), ints/floats as numbers,
 * null as an empty cell.
 */
final class XlsxTable
{
    /** @var list<array{name: string, rows: list<list<string|int|float|null>>}> */
    private array $sheets = [];

    /** @param  list<list<string|int|float|null>>  $rows */
    public function addSheet(string $name, array $rows): self
    {
        $this->sheets[] = ['name' => mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/', ' ', $name), 0, 31), 'rows' => $rows];

        return $this;
    }

    public function save(string $path): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        foreach ($this->sheets as $table) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($table['name']);

            foreach ($table['rows'] as $r => $row) {
                foreach ($row as $c => $value) {
                    if ($value === null) {
                        continue;
                    }

                    $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }

            if ($table['rows'] !== []) {
                $sheet->getStyle([1, 1, max(1, count($table['rows'][0])), 1])->getFont()->setBold(true);
            }
        }

        if ($this->sheets !== []) {
            $spreadsheet->setActiveSheetIndex(0);
        }

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }
}
